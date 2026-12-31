"""HTTP API for Agent Factory's Document-to-Markdown conversion service."""
from __future__ import annotations

import base64
import binascii
import shutil

from fastapi import FastAPI, HTTPException
from pydantic import BaseModel, Field

from converters import (
    MAX_FILE_BYTES,
    SUPPORTED_EXTENSIONS,
    ConversionError,
    convert_to_markdown,
)

app = FastAPI(title="agentfactory-doc2md", version="1.0.0")


class ConvertRequest(BaseModel):
    filename: str = Field(..., min_length=1, max_length=240)
    data_base64: str = Field(..., min_length=1)
    include_frontmatter: bool = True
    title: str | None = Field(default=None, max_length=120)


@app.get("/health")
def health() -> dict:
    return {
        "ok": True,
        "service": "doc2md",
        "extensions": SUPPORTED_EXTENSIONS,
        "tools": {
            "ocr": shutil.which("tesseract") is not None,
            "doc": shutil.which("antiword") is not None or shutil.which("catdoc") is not None,
            "ppt": shutil.which("catppt") is not None,
        },
        "max_file_mb": MAX_FILE_BYTES // (1024 * 1024),
    }


@app.get("/formats")
def formats() -> dict:
    return {"extensions": SUPPORTED_EXTENSIONS, "count": len(SUPPORTED_EXTENSIONS)}


@app.post("/convert")
def convert(req: ConvertRequest) -> dict:
    # Reject obviously oversized base64 before allocating decoded bytes.
    max_b64_len = (MAX_FILE_BYTES * 4 // 3) + 64
    if len(req.data_base64) > max_b64_len:
        raise HTTPException(
            status_code=413,
            detail=f"This file is larger than {MAX_FILE_BYTES // (1024 * 1024)} MB.",
        )
    try:
        raw = base64.b64decode(req.data_base64, validate=True)
    except (binascii.Error, ValueError) as exc:
        raise HTTPException(status_code=422, detail="Invalid base64 file content.") from exc
    if len(raw) > MAX_FILE_BYTES:
        raise HTTPException(
            status_code=413,
            detail=f"This file is larger than {MAX_FILE_BYTES // (1024 * 1024)} MB.",
        )
    try:
        res = convert_to_markdown(
            req.filename,
            raw,
            include_frontmatter=req.include_frontmatter,
            title_override=req.title,
        )
    except ConversionError as exc:
        raise HTTPException(status_code=exc.status_code, detail=str(exc)) from exc
    except Exception as exc:
        raise HTTPException(status_code=422, detail=f"Could not convert file to Markdown: {type(exc).__name__}") from exc

    return {
        "title": res.title,
        "filename": res.filename,
        "markdown_filename": res.markdown_filename,
        "source_format": res.source_format,
        "engine": res.engine,
        "language": res.language,
        "word_count": res.word_count,
        "char_count": res.char_count,
        "markdown": res.markdown,
        "body_markdown": res.body_markdown,
        "warnings": res.warnings,
        "meta": res.meta,
    }
