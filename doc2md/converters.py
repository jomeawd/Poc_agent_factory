"""Professional Document-to-Markdown conversion engine for Agent Factory RAG.

Converts PDF (including scanned PDFs via OCR), Word (.docx/.docm/.doc),
PowerPoint (.pptx/.pptm/.ppt), Excel (.xlsx/.xlsm/.xls), OpenDocument
(.odt/.odp/.ods), HTML/XHTML, RTF, CSV/TSV, JSON/JSONL/NDJSON, XML/SVG,
YAML/TOML/INI/CONF, EPUB, EML/MBOX, IPYNB, SRT/VTT, plain text/Markdown,
source code, images (via OCR), and ZIP archives into clean, structured
Markdown (.md) ready for Markdown-aware RAG chunking and retrieval.
"""
from __future__ import annotations

import csv
import email
import email.policy
import io
import json
import os
import re
import shutil
import subprocess
import tempfile
import zipfile
from dataclasses import dataclass, field
from datetime import datetime, timezone
from pathlib import PurePosixPath
from typing import Any

from bs4 import BeautifulSoup
from charset_normalizer import from_bytes as detect_charset
from defusedxml import ElementTree as DefusedET
from markdownify import markdownify as html_to_markdown

MAX_FILE_BYTES = int(os.environ.get("DOC2MD_MAX_FILE_BYTES", str(20 * 1024 * 1024)))
MAX_OUTPUT_CHARS = int(os.environ.get("DOC2MD_MAX_OUTPUT_CHARS", str(500_000)))
MAX_OCR_PAGES = int(os.environ.get("DOC2MD_MAX_OCR_PAGES", "25"))
MAX_ZIP_ENTRIES = 25
MAX_ZIP_TOTAL_BYTES = 30 * 1024 * 1024
MAX_SHEET_ROWS = 2000
MAX_SHEET_COLS = 60
OCR_LANGS = os.environ.get("DOC2MD_OCR_LANGS", "eng+ara+fra")

CODE_LANG_MAP = {
    "py": "python", "js": "javascript", "mjs": "javascript", "cjs": "javascript",
    "ts": "typescript", "tsx": "tsx", "jsx": "jsx", "php": "php", "css": "css",
    "scss": "scss", "go": "go", "rs": "rust", "sh": "bash", "bash": "bash",
    "zsh": "bash", "java": "java", "kt": "kotlin", "c": "c", "h": "c",
    "cpp": "cpp", "hpp": "cpp", "cs": "csharp", "rb": "ruby", "sql": "sql",
    "toml": "toml", "ini": "ini", "cfg": "ini", "conf": "ini", "yaml": "yaml",
    "yml": "yaml", "json": "json", "xml": "xml", "tex": "latex", "graphql": "graphql",
    "proto": "protobuf", "r": "r", "swift": "swift", "dart": "dart",
    "dockerfile": "dockerfile", "env": "dotenv", "properties": "properties",
}

IMAGE_EXTS = {"png", "jpg", "jpeg", "webp", "bmp", "tif", "tiff", "gif"}
TEXT_EXTS = {"txt", "md", "markdown", "log", "rst", "adoc", "asciidoc", "org", "tex", "wiki"}
CONFIG_EXTS = {"yaml", "yml", "toml", "ini", "cfg", "conf", "properties", "env", "sql"}
CODE_EXTS = set(CODE_LANG_MAP.keys()) - CONFIG_EXTS - {"json", "xml", "tex"}

SUPPORTED_EXTENSIONS = sorted(
    TEXT_EXTS
    | CONFIG_EXTS
    | CODE_EXTS
    | IMAGE_EXTS
    | {
        "pdf", "doc", "docx", "docm", "ppt", "pptx", "pptm", "xls", "xlsx", "xlsm",
        "odt", "odp", "ods", "html", "htm", "xhtml", "rtf", "csv", "tsv",
        "json", "jsonl", "ndjson", "xml", "svg", "epub", "eml", "mbox",
        "ipynb", "srt", "vtt", "zip",
    }
)


class ConversionError(Exception):
    """User-facing error raised when a file cannot be converted to Markdown."""

    def __init__(self, message: str, status_code: int = 422):
        super().__init__(message)
        self.status_code = status_code


@dataclass
class ConversionResult:
    markdown: str
    body_markdown: str
    title: str
    filename: str
    markdown_filename: str
    source_format: str
    engine: str
    language: str
    word_count: int
    char_count: int
    warnings: list[str] = field(default_factory=list)
    meta: dict[str, Any] = field(default_factory=dict)


# ------------------------------------------------------------------ text helpers

def _decode_bytes(data: bytes) -> str:
    if not data:
        return ""
    if data.startswith(b"\xef\xbb\xbf"):
        return data[3:].decode("utf-8", errors="replace")
    if data.startswith((b"\xff\xfe", b"\xfe\xff")):
        return data.decode("utf-16", errors="replace")
    try:
        return data.decode("utf-8")
    except UnicodeDecodeError:
        pass
    match = detect_charset(data).best()
    if match is not None:
        return str(match)
    return data.decode("windows-1252", errors="replace")


def _clean_text(s: str) -> str:
    s = s.replace("\r\n", "\n").replace("\r", "\n")
    s = re.sub(r"[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]", "", s)
    s = re.sub(r"[ \t]+\n", "\n", s)
    s = re.sub(r"\n{3,}", "\n\n", s)
    return s.strip()


def _detect_language(text: str) -> str:
    sample = text[:8000]
    ar = len(re.findall(r"[\u0600-\u06FF]", sample))
    latin = len(re.findall(r"[A-Za-z\u00C0-\u024F]", sample))
    total = ar + latin
    if total == 0:
        return "unknown"
    if ar / total > 0.65:
        return "ar"
    if latin / total > 0.65:
        fr_hits = len(re.findall(r"\b(le|la|les|des|est|pour|dans|avec|vous|nous|une)\b", sample.lower()))
        return "fr" if fr_hits >= 5 else "en"
    return "mixed"


def _title_from_filename(filename: str) -> str:
    stem = PurePosixPath(filename.replace("\\", "/")).stem or "Untitled"
    cleaned = re.sub(r"[_\-\s]+", " ", stem).strip()
    return (cleaned or "Untitled")[:120]


def _markdown_filename(filename: str) -> str:
    stem = PurePosixPath(filename.replace("\\", "/")).stem or "document"
    safe = re.sub(r"[^\w\u0600-\u06FF.\- ]+", "_", stem).strip(" ._") or "document"
    return f"{safe[:120]}.md"


def _escape_md_cell(val: Any) -> str:
    if val is None:
        return ""
    s = str(val).replace("\r\n", " ").replace("\r", " ").replace("\n", " ")
    s = re.sub(r"\s+", " ", s).strip()
    return s.replace("|", "\\|")


def _rows_to_md_table(rows: list[list[Any]]) -> str:
    if not rows:
        return ""
    # Trim completely empty rows and empty trailing/leading columns
    non_empty = [r for r in rows if any(str(c).strip() for c in r if c is not None)]
    if not non_empty:
        return ""
    max_cols = min(MAX_SHEET_COLS, max(len(r) for r in non_empty))
    if max_cols == 0:
        return ""
    normalized: list[list[str]] = []
    for r in non_empty:
        padded = [_escape_md_cell(r[i] if i < len(r) else "") for i in range(max_cols)]
        normalized.append(padded)
    # Drop columns that are empty across every row
    keep_cols = [c for c in range(max_cols) if any(row[c] != "" for row in normalized)]
    if not keep_cols:
        return ""
    trimmed = [[row[c] for c in keep_cols] for row in normalized]
    header = trimmed[0]
    if not any(header):
        header = [f"Col {i + 1}" for i in range(len(keep_cols))]
        body = trimmed
    else:
        body = trimmed[1:]
    lines = [
        "| " + " | ".join(header) + " |",
        "| " + " | ".join("---" for _ in keep_cols) + " |",
    ]
    for row in body:
        lines.append("| " + " | ".join(row) + " |")
    return "\n".join(lines)


def _polish_markdown(md: str) -> str:
    """Deterministic cleanup so converted Markdown is crisp and RAG-friendly."""
    md = _clean_text(md)
    if not md:
        return ""
    lines = md.split("\n")
    out: list[str] = []
    in_fence = False
    for line in lines:
        stripped = line.strip()
        if stripped.startswith("```"):
            in_fence = not in_fence
            out.append(line.rstrip())
            continue
        if in_fence:
            out.append(line.rstrip())
            continue
        # Normalize ATX heading spacing: "##Title" -> "## Title"
        m = re.match(r"^(#{1,6})([^\s#].*)$", stripped)
        if m:
            out.append(f"{m.group(1)} {m.group(2).strip()}")
            continue
        # Normalize bullet glyphs to standard Markdown "- "
        bm = re.match(r"^[•▪▸‣◦●■]\s*(.+)$", stripped)
        if bm:
            out.append(f"- {bm.group(1).strip()}")
            continue
        # Drop pure separator lines of underscores/equals that aren't Markdown rules or tables
        if re.fullmatch(r"[_=]{6,}", stripped):
            out.append("---")
            continue
        # Join trailing soft hyphenation on ASCII words inside prose
        out.append(line.rstrip())
    text = "\n".join(out)
    # Remove excessive blank lines again after filtering
    text = re.sub(r"\n{3,}", "\n\n", text).strip()
    return text


def _structure_plain_text(text: str, title: str) -> str:
    """Upgrades plain text into clean structured Markdown (headings, bullets, mini-tables)."""
    cleaned = _clean_text(text)
    if not cleaned:
        return ""
    # If already looks like Markdown with headings/tables/fences, just polish it
    if re.search(r"(^#{1,6}\s|^\|.+\|$|^```)", cleaned, re.MULTILINE):
        return _polish_markdown(cleaned)

    lines = cleaned.split("\n")
    out: list[str] = []
    i = 0
    while i < len(lines):
        line = lines[i].rstrip()
        stripped = line.strip()
        if not stripped:
            out.append("")
            i += 1
            continue
        # Underlined headings: Title\n===== or Subtitle\n-----
        if i + 1 < len(lines):
            nxt = lines[i + 1].strip()
            if re.fullmatch(r"={3,}", nxt) and len(stripped) <= 120:
                out.append(f"# {stripped}")
                i += 2
                continue
            if re.fullmatch(r"-{3,}", nxt) and len(stripped) <= 120:
                out.append(f"## {stripped}")
                i += 2
                continue
        # Tab-separated block (>= 2 consecutive lines with tabs) -> Markdown table
        if "\t" in line:
            block: list[list[str]] = []
            j = i
            while j < len(lines) and "\t" in lines[j]:
                block.append([c.strip() for c in lines[j].split("\t")])
                j += 1
            if len(block) >= 2 and all(len(r) >= 2 for r in block):
                out.append(_rows_to_md_table(block))
                i = j
                continue
        # ALL-CAPS short standalone line -> section heading
        if (
            3 <= len(stripped) <= 72
            and stripped.isupper()
            and re.search(r"[A-Z]{3}", stripped)
            and not re.search(r"[.!?]$", stripped)
        ):
            out.append(f"## {stripped.title()}")
            i += 1
            continue
        # Bullet normalization
        bm = re.match(r"^[-*•▪▸‣◦●]\s+(.+)$", stripped)
        if bm:
            out.append(f"- {bm.group(1).strip()}")
            i += 1
            continue
        # Short colon-ending standalone label followed by content -> ### heading
        if (
            3 <= len(stripped) <= 65
            and stripped.endswith(":")
            and not re.search(r"[.!?]", stripped)
            and (i == 0 or not lines[i - 1].strip())
            and (i + 1 < len(lines) and lines[i + 1].strip())
        ):
            out.append(f"### {stripped[:-1].strip()}")
            i += 1
            continue
        out.append(line)
        i += 1
    md = _polish_markdown("\n".join(out))
    # Ensure document has a top-level title if none exists
    if md and not re.match(r"^#\s+", md):
        md = f"# {title}\n\n{md}"
    return md


def _yaml_quote(value: str) -> str:
    return json.dumps(str(value), ensure_ascii=False)


def _build_frontmatter(
    title: str,
    filename: str,
    source_format: str,
    engine: str,
    language: str,
    word_count: int,
    meta: dict[str, Any],
) -> str:
    lines = [
        "---",
        f"title: {_yaml_quote(title)}",
        f"source_file: {_yaml_quote(filename)}",
        f"source_format: {_yaml_quote(source_format)}",
        f"converted_by: {_yaml_quote(engine)}",
        f"language: {_yaml_quote(language)}",
        f"word_count: {word_count}",
        f"converted_at: {_yaml_quote(datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'))}",
    ]
    for k in ("pages", "slides", "sheets", "tables", "headings", "ocr_used"):
        if k in meta and meta[k] not in (None, False, 0, ""):
            val = meta[k]
            if isinstance(val, bool):
                lines.append(f"{k}: {'true' if val else 'false'}")
            elif isinstance(val, int):
                lines.append(f"{k}: {val}")
            else:
                lines.append(f"{k}: {_yaml_quote(str(val))}")
    lines.append("---")
    return "\n".join(lines)


def _is_readable(text: str) -> bool:
    stripped = text.strip()
    if len(stripped) < 10:
        return False
    good = len(re.findall(r"[\w\u0600-\u06FF\s.,;:!?،؛؟٪«»–—/#*_+=|'\"()\-€$%£¥]", stripped, re.UNICODE))
    return (good / len(stripped)) > 0.78


def _ocr_image_obj(img: Any) -> str:
    import pytesseract

    text = pytesseract.image_to_string(img, lang=OCR_LANGS, config="--psm 3")
    return _clean_text(text)


# ------------------------------------------------------------------ format converters

def _convert_pdf(data: bytes, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    import fitz
    import pymupdf4llm
    from PIL import Image

    if not data[:1024].lstrip().startswith(b"%PDF"):
        raise ConversionError("This file is not a valid PDF document.")
    warnings: list[str] = []
    meta: dict[str, Any] = {"ocr_used": False}
    try:
        doc = fitz.open(stream=data, filetype="pdf")
    except Exception as exc:
        raise ConversionError(f"Could not open this PDF: {exc}") from exc
    if doc.needs_pass:
        doc.close()
        raise ConversionError("This PDF is password-protected.")

    page_count = len(doc)
    meta["pages"] = page_count
    engine = "doc2md:pymupdf4llm"
    body = ""
    try:
        chunks = pymupdf4llm.to_markdown(doc, page_chunks=True, show_progress=False)
        if isinstance(chunks, list) and chunks:
            page_texts: list[str] = []
            ocr_pages = 0
            for idx, ch in enumerate(chunks, start=1):
                txt = _clean_text(str(ch.get("text", "") if isinstance(ch, dict) else ch))
                if (len(txt) < 25 or not _is_readable(txt)) and idx - 1 < page_count and ocr_pages < MAX_OCR_PAGES:
                    try:
                        page = doc[idx - 1]
                        pix = page.get_pixmap(dpi=200, colorspace=fitz.csGRAY)
                        img = Image.open(io.BytesIO(pix.tobytes("png")))
                        ocr_txt = _ocr_image_obj(img)
                        if len(ocr_txt) > len(txt):
                            txt = ocr_txt
                            meta["ocr_used"] = True
                            ocr_pages += 1
                    except Exception:
                        pass
                if txt:
                    if page_count > 1:
                        page_texts.append(f"## Page {idx}\n\n{txt}")
                    else:
                        page_texts.append(txt)
            body = "\n\n".join(page_texts)
            if meta["ocr_used"]:
                engine = "doc2md:pymupdf4llm+ocr"
                warnings.append(f"OCR applied to {ocr_pages} scanned/low-text page(s).")
            if page_count > MAX_OCR_PAGES and meta["ocr_used"]:
                warnings.append(f"OCR capped at first {MAX_OCR_PAGES} pages to protect server memory.")
    except Exception:
        # Fallback to plain PyMuPDF block extraction
        engine = "doc2md:pymupdf"
        page_texts = []
        for idx in range(page_count):
            page = doc[idx]
            txt = _clean_text(page.get_text("text"))
            if (len(txt) < 25 or not _is_readable(txt)) and idx < MAX_OCR_PAGES:
                try:
                    pix = page.get_pixmap(dpi=200, colorspace=fitz.csGRAY)
                    img = Image.open(io.BytesIO(pix.tobytes("png")))
                    ocr_txt = _ocr_image_obj(img)
                    if len(ocr_txt) > len(txt):
                        txt = ocr_txt
                        meta["ocr_used"] = True
                        engine = "doc2md:pymupdf+ocr"
                except Exception:
                    pass
            if txt:
                page_texts.append(f"## Page {idx + 1}\n\n{txt}" if page_count > 1 else txt)
        body = "\n\n".join(page_texts)
    finally:
        doc.close()

    body = _polish_markdown(body)
    if not body or not _is_readable(body):
        raise ConversionError("No readable text was found in this PDF (even after OCR).")
    if not re.match(r"^#\s+", body):
        body = f"# {title}\n\n{body}"
    return body, engine, meta, warnings


def _docx_paragraph_md(para: Any) -> str:
    style = (para.style.name if para.style is not None else "") or ""
    style_lower = style.lower()
    parts: list[str] = []
    # Preserve inline bold/italic/code runs cleanly
    for run in para.runs:
        t = run.text or ""
        if not t:
            continue
        if run.bold and run.italic:
            lead = t[: len(t) - len(t.lstrip())]
            trail = t[len(t.rstrip()) :]
            core = t.strip()
            parts.append(f"{lead}***{core}***{trail}" if core else t)
        elif run.bold:
            lead = t[: len(t) - len(t.lstrip())]
            trail = t[len(t.rstrip()) :]
            core = t.strip()
            parts.append(f"{lead}**{core}**{trail}" if core else t)
        elif run.italic:
            lead = t[: len(t) - len(t.lstrip())]
            trail = t[len(t.rstrip()) :]
            core = t.strip()
            parts.append(f"{lead}*{core}*{trail}" if core else t)
        else:
            parts.append(t)
    text = "".join(parts).strip()
    if not text:
        return ""
    if style_lower == "title":
        return f"# {text}"
    if style_lower == "subtitle":
        return f"*{text}*"
    hm = re.match(r"heading\s*(\d)", style_lower)
    if hm:
        level = max(1, min(6, int(hm.group(1))))
        return f"{'#' * level} {text}"
    # Detect list numbering XML property
    ppr = para._p.find("{http://schemas.openxmlformats.org/wordprocessingml/2006/main}pPr")
    if ppr is not None and ppr.find("{http://schemas.openxmlformats.org/wordprocessingml/2006/main}numPr") is not None:
        num_pr = ppr.find("{http://schemas.openxmlformats.org/wordprocessingml/2006/main}numPr")
        ilvl_el = num_pr.find("{http://schemas.openxmlformats.org/wordprocessingml/2006/main}ilvl")
        ilvl = int(ilvl_el.get("{http://schemas.openxmlformats.org/wordprocessingml/2006/main}val", "0")) if ilvl_el is not None else 0
        indent = "  " * min(4, max(0, ilvl))
        return f"{indent}- {text}"
    if "list bullet" in style_lower or "list paragraph" in style_lower:
        return f"- {text}"
    if "list number" in style_lower:
        return f"1. {text}"
    if "quote" in style_lower:
        return "\n".join(f"> {ln}" for ln in text.split("\n"))
    return text


def _convert_docx(data: bytes, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    import docx
    from docx.oxml.table import CT_Tbl
    from docx.oxml.text.paragraph import CT_P
    from docx.table import Table
    from docx.text.paragraph import Paragraph

    try:
        doc = docx.Document(io.BytesIO(data))
    except Exception as exc:
        raise ConversionError(f"Could not read this Word document: {exc}") from exc

    blocks: list[str] = []
    tables_count = 0
    for child in doc.element.body.iterchildren():
        if isinstance(child, CT_P):
            md = _docx_paragraph_md(Paragraph(child, doc))
            if md:
                blocks.append(md)
        elif isinstance(child, CT_Tbl):
            tbl = Table(child, doc)
            rows = [[cell.text.strip() for cell in row.cells] for row in tbl.rows]
            tmd = _rows_to_md_table(rows)
            if tmd:
                tables_count += 1
                blocks.append(tmd)

    # Include unique footnotes from word/footnotes.xml safely
    try:
        with zipfile.ZipFile(io.BytesIO(data)) as zf:
            if "word/footnotes.xml" in zf.namelist():
                raw_fn = zf.read("word/footnotes.xml")
                if len(raw_fn) <= 5 * 1024 * 1024:
                    root = DefusedET.fromstring(raw_fn)
                    notes: list[str] = []
                    ns = {"w": "http://schemas.openxmlformats.org/wordprocessingml/2006/main"}
                    for fn in root.findall("w:footnote", ns):
                        fid = fn.get(f"{{{ns['w']}}}id", "")
                        if fid in ("-1", "0"):
                            continue
                        ntxt = " ".join(t.text for t in fn.findall(".//w:t", ns) if t.text).strip()
                        if ntxt:
                            notes.append(f"- [{fid}] {ntxt}")
                    if notes:
                        blocks.append("## Footnotes\n\n" + "\n".join(notes))
    except Exception:
        pass

    body = _polish_markdown("\n\n".join(blocks))
    if not body:
        raise ConversionError("No text was found in this Word document.")
    if not re.match(r"^#\s+", body):
        body = f"# {title}\n\n{body}"
    return body, "doc2md:python-docx", {"tables": tables_count}, []


def _extract_pptx_shape_lines(shape: Any, tables: list[str], depth: int = 0) -> list[str]:
    lines: list[str] = []
    # Grouped shapes
    if hasattr(shape, "shapes"):
        for sub in shape.shapes:
            lines.extend(_extract_pptx_shape_lines(sub, tables, depth))
        return lines
    if getattr(shape, "has_table", False):
        rows = [[cell.text.strip() for cell in row.cells] for row in shape.table.rows]
        tmd = _rows_to_md_table(rows)
        if tmd:
            tables.append(tmd)
        return lines
    if getattr(shape, "has_text_frame", False):
        for para in shape.text_frame.paragraphs:
            txt = para.text.strip()
            if not txt:
                continue
            lvl = max(0, min(4, int(getattr(para, "level", 0) or 0)))
            prefix = ("  " * lvl) + "- " if lvl > 0 else "- "
            lines.append(prefix + txt)
    return lines


def _convert_pptx(data: bytes, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    from pptx import Presentation

    try:
        prs = Presentation(io.BytesIO(data))
    except Exception as exc:
        raise ConversionError(f"Could not read this PowerPoint file: {exc}") from exc

    slide_blocks: list[str] = []
    total_tables = 0
    for idx, slide in enumerate(prs.slides, start=1):
        slide_title = ""
        try:
            if slide.shapes.title and slide.shapes.title.text:
                slide_title = re.sub(r"\s+", " ", slide.shapes.title.text).strip()
        except Exception:
            pass
        heading = f"## Slide {idx}: {slide_title}" if slide_title else f"## Slide {idx}"
        content_lines: list[str] = []
        tables: list[str] = []
        for shape in slide.shapes:
            try:
                if slide.shapes.title is not None and shape.shape_id == slide.shapes.title.shape_id:
                    continue
            except Exception:
                pass
            content_lines.extend(_extract_pptx_shape_lines(shape, tables))
        total_tables += len(tables)
        parts = [heading]
        if content_lines:
            parts.append("\n".join(content_lines))
        if tables:
            parts.extend(tables)
        if slide.has_notes_slide:
            try:
                notes_txt = _clean_text(slide.notes_slide.notes_text_frame.text or "")
                if notes_txt:
                    parts.append(f"### Speaker Notes\n\n{notes_txt}")
            except Exception:
                pass
        if len(parts) > 1 or slide_title:
            slide_blocks.append("\n\n".join(parts))

    body = _polish_markdown("\n\n".join(slide_blocks))
    if not body:
        raise ConversionError("No text was found in this PowerPoint presentation.")
    body = f"# {title}\n\n{body}"
    return body, "doc2md:python-pptx", {"slides": len(prs.slides), "tables": total_tables}, []


def _convert_xlsx(data: bytes, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    import openpyxl

    warnings: list[str] = []
    try:
        wb = openpyxl.load_workbook(io.BytesIO(data), read_only=True, data_only=True)
    except Exception as exc:
        raise ConversionError(f"Could not read this Excel workbook: {exc}") from exc
    sections: list[str] = []
    tables_count = 0
    try:
        for name in wb.sheetnames:
            ws = wb[name]
            rows: list[list[Any]] = []
            truncated = False
            for r_idx, row in enumerate(ws.iter_rows(values_only=True)):
                if r_idx >= MAX_SHEET_ROWS:
                    truncated = True
                    break
                if any(v is not None and str(v).strip() != "" for v in row):
                    rows.append(list(row[:MAX_SHEET_COLS]))
            tmd = _rows_to_md_table(rows)
            if tmd:
                tables_count += 1
                sec = f"## Sheet: {name}\n\n{tmd}"
                if truncated:
                    sec += f"\n\n*Note: truncated at {MAX_SHEET_ROWS} rows.*"
                    warnings.append(f"Sheet '{name}' truncated at {MAX_SHEET_ROWS} rows.")
                sections.append(sec)
        sheet_count = len(wb.sheetnames)
    finally:
        wb.close()
    body = _polish_markdown("\n\n".join(sections))
    if not body:
        raise ConversionError("No data was found in this Excel workbook.")
    return f"# {title}\n\n{body}", "doc2md:openpyxl", {"sheets": sheet_count, "tables": tables_count}, warnings


def _convert_xls(data: bytes, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    import xlrd

    warnings: list[str] = []
    try:
        wb = xlrd.open_workbook(file_contents=data, on_demand=True)
    except Exception as exc:
        raise ConversionError(f"Could not read this legacy Excel (.xls) file: {exc}") from exc
    sections: list[str] = []
    tables_count = 0
    for name in wb.sheet_names():
        sh = wb.sheet_by_name(name)
        rows: list[list[Any]] = []
        limit = min(sh.nrows, MAX_SHEET_ROWS)
        cols = min(sh.ncols, MAX_SHEET_COLS)
        for r in range(limit):
            vals = [sh.cell_value(r, c) for c in range(cols)]
            if any(str(v).strip() != "" for v in vals):
                rows.append(vals)
        tmd = _rows_to_md_table(rows)
        if tmd:
            tables_count += 1
            sec = f"## Sheet: {name}\n\n{tmd}"
            if sh.nrows > MAX_SHEET_ROWS:
                sec += f"\n\n*Note: truncated at {MAX_SHEET_ROWS} rows.*"
                warnings.append(f"Sheet '{name}' truncated at {MAX_SHEET_ROWS} rows.")
            sections.append(sec)
    body = _polish_markdown("\n\n".join(sections))
    if not body:
        raise ConversionError("No data was found in this Excel (.xls) file.")
    return f"# {title}\n\n{body}", "doc2md:xlrd", {"sheets": wb.nsheets, "tables": tables_count}, warnings


def _convert_legacy_cli(data: bytes, ext: str, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    tools = ("antiword", "catdoc") if ext == "doc" else ("catppt",)
    tool = next((t for t in tools if shutil.which(t)), None)
    if tool is None:
        raise ConversionError(f"Legacy .{ext} converter is unavailable on this host. Save it as .{ext}x and upload again.")
    with tempfile.NamedTemporaryFile(suffix=f".{ext}", delete=True) as tf:
        tf.write(data)
        tf.flush()
        cmd = [tool, "-w", "0", tf.name] if tool == "antiword" else [tool, tf.name]
        try:
            proc = subprocess.run(cmd, capture_output=True, timeout=30, check=False)
        except subprocess.TimeoutExpired as exc:
            raise ConversionError(f"Timed out converting .{ext} file.") from exc
        if proc.returncode != 0 and tool == "antiword" and shutil.which("catdoc"):
            tool = "catdoc"
            proc = subprocess.run([tool, tf.name], capture_output=True, timeout=30, check=False)
        raw_out = _decode_bytes(proc.stdout)
    if not raw_out.strip():
        raise ConversionError(f"No readable text was found in this .{ext} file. Try saving it as .{ext}x.")
    body = _structure_plain_text(raw_out, title)
    return body, f"doc2md:{tool}", {}, [f"Converted legacy .{ext} via {tool}; .{ext}x preserves richer layout."]


def _odf_text(el: Any) -> str:
    return re.sub(r"\s+", " ", "".join(el.itertext())).strip()


def _odf_table_to_md(table_el: Any, ns: dict[str, str]) -> str:
    rows: list[list[str]] = []
    for row_el in table_el.findall(f"{{{ns['table']}}}table-row"):
        vals: list[str] = []
        for cell in row_el:
            tag = cell.tag
            if tag not in (f"{{{ns['table']}}}table-cell", f"{{{ns['table']}}}covered-table-cell"):
                continue
            repeat = int(cell.get(f"{{{ns['table']}}}number-columns-repeated", "1") or "1")
            txt = _odf_text(cell)
            # Avoid blowing up empty trailing repeated cells (common in Calc .ods exports)
            if repeat > 20 and txt == "":
                break
            vals.extend([txt] * min(repeat, MAX_SHEET_COLS))
            if len(vals) >= MAX_SHEET_COLS:
                break
        if any(v for v in vals):
            rows.append(vals[:MAX_SHEET_COLS])
        if len(rows) >= MAX_SHEET_ROWS:
            break
    return _rows_to_md_table(rows)


def _convert_odf(data: bytes, ext: str, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    ns = {
        "office": "urn:oasis:names:tc:opendocument:xmlns:office:1.0",
        "text": "urn:oasis:names:tc:opendocument:xmlns:text:1.0",
        "table": "urn:oasis:names:tc:opendocument:xmlns:table:1.0",
        "draw": "urn:oasis:names:tc:opendocument:xmlns:drawing:1.0",
        "presentation": "urn:oasis:names:tc:opendocument:xmlns:presentation:1.0",
    }
    try:
        with zipfile.ZipFile(io.BytesIO(data)) as zf:
            if "content.xml" not in zf.namelist():
                raise ConversionError(f"No content found in this .{ext} file.")
            info = zf.getinfo("content.xml")
            if info.file_size > 25 * 1024 * 1024:
                raise ConversionError(f"This .{ext} file is too large to parse safely.")
            root = DefusedET.fromstring(zf.read("content.xml"))
    except ConversionError:
        raise
    except Exception as exc:
        raise ConversionError(f"Could not read this .{ext} file: {exc}") from exc

    blocks: list[str] = []
    meta: dict[str, Any] = {}
    tables_count = 0

    if ext == "odp":
        pages = root.findall(f".//{{{ns['draw']}}}page")
        meta["slides"] = len(pages)
        for idx, page in enumerate(pages, start=1):
            pname = page.get(f"{{{ns['draw']}}}name") or ""
            parts = [f"## Slide {idx}" + (f": {pname}" if pname else "")]
            for p in page.findall(f".//{{{ns['text']}}}p"):
                t = _odf_text(p)
                if t:
                    parts.append(f"- {t}")
            for tbl in page.findall(f".//{{{ns['table']}}}table"):
                tmd = _odf_table_to_md(tbl, ns)
                if tmd:
                    tables_count += 1
                    parts.append(tmd)
            if len(parts) > 1:
                blocks.append("\n\n".join(parts))
    elif ext == "ods":
        tables = root.findall(f".//{{{ns['table']}}}table")
        meta["sheets"] = len(tables)
        for tbl in tables:
            tname = tbl.get(f"{{{ns['table']}}}name") or "Sheet"
            tmd = _odf_table_to_md(tbl, ns)
            if tmd:
                tables_count += 1
                blocks.append(f"## Sheet: {tname}\n\n{tmd}")
    else:  # odt
        body_el = root.find(f".//{{{ns['office']}}}text")
        if body_el is None:
            body_el = root
        for child in body_el:
            if child.tag == f"{{{ns['text']}}}h":
                lvl = max(1, min(6, int(child.get(f"{{{ns['text']}}}outline-level", "1") or "1")))
                t = _odf_text(child)
                if t:
                    blocks.append(f"{'#' * lvl} {t}")
            elif child.tag == f"{{{ns['text']}}}p":
                t = _odf_text(child)
                if t:
                    blocks.append(t)
            elif child.tag == f"{{{ns['text']}}}list":
                items = [f"- {_odf_text(li)}" for li in child.findall(f"{{{ns['text']}}}list-item") if _odf_text(li)]
                if items:
                    blocks.append("\n".join(items))
            elif child.tag == f"{{{ns['table']}}}table":
                tmd = _odf_table_to_md(child, ns)
                if tmd:
                    tables_count += 1
                    blocks.append(tmd)

    meta["tables"] = tables_count
    body = _polish_markdown("\n\n".join(blocks))
    if not body:
        raise ConversionError(f"No readable text was found in this .{ext} file.")
    if not re.match(r"^#\s+", body):
        body = f"# {title}\n\n{body}"
    return body, "doc2md:odf-xml", meta, []


def _convert_html(data: bytes, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    raw = _decode_bytes(data)
    soup = BeautifulSoup(raw, "lxml")
    page_title = title
    if soup.title and soup.title.string and soup.title.string.strip():
        page_title = soup.title.string.strip()[:120]
    for tag in soup(["script", "style", "noscript", "svg", "iframe", "template"]):
        tag.decompose()
    main = soup.find("main") or soup.find("article")
    target = main if main is not None and len(main.get_text(" ", strip=True)) > 80 else (soup.body or soup)
    md = html_to_markdown(str(target), heading_style="ATX", bullets="-", strip=["img"])
    body = _polish_markdown(md)
    if not body:
        raise ConversionError("No readable text was found in this HTML file.")
    if not re.match(r"^#\s+", body):
        body = f"# {page_title}\n\n{body}"
    return body, "doc2md:markdownify", {}, []


def _convert_rtf(data: bytes, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    from striprtf.striprtf import rtf_to_text

    raw = _decode_bytes(data)
    try:
        txt = rtf_to_text(raw)
    except Exception as exc:
        raise ConversionError(f"Could not read this RTF file: {exc}") from exc
    body = _structure_plain_text(txt, title)
    if not body:
        raise ConversionError("No text was found in this RTF file.")
    return body, "doc2md:striprtf", {}, []


def _convert_csv(data: bytes, ext: str, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    raw = _decode_bytes(data)
    if not raw.strip():
        raise ConversionError("This spreadsheet file is empty.")
    delimiter = "\t" if ext == "tsv" else ","
    if ext == "csv":
        try:
            dialect = csv.Sniffer().sniff(raw[:4096], delimiters=",;\t|")
            delimiter = dialect.delimiter
        except Exception:
            delimiter = ","
    reader = csv.reader(io.StringIO(raw), delimiter=delimiter)
    rows: list[list[str]] = []
    truncated = False
    for idx, row in enumerate(reader):
        if idx >= MAX_SHEET_ROWS:
            truncated = True
            break
        if any(c.strip() for c in row):
            rows.append(row[:MAX_SHEET_COLS])
    tmd = _rows_to_md_table(rows)
    if not tmd:
        raise ConversionError("No rows were found in this CSV/TSV file.")
    warnings = [f"Truncated at {MAX_SHEET_ROWS} rows."] if truncated else []
    body = f"# {title}\n\n{tmd}" + (f"\n\n*Note: truncated at {MAX_SHEET_ROWS} rows.*" if truncated else "")
    return body, "doc2md:csv", {"tables": 1}, warnings


def _json_to_md(obj: Any, level: int = 2) -> str:
    if isinstance(obj, list) and obj and all(isinstance(x, dict) for x in obj[:50]):
        keys: list[str] = []
        for item in obj[:50]:
            for k in item.keys():
                if k not in keys:
                    keys.append(str(k))
                if len(keys) >= 12:
                    break
        # Render flat lists of dicts as crisp Markdown tables
        if keys and all(not isinstance(item.get(k), (dict, list)) for item in obj[:50] for k in keys):
            rows = [keys] + [[item.get(k, "") for k in keys] for item in obj[:MAX_SHEET_ROWS]]
            return _rows_to_md_table(rows)
    if isinstance(obj, dict) and level <= 4:
        parts: list[str] = []
        scalars: list[str] = []
        for k, v in obj.items():
            if isinstance(v, (dict, list)) and v:
                if scalars:
                    parts.append("\n".join(scalars))
                    scalars = []
                parts.append(f"{'#' * level} {k}\n\n{_json_to_md(v, level + 1)}")
            else:
                scalars.append(f"- **{k}:** {json.dumps(v, ensure_ascii=False) if isinstance(v, (dict, list)) else v}")
        if scalars:
            parts.append("\n".join(scalars))
        return "\n\n".join(parts)
    return "```json\n" + json.dumps(obj, ensure_ascii=False, indent=2) + "\n```"


def _convert_json(data: bytes, ext: str, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    raw = _decode_bytes(data)
    if ext in ("jsonl", "ndjson"):
        items = []
        for line in raw.splitlines():
            line = line.strip()
            if not line:
                continue
            try:
                items.append(json.loads(line))
            except Exception:
                items.append({"raw": line})
        if not items:
            raise ConversionError("This JSONL file is empty.")
        return f"# {title}\n\n{_json_to_md(items, 2)}", "doc2md:jsonl", {}, []
    try:
        obj = json.loads(raw)
    except Exception:
        return f"# {title}\n\n```json\n{raw.strip()}\n```", "doc2md:json-raw", {}, ["Malformed JSON kept as raw fenced block."]
    return f"# {title}\n\n{_json_to_md(obj, 2)}", "doc2md:json", {}, []


def _convert_xml_svg(data: bytes, ext: str, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    raw = _decode_bytes(data)
    if ext == "svg":
        try:
            root = DefusedET.fromstring(raw)
            texts = [t.strip() for t in root.itertext() if t and t.strip()]
            if texts:
                return f"# {title}\n\n" + "\n".join(f"- {t}" for t in texts), "doc2md:svg", {}, []
        except Exception:
            pass
    return f"# {title}\n\n```xml\n{raw.strip()}\n```", f"doc2md:{ext}", {}, []


def _convert_epub(data: bytes, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    chapters: list[str] = []
    try:
        with zipfile.ZipFile(io.BytesIO(data)) as zf:
            names = set(zf.namelist())
            ordered: list[str] = []
            if "META-INF/container.xml" in names:
                cont = DefusedET.fromstring(zf.read("META-INF/container.xml"))
                rf = cont.find(".//{*}rootfile")
                if rf is not None and rf.get("full-path") in names:
                    opf_path = rf.get("full-path")
                    opf_dir = str(PurePosixPath(opf_path).parent)
                    opf = DefusedET.fromstring(zf.read(opf_path))
                    manifest: dict[str, str] = {}
                    for item in opf.findall(".//{*}manifest/{*}item"):
                        iid, href = item.get("id"), item.get("href")
                        if iid and href:
                            full = href if opf_dir in ("", ".") else f"{opf_dir}/{href}"
                            manifest[iid] = full
                    for iref in opf.findall(".//{*}spine/{*}itemref"):
                        idref = iref.get("idref")
                        if idref in manifest and manifest[idref] in names:
                            ordered.append(manifest[idref])
            if not ordered:
                ordered = sorted(n for n in names if n.lower().endswith((".xhtml", ".html", ".htm")))
            total_read = 0
            for path in ordered[:80]:
                info = zf.getinfo(path)
                if info.file_size > 5 * 1024 * 1024 or total_read + info.file_size > MAX_ZIP_TOTAL_BYTES:
                    break
                total_read += info.file_size
                soup = BeautifulSoup(_decode_bytes(zf.read(path)), "lxml")
                for tag in soup(["script", "style", "noscript", "svg"]):
                    tag.decompose()
                md = _polish_markdown(html_to_markdown(str(soup.body or soup), heading_style="ATX", bullets="-", strip=["img"]))
                if md:
                    chapters.append(md)
    except Exception as exc:
        raise ConversionError(f"Could not read this EPUB file: {exc}") from exc
    if not chapters:
        raise ConversionError("No readable text was found in this EPUB file.")
    body = _polish_markdown(f"# {title}\n\n" + "\n\n---\n\n".join(chapters))
    return body, "doc2md:epub", {"pages": len(chapters)}, []


def _convert_eml(data: bytes, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    msg = email.message_from_bytes(data, policy=email.policy.default)
    headers: list[str] = []
    for k in ("Subject", "From", "To", "Cc", "Date"):
        v = msg.get(k)
        if v:
            headers.append(f"- **{k}:** {str(v).strip()}")
    subj = str(msg.get("Subject") or title).strip()[:120]
    body_text = ""
    attachments: list[str] = []
    if msg.is_multipart():
        html_part = ""
        for part in msg.walk():
            disp = str(part.get_content_disposition() or "")
            ctype = part.get_content_type()
            fname = part.get_filename()
            if fname or disp == "attachment":
                attachments.append(fname or ctype)
                continue
            if ctype == "text/plain" and not body_text:
                body_text = _decode_bytes(part.get_payload(decode=True) or b"")
            elif ctype == "text/html" and not html_part:
                html_part = _decode_bytes(part.get_payload(decode=True) or b"")
        if not body_text and html_part:
            soup = BeautifulSoup(html_part, "lxml")
            for tag in soup(["script", "style", "noscript", "svg"]):
                tag.decompose()
            body_text = html_to_markdown(str(soup.body or soup), heading_style="ATX", bullets="-", strip=["img"])
    else:
        payload = msg.get_payload(decode=True) or b""
        if msg.get_content_type() == "text/html":
            soup = BeautifulSoup(_decode_bytes(payload), "lxml")
            for tag in soup(["script", "style", "noscript", "svg"]):
                tag.decompose()
            body_text = html_to_markdown(str(soup.body or soup), heading_style="ATX", bullets="-", strip=["img"])
        else:
            body_text = _decode_bytes(payload)
    sections = [f"# {subj}"]
    if headers:
        sections.append("\n".join(headers))
    if body_text.strip():
        sections.append(_polish_markdown(body_text))
    if attachments:
        sections.append("## Attachments\n\n" + "\n".join(f"- {a}" for a in attachments))
    body = _polish_markdown("\n\n".join(sections))
    return body, "doc2md:email", {}, []


def _convert_mbox(data: bytes, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    raw = _decode_bytes(data)
    parts = re.split(r"(?m)^From .+\n", raw)
    blocks: list[str] = []
    for idx, chunk in enumerate(parts[:50], start=1):
        chunk = chunk.strip()
        if not chunk:
            continue
        b, _, _, _ = _convert_eml(chunk.encode("utf-8"), f"Message {idx}")
        blocks.append(re.sub(r"^# ", "## ", b, count=1))
    if not blocks:
        raise ConversionError("No emails were found in this .mbox archive.")
    return _polish_markdown(f"# {title}\n\n" + "\n\n---\n\n".join(blocks)), "doc2md:mbox", {}, []


def _convert_ipynb(data: bytes, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    try:
        nb = json.loads(_decode_bytes(data))
    except Exception as exc:
        raise ConversionError(f"Could not parse Jupyter notebook: {exc}") from exc
    lang = ((nb.get("metadata") or {}).get("kernelspec") or {}).get("language") or "python"
    blocks: list[str] = [f"# {title}"]
    for cell in nb.get("cells") or []:
        ctype = cell.get("cell_type")
        src = "".join(cell.get("source") or []).strip()
        if not src:
            continue
        if ctype == "markdown":
            blocks.append(src)
        elif ctype == "code":
            blocks.append(f"```{lang}\n{src}\n```")
            outs: list[str] = []
            for o in cell.get("outputs") or []:
                if isinstance(o.get("text"), list):
                    outs.append("".join(o["text"]).strip())
                elif isinstance((o.get("data") or {}).get("text/plain"), list):
                    outs.append("".join(o["data"]["text/plain"]).strip())
            out_txt = "\n".join(x for x in outs if x)[:1200]
            if out_txt:
                blocks.append(f"Output:\n\n```text\n{out_txt}\n```")
    return _polish_markdown("\n\n".join(blocks)), "doc2md:ipynb", {}, []


def _convert_subtitles(data: bytes, ext: str, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    raw = _clean_text(_decode_bytes(data))
    if ext == "vtt":
        raw = re.sub(r"^WEBVTT.*?\n\n", "", raw, flags=re.DOTALL)
    lines: list[str] = []
    current_time = ""
    for ln in raw.split("\n"):
        s = ln.strip()
        if not s or re.fullmatch(r"\d+", s) or s.startswith(("NOTE", "STYLE", "REGION")):
            continue
        tm = re.match(r"^(\d{2}:\d{2}:\d{2})[.,]\d+\s*-->", s)
        if tm:
            hhmm = tm.group(1)
            if hhmm[:5] != current_time:
                current_time = hhmm[:5]
                lines.append(f"\n### [{current_time}]\n")
            continue
        s = re.sub(r"<[^>]+>", "", s)
        if s and (not lines or lines[-1] != s):
            lines.append(s)
    text = " ".join(lines)
    text = re.sub(r"\s*### \[", "\n\n### [", text)
    text = re.sub(r"\]\s+", "]\n\n", text)
    body = _polish_markdown(f"# {title}\n\n{text}")
    if not body or len(lines) == 0:
        raise ConversionError(f"No transcript text was found in this .{ext} file.")
    return body, f"doc2md:{ext}", {}, []


def _convert_image_ocr(data: bytes, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    from PIL import Image

    if not shutil.which("tesseract"):
        raise ConversionError("OCR engine (tesseract) is not installed on this host.")
    try:
        img = Image.open(io.BytesIO(data))
        w, h = img.size
        text = _ocr_image_obj(img)
    except Exception as exc:
        raise ConversionError(f"Could not read or OCR this image: {exc}") from exc
    if not text:
        raise ConversionError("No readable text was detected in this image.")
    body = _structure_plain_text(text, title)
    return body, "doc2md:tesseract-ocr", {"ocr_used": True, "image_size": f"{w}x{h}"}, ["Text extracted via OCR; verify numbers/tables if handwritten or blurry."]


def _convert_zip(data: bytes, title: str) -> tuple[str, str, dict[str, Any], list[str]]:
    warnings: list[str] = []
    sections: list[str] = []
    total_read = 0
    count = 0
    try:
        with zipfile.ZipFile(io.BytesIO(data)) as zf:
            for info in zf.infolist():
                if info.is_dir():
                    continue
                name = info.filename.replace("\\", "/")
                if ".." in PurePosixPath(name).parts or name.startswith("/"):
                    continue
                base = PurePosixPath(name).name
                if base.startswith(".") or base.startswith("__MACOSX"):
                    continue
                sub_ext = PurePosixPath(base).suffix.lstrip(".").lower()
                if sub_ext == "zip" or sub_ext not in SUPPORTED_EXTENSIONS:
                    continue
                if count >= MAX_ZIP_ENTRIES:
                    warnings.append(f"ZIP archive capped at {MAX_ZIP_ENTRIES} supported files.")
                    break
                remaining = MAX_ZIP_TOTAL_BYTES - total_read
                if remaining <= 0:
                    warnings.append("ZIP archive total extracted size limit reached.")
                    break
                entry_cap = min(MAX_FILE_BYTES, remaining)
                with zf.open(info, "r") as ef:
                    sub_bytes = ef.read(entry_cap + 1)
                if len(sub_bytes) > entry_cap:
                    warnings.append(f"Skipped '{base}' (size limit reached).")
                    continue
                total_read += len(sub_bytes)
                try:
                    sub_res = convert_to_markdown(base, sub_bytes, include_frontmatter=False)
                    sections.append(f"## File: {base}\n\n{sub_res.body_markdown}")
                    count += 1
                except ConversionError as ce:
                    warnings.append(f"Skipped '{base}': {ce}")
    except zipfile.BadZipFile as exc:
        raise ConversionError("This ZIP archive is corrupted.") from exc
    if not sections:
        raise ConversionError("No supported readable files were found inside this ZIP archive.")
    return _polish_markdown(f"# {title}\n\n" + "\n\n---\n\n".join(sections)), "doc2md:zip", {"pages": count}, warnings


# ------------------------------------------------------------------ public API

def convert_to_markdown(
    filename: str,
    data: bytes,
    *,
    include_frontmatter: bool = True,
    title_override: str | None = None,
) -> ConversionResult:
    """Converts any supported file into clean, structured Markdown with metadata."""
    clean_name = PurePosixPath(filename.replace("\\", "/")).name or "document.txt"
    ext = PurePosixPath(clean_name).suffix.lstrip(".").lower()
    if not ext and clean_name.lower() == "dockerfile":
        ext = "dockerfile"
    if ext not in SUPPORTED_EXTENSIONS:
        raise ConversionError(
            f"Unsupported file type '.{ext or 'unknown'}'. Supported: PDF, Word (.docx/.doc), "
            "PowerPoint (.pptx/.ppt), Excel (.xlsx/.xls), OpenDocument (.odt/.odp/.ods), HTML, RTF, "
            "CSV/TSV, JSON/JSONL, XML/SVG, YAML/TOML/INI, EPUB, EML/MBOX, IPYNB, SRT/VTT, images (OCR), "
            "ZIP, Markdown, text, and code files."
        )
    if not data:
        raise ConversionError("This file is empty.")
    if len(data) > MAX_FILE_BYTES:
        raise ConversionError(f"This file is larger than {MAX_FILE_BYTES // (1024 * 1024)} MB.", status_code=413)

    title = (title_override or "").strip()[:120] or _title_from_filename(clean_name)

    if ext in ("txt", "md", "markdown", "log", "rst", "adoc", "asciidoc", "org", "tex", "wiki"):
        if b"\x00" in data[:8000] and not data.startswith((b"\xff\xfe", b"\xfe\xff")):
            raise ConversionError("This file is binary, not a text file.")
        raw_text = _decode_bytes(data)
        if ext in ("md", "markdown"):
            body = _polish_markdown(raw_text)
            engine = "doc2md:markdown-polish"
        else:
            body = _structure_plain_text(raw_text, title)
            engine = f"doc2md:{ext}"
        meta: dict[str, Any] = {}
        warnings: list[str] = []
    elif ext == "pdf":
        body, engine, meta, warnings = _convert_pdf(data, title)
    elif ext in ("docx", "docm"):
        body, engine, meta, warnings = _convert_docx(data, title)
    elif ext in ("pptx", "pptm"):
        body, engine, meta, warnings = _convert_pptx(data, title)
    elif ext in ("xlsx", "xlsm"):
        body, engine, meta, warnings = _convert_xlsx(data, title)
    elif ext == "xls":
        body, engine, meta, warnings = _convert_xls(data, title)
    elif ext in ("doc", "ppt"):
        body, engine, meta, warnings = _convert_legacy_cli(data, ext, title)
    elif ext in ("odt", "odp", "ods"):
        body, engine, meta, warnings = _convert_odf(data, ext, title)
    elif ext in ("html", "htm", "xhtml"):
        body, engine, meta, warnings = _convert_html(data, title)
    elif ext == "rtf":
        body, engine, meta, warnings = _convert_rtf(data, title)
    elif ext in ("csv", "tsv"):
        body, engine, meta, warnings = _convert_csv(data, ext, title)
    elif ext in ("json", "jsonl", "ndjson"):
        body, engine, meta, warnings = _convert_json(data, ext, title)
    elif ext in ("xml", "svg"):
        body, engine, meta, warnings = _convert_xml_svg(data, ext, title)
    elif ext == "epub":
        body, engine, meta, warnings = _convert_epub(data, title)
    elif ext == "eml":
        body, engine, meta, warnings = _convert_eml(data, title)
    elif ext == "mbox":
        body, engine, meta, warnings = _convert_mbox(data, title)
    elif ext == "ipynb":
        body, engine, meta, warnings = _convert_ipynb(data, title)
    elif ext in ("srt", "vtt"):
        body, engine, meta, warnings = _convert_subtitles(data, ext, title)
    elif ext in IMAGE_EXTS:
        body, engine, meta, warnings = _convert_image_ocr(data, title)
    elif ext == "zip":
        body, engine, meta, warnings = _convert_zip(data, title)
    elif ext in CONFIG_EXTS or ext in CODE_EXTS:
        if b"\x00" in data[:8000] and not data.startswith((b"\xff\xfe", b"\xfe\xff")):
            raise ConversionError("This file is binary, not a text file.")
        lang_tag = CODE_LANG_MAP.get(ext, ext)
        raw_text = _clean_text(_decode_bytes(data))
        body = f"# {title}\n\n```{lang_tag}\n{raw_text}\n```"
        engine = "doc2md:code"
        meta = {}
        warnings = []
    else:
        raise ConversionError(f"Unsupported file type '.{ext}'.")

    body = _polish_markdown(body)
    if not body:
        raise ConversionError("No readable text was found in this file.")
    if len(body) > MAX_OUTPUT_CHARS:
        body = body[:MAX_OUTPUT_CHARS].rstrip() + "\n\n[… converted Markdown truncated at limit]"
        warnings.append(f"Converted Markdown truncated at {MAX_OUTPUT_CHARS:,} characters.")

    headings_count = len(re.findall(r"(?m)^#{1,6}\s+", body))
    tables_count = int(meta.get("tables", 0) or 0)
    if tables_count == 0:
        tables_count = len(re.findall(r"(?m)^\|(?:\s*:?-{3,}:?\s*\|)+\s*$", body))
    meta["headings"] = headings_count
    meta["tables"] = tables_count
    language = _detect_language(body)
    word_count = len(re.findall(r"[\w\u0600-\u06FF]+", body, re.UNICODE))
    md_filename = _markdown_filename(clean_name)

    if include_frontmatter:
        # Strip any pre-existing frontmatter only if we're wrapping a newly converted file
        body_for_fm = body
        if ext in ("md", "markdown") and body.startswith("---\n"):
            full_md = body
        else:
            fm = _build_frontmatter(title, clean_name, ext, engine, language, word_count, meta)
            full_md = f"{fm}\n\n{body_for_fm}"
    else:
        full_md = body

    return ConversionResult(
        markdown=full_md,
        body_markdown=body,
        title=title,
        filename=clean_name,
        markdown_filename=md_filename,
        source_format=ext,
        engine=engine,
        language=language,
        word_count=word_count,
        char_count=len(full_md),
        warnings=warnings,
        meta=meta,
    )
