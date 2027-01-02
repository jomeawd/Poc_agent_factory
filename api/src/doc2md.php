<?php
declare(strict_types=1);

/*
 * Document-to-Markdown (doc2md) conversion pipeline.
 *
 * Every file uploaded to Knowledge, Fine Tuning (RAG), or Agent Father is converted
 * to clean, structured Markdown (.md) with YAML frontmatter BEFORE entering chunking
 * or RAG indexing.
 *
 * Primary engine: the dedicated `doc2md` FastAPI microservice (PyMuPDF4LLM, Tesseract
 * OCR EN/AR/FR, python-docx, python-pptx + speaker notes, openpyxl, xlrd, antiword/catdoc,
 * ODF XML, markdownify, striprtf, EPUB, EML/MBOX, IPYNB, SRT/VTT, CSV/TSV, JSON/JSONL,
 * SVG, ZIP, code fencing, and plain-text structurer).
 *
 * Fallback engine: pure-PHP structured Markdown converter so unit tests and minimal
 * deployments without the doc2md container still produce clean Markdown seamlessly.
 *
 * Optional AI polish: routes through broker POST /agentfather/markdown-polish using
 * Agent Father's configured provider key (keys never leave the broker).
 */

const DOC2MD_TEXT_EXT = [
    'txt', 'md', 'markdown', 'log', 'rst', 'adoc', 'asciidoc', 'org', 'tex', 'wiki',
];
const DOC2MD_CONFIG_EXT = [
    'yaml', 'yml', 'toml', 'ini', 'cfg', 'conf', 'properties', 'env', 'sql',
];
const DOC2MD_CODE_EXT = [
    'py', 'js', 'mjs', 'cjs', 'ts', 'tsx', 'jsx', 'php', 'css', 'scss', 'go', 'rs',
    'sh', 'bash', 'zsh', 'java', 'kt', 'c', 'h', 'cpp', 'hpp', 'cs', 'rb', 'graphql',
    'proto', 'r', 'swift', 'dart', 'dockerfile',
];
const DOC2MD_IMAGE_EXT = [
    'png', 'jpg', 'jpeg', 'webp', 'bmp', 'tif', 'tiff', 'gif',
];
const DOC2MD_DOC_EXT = [
    'pdf', 'doc', 'docx', 'docm', 'ppt', 'pptx', 'pptm', 'xls', 'xlsx', 'xlsm',
    'odt', 'odp', 'ods', 'html', 'htm', 'xhtml', 'rtf', 'csv', 'tsv',
    'json', 'jsonl', 'ndjson', 'xml', 'svg', 'epub', 'eml', 'mbox',
    'ipynb', 'srt', 'vtt', 'zip',
];
const DOC2MD_EXT = [...DOC2MD_TEXT_EXT, ...DOC2MD_CONFIG_EXT, ...DOC2MD_CODE_EXT, ...DOC2MD_DOC_EXT, ...DOC2MD_IMAGE_EXT];

const DOC2MD_CODE_LANG = [
    'py' => 'python', 'js' => 'javascript', 'mjs' => 'javascript', 'cjs' => 'javascript',
    'ts' => 'typescript', 'tsx' => 'tsx', 'jsx' => 'jsx', 'php' => 'php', 'css' => 'css',
    'scss' => 'scss', 'go' => 'go', 'rs' => 'rust', 'sh' => 'bash', 'bash' => 'bash',
    'zsh' => 'bash', 'java' => 'java', 'kt' => 'kotlin', 'c' => 'c', 'h' => 'c',
    'cpp' => 'cpp', 'hpp' => 'cpp', 'cs' => 'csharp', 'rb' => 'ruby', 'sql' => 'sql',
    'toml' => 'toml', 'ini' => 'ini', 'cfg' => 'ini', 'conf' => 'ini', 'yaml' => 'yaml',
    'yml' => 'yaml', 'json' => 'json', 'xml' => 'xml', 'tex' => 'latex', 'graphql' => 'graphql',
    'proto' => 'protobuf', 'r' => 'r', 'swift' => 'swift', 'dart' => 'dart',
    'dockerfile' => 'dockerfile', 'env' => 'dotenv', 'properties' => 'properties',
];

const DOC2MD_MAX_ZIP_BYTES = 26214400; // 25 MB inflated ceiling for PHP fallback

/** @internal Allows tests to mock the doc2md HTTP microservice. */
function set_doc2md_handler(?callable $handler): void
{
    doc2md_handler($handler, true);
}

function doc2md_handler(?callable $override = null, bool $replace = false): ?callable
{
    static $handler = null;
    if ($replace) {
        $handler = $override;
    }
    return $handler;
}

function doc2md_service_url(): string
{
    return rtrim(trim((string)(getenv('DOC2MD_URL') ?: 'http://doc2md:8103')), '/');
}

/** @return array{0:int,1:?array} HTTP status (0 on transport failure) and decoded JSON body. */
function doc2md_http_post_json(string $url, array $body, int $timeout = 90): array
{
    if (function_exists('fine_tune_http_json')) {
        return fine_tune_http_json('POST', $url, $body, $timeout);
    }
    $payload = json_encode($body, JSON_UNESCAPED_UNICODE);
    if (!is_string($payload) || !function_exists('curl_init')) {
        return [0, null];
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return [0, null];
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => $payload,
    ]);
    $raw = curl_exec($ch);
    $status = (int)(curl_getinfo($ch, CURLINFO_RESPONSE_CODE) ?: 0);
    curl_close($ch);
    if ($raw === false || $status === 0) {
        return [0, null];
    }
    $decoded = json_decode((string)$raw, true);
    return [$status, is_array($decoded) ? $decoded : null];
}

function doc2md_extension_of(string $filename): string
{
    $base = basename(str_replace('\\', '/', $filename));
    $ext = strtolower((string)pathinfo($base, PATHINFO_EXTENSION));
    if ($ext === '' && strtolower($base) === 'dockerfile') {
        return 'dockerfile';
    }
    return $ext;
}

function doc2md_markdown_filename(string $filename): string
{
    $base = basename(str_replace('\\', '/', $filename));
    $stem = (string)pathinfo($base, PATHINFO_FILENAME);
    $safe = trim((string)(preg_replace('/[^\p{L}\p{N}.\- ]+/u', '_', $stem) ?? ''), ' ._');
    if ($safe === '') {
        $safe = 'document';
    }
    return mb_substr($safe, 0, 120) . '.md';
}

function doc2md_detect_language(string $text): string
{
    $sample = mb_substr($text, 0, 8000);
    $ar = preg_match_all('/\p{Arabic}/u', $sample);
    $latin = preg_match_all('/[A-Za-z\x{00C0}-\x{024F}]/u', $sample);
    $total = $ar + $latin;
    if ($total === 0) {
        return 'unknown';
    }
    if ($ar / $total > 0.65) {
        return 'ar';
    }
    if ($latin / $total > 0.65) {
        $fr = preg_match_all('/\b(le|la|les|du|des|un|une|est|sont|pour|dans|avec|sans|sur|par|pas|plus|vous|nous|cette|notre|votre|être|très|mais|qui|que|quoi|aux|chez|donc)\b/iu', $sample);
        $en = preg_match_all('/\b(the|and|is|are|was|were|of|to|for|with|in|on|that|this|your|our|from|have|has|will|can|not)\b/iu', $sample);
        $hasFrAccent = preg_match('/[àâçéèêëîïôùûüœ]/iu', $sample) === 1;
        if (($fr >= 3 && $fr > $en) || ($hasFrAccent && $fr >= 2 && $fr >= $en)) {
            return 'fr';
        }
        return 'en';
    }
    return 'mixed';
}

/**
 * Splits optional YAML frontmatter from a Markdown document.
 * @return array{meta: array<string, mixed>, body: string}
 */
function doc2md_parse_frontmatter(string $md): array
{
    $trimmed = ltrim($md);
    if (!preg_match('/\A---\r?\n(.*?)\r?\n---\r?\n?(.*)\z/s', $trimmed, $m)) {
        return ['meta' => [], 'body' => $md];
    }
    $meta = [];
    foreach (preg_split('/\r?\n/', $m[1]) ?: [] as $line) {
        if (!preg_match('/^([a-zA-Z0-9_]+):\s*(.*)$/', trim($line), $kv)) {
            continue;
        }
        $key = $kv[1];
        $val = trim($kv[2]);
        if ($val === 'true') {
            $meta[$key] = true;
        } elseif ($val === 'false') {
            $meta[$key] = false;
        } elseif (ctype_digit($val)) {
            $meta[$key] = (int)$val;
        } elseif (str_starts_with($val, '"') && str_ends_with($val, '"')) {
            $decoded = json_decode($val, true);
            $meta[$key] = is_string($decoded) ? $decoded : trim($val, '"');
        } else {
            $meta[$key] = trim($val, "'\"");
        }
    }
    return ['meta' => $meta, 'body' => ltrim($m[2])];
}

function doc2md_escape_cell(string $v): string
{
    $v = trim((string)(preg_replace('/\s+/u', ' ', $v) ?? ''));
    return str_replace('|', '\\|', $v);
}

/** @param list<list<string>> $rows */
function doc2md_rows_to_table(array $rows): string
{
    $nonEmpty = [];
    foreach ($rows as $r) {
        $has = false;
        foreach ($r as $c) {
            if (trim((string)$c) !== '') {
                $has = true;
                break;
            }
        }
        if ($has) {
            $nonEmpty[] = $r;
        }
    }
    if ($nonEmpty === []) {
        return '';
    }
    $maxCols = 0;
    foreach ($nonEmpty as $r) {
        $maxCols = max($maxCols, count($r));
    }
    $maxCols = min(60, $maxCols);
    if ($maxCols === 0) {
        return '';
    }
    $norm = [];
    foreach ($nonEmpty as $r) {
        $row = [];
        for ($i = 0; $i < $maxCols; $i++) {
            $row[] = doc2md_escape_cell((string)($r[$i] ?? ''));
        }
        $norm[] = $row;
    }
    $keep = [];
    for ($c = 0; $c < $maxCols; $c++) {
        foreach ($norm as $row) {
            if ($row[$c] !== '') {
                $keep[] = $c;
                break;
            }
        }
    }
    if ($keep === []) {
        return '';
    }
    $header = [];
    foreach ($keep as $c) {
        $header[] = $norm[0][$c];
    }
    $bodyRows = array_slice($norm, 1);
    if (!array_filter($header, fn($h) => $h !== '')) {
        $header = [];
        foreach ($keep as $idx => $_) {
            $header[] = 'Col ' . ($idx + 1);
        }
        $bodyRows = $norm;
    }
    $lines = [
        '| ' . implode(' | ', $header) . ' |',
        '| ' . implode(' | ', array_fill(0, count($keep), '---')) . ' |',
    ];
    foreach ($bodyRows as $row) {
        $vals = [];
        foreach ($keep as $c) {
            $vals[] = $row[$c];
        }
        $lines[] = '| ' . implode(' | ', $vals) . ' |';
    }
    return implode("\n", $lines);
}

function doc2md_polish(string $md): string
{
    $md = knowledge_clean_text($md);
    if ($md === '') {
        return '';
    }
    $out = [];
    $inFence = false;
    foreach (explode("\n", $md) as $line) {
        $trim = trim($line);
        if (str_starts_with($trim, '```')) {
            $inFence = !$inFence;
            $out[] = rtrim($line);
            continue;
        }
        if ($inFence) {
            $out[] = rtrim($line);
            continue;
        }
        if (preg_match('/^(#{1,6})([^\s#].*)$/', $trim, $m)) {
            $out[] = $m[1] . ' ' . trim($m[2]);
            continue;
        }
        if (preg_match('/^[•▪▸‣◦●■]\s*(.+)$/u', $trim, $m)) {
            $out[] = '- ' . trim($m[1]);
            continue;
        }
        if (preg_match('/^[_=]{6,}$/', $trim)) {
            $out[] = '---';
            continue;
        }
        $out[] = rtrim($line);
    }
    return trim((string)(preg_replace("/\n{3,}/", "\n\n", implode("\n", $out)) ?? ''));
}

function doc2md_structure_plain_text(string $text, string $title): string
{
    $cleaned = knowledge_clean_text($text);
    if ($cleaned === '') {
        return '';
    }
    if (preg_match('/(^#{1,6}\s|^\|.+\|$|^```)/m', $cleaned)) {
        return doc2md_polish($cleaned);
    }
    $lines = explode("\n", $cleaned);
    $n = count($lines);
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $line = rtrim($lines[$i]);
        $trim = trim($line);
        if ($trim === '') {
            $out[] = '';
            continue;
        }
        if ($i + 1 < $n) {
            $nxt = trim($lines[$i + 1]);
            if (preg_match('/^={3,}$/', $nxt) && mb_strlen($trim) <= 120) {
                $out[] = '# ' . $trim;
                $i++;
                continue;
            }
            if (preg_match('/^-{3,}$/', $nxt) && mb_strlen($trim) <= 120) {
                $out[] = '## ' . $trim;
                $i++;
                continue;
            }
        }
        if (str_contains($line, "\t")) {
            $block = [];
            $j = $i;
            while ($j < $n && str_contains($lines[$j], "\t")) {
                $block[] = array_map('trim', explode("\t", $lines[$j]));
                $j++;
            }
            if (count($block) >= 2 && min(array_map('count', $block)) >= 2) {
                $out[] = doc2md_rows_to_table($block);
                $i = $j - 1;
                continue;
            }
        }
        if (mb_strlen($trim) >= 3 && mb_strlen($trim) <= 72
            && preg_match('/^[A-Z0-9][A-Z0-9\s&\/\-]+$/', $trim)
            && preg_match('/[A-Z]{3}/', $trim)) {
            $out[] = '## ' . ucwords(strtolower($trim));
            continue;
        }
        if (preg_match('/^[-*•▪▸‣◦●]\s+(.+)$/u', $trim, $m)) {
            $out[] = '- ' . trim($m[1]);
            continue;
        }
        if (mb_strlen($trim) >= 3 && mb_strlen($trim) <= 65
            && str_ends_with($trim, ':')
            && !preg_match('/[.!?]/', $trim)
            && ($i === 0 || trim($lines[$i - 1]) === '')
            && ($i + 1 < $n && trim($lines[$i + 1]) !== '')) {
            $out[] = '### ' . trim(substr($trim, 0, -1));
            continue;
        }
        $out[] = $line;
    }
    $md = doc2md_polish(implode("\n", $out));
    if ($md !== '' && !preg_match('/^#\s+/', $md)) {
        $md = '# ' . $title . "\n\n" . $md;
    }
    return $md;
}

function doc2md_build_frontmatter(string $title, string $filename, string $ext, string $engine, string $lang, int $words, array $meta): string
{
    $enc = fn(string $v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $lines = [
        '---',
        'title: ' . $enc($title),
        'source_file: ' . $enc($filename),
        'source_format: ' . $enc($ext),
        'converted_by: ' . $enc($engine),
        'language: ' . $enc($lang),
        'word_count: ' . $words,
        'converted_at: ' . $enc(gmdate('Y-m-d\TH:i:s\Z')),
    ];
    foreach (['pages', 'slides', 'sheets', 'tables', 'headings', 'ocr_used'] as $k) {
        if (!array_key_exists($k, $meta)) {
            continue;
        }
        $v = $meta[$k];
        if ($v === null || $v === false || $v === 0 || $v === '') {
            continue;
        }
        $lines[] = $k . ': ' . (is_bool($v) ? ($v ? 'true' : 'false') : (is_int($v) ? (string)$v : $enc((string)$v)));
    }
    $lines[] = '---';
    return implode("\n", $lines);
}

function doc2md_html_to_md(string $html, string $title): string
{
    $pageTitle = $title;
    if (preg_match('#<title[^>]*>(.*?)</title>#is', $html, $tm)) {
        $t = trim(html_entity_decode(strip_tags($tm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($t !== '') {
            $pageTitle = mb_substr($t, 0, 120);
        }
    }
    $html = preg_replace('#<(script|style|noscript|svg|iframe|template)\b.*?</\1>#is', '', $html) ?? '';
    // Convert HTML tables to Markdown tables first
    $html = preg_replace_callback('#<table\b[^>]*>(.*?)</table>#is', function (array $m): string {
        preg_match_all('#<tr\b[^>]*>(.*?)</tr>#is', $m[1], $trMatches);
        $rows = [];
        foreach ($trMatches[1] as $tr) {
            preg_match_all('#<(?:td|th)\b[^>]*>(.*?)</(?:td|th)>#is', $tr, $cMatches);
            if ($cMatches[1] !== []) {
                $rows[] = array_map(fn($c) => html_entity_decode(strip_tags($c), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $cMatches[1]);
            }
        }
        $tbl = doc2md_rows_to_table($rows);
        return $tbl !== '' ? "\n\n" . $tbl . "\n\n" : '';
    }, $html) ?? $html;

    for ($lvl = 1; $lvl <= 6; $lvl++) {
        $hashes = str_repeat('#', $lvl);
        $html = preg_replace_callback("#<h{$lvl}\\b[^>]*>(.*?)</h{$lvl}>#is", function (array $m) use ($hashes): string {
            $inner = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return $inner !== '' ? "\n\n{$hashes} {$inner}\n\n" : '';
        }, $html) ?? $html;
    }
    $html = preg_replace_callback('#<a\b[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>#is', function (array $m): string {
        $href = trim($m[1]);
        $label = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($label === '' || str_starts_with(strtolower($href), 'javascript:')) {
            return $label;
        }
        return "[{$label}]({$href})";
    }, $html) ?? $html;
    $html = preg_replace('#<(?:strong|b)\b[^>]*>(.*?)</(?:strong|b)>#is', '**$1**', $html) ?? $html;
    $html = preg_replace('#<(?:em|i)\b[^>]*>(.*?)</(?:em|i)>#is', '*$1*', $html) ?? $html;
    $html = preg_replace('#<code\b[^>]*>(.*?)</code>#is', '`$1`', $html) ?? $html;
    $html = preg_replace('#<pre\b[^>]*>(.*?)</pre>#is', "\n\n```\n$1\n```\n\n", $html) ?? $html;
    $html = preg_replace('#<blockquote\b[^>]*>(.*?)</blockquote>#is', "\n\n> $1\n\n", $html) ?? $html;
    $html = preg_replace('#<li\b[^>]*>#i', "\n- ", $html) ?? $html;
    $html = preg_replace('#<(?:br|hr)\s*/?>#i', "\n", $html) ?? $html;
    $html = preg_replace('#</(?:p|div|li|section|article|header|footer|ul|ol)>#i', "\n\n", $html) ?? $html;
    $md = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $md = doc2md_polish($md);
    if ($md !== '' && !preg_match('/^#\s+/', $md)) {
        $md = '# ' . $pageTitle . "\n\n" . $md;
    }
    return $md;
}

function doc2md_docx_to_md(string $bytes, string $title): array
{
    $parts = knowledge_zip_entries($bytes, '#^word/(document|footnotes)\.xml$#', DOC2MD_MAX_ZIP_BYTES);
    if (!isset($parts['word/document.xml'])) {
        throw new InvalidArgumentException('no document in this .docx');
    }
    $xml = $parts['word/document.xml'];
    $tables = 0;
    $blocks = [];

    // Walk top-level body children in order (paragraphs + tables)
    $dom = new DOMDocument();
    $prevErr = libxml_use_internal_errors(true);
    $loaded = @$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
    libxml_clear_errors();
    libxml_use_internal_errors($prevErr);

    if ($loaded) {
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        foreach ($xp->query('//w:body/*') ?: [] as $node) {
            if ($node->localName === 'tbl') {
                $rows = [];
                foreach ($xp->query('.//w:tr', $node) ?: [] as $tr) {
                    $row = [];
                    foreach ($xp->query('./w:tc', $tr) ?: [] as $tc) {
                        $tparts = [];
                        foreach ($xp->query('.//w:t', $tc) ?: [] as $t) {
                            $tparts[] = $t->textContent;
                        }
                        $row[] = trim(implode('', $tparts));
                    }
                    if ($row !== []) {
                        $rows[] = $row;
                    }
                }
                $tmd = doc2md_rows_to_table($rows);
                if ($tmd !== '') {
                    $tables++;
                    $blocks[] = $tmd;
                }
            } elseif ($node->localName === 'p') {
                $styleNode = $xp->query('./w:pPr/w:pStyle/@w:val', $node)?->item(0);
                $style = strtolower($styleNode ? $styleNode->nodeValue : '');
                $isList = ($xp->query('./w:pPr/w:numPr', $node)?->length ?? 0) > 0;
                $runs = [];
                foreach ($xp->query('.//w:r|.//w:hyperlink', $node) ?: [] as $r) {
                    if ($r->localName === 'hyperlink') {
                        continue;
                    }
                    $txt = '';
                    foreach ($xp->query('./w:t|./w:tab|./w:br', $r) ?: [] as $el) {
                        $txt .= match ($el->localName) {
                            'tab' => "\t",
                            'br' => "\n",
                            default => $el->textContent,
                        };
                    }
                    if ($txt === '') {
                        continue;
                    }
                    $bold = ($xp->query('./w:rPr/w:b', $r)?->length ?? 0) > 0;
                    $italic = ($xp->query('./w:rPr/w:i', $r)?->length ?? 0) > 0;
                    $core = trim($txt);
                    if ($core !== '' && $bold && $italic) {
                        $txt = str_replace($core, "***{$core}***", $txt);
                    } elseif ($core !== '' && $bold) {
                        $txt = str_replace($core, "**{$core}**", $txt);
                    } elseif ($core !== '' && $italic) {
                        $txt = str_replace($core, "*{$core}*", $txt);
                    }
                    $runs[] = $txt;
                }
                $line = trim(implode('', $runs));
                if ($line === '') {
                    continue;
                }
                if ($style === 'title') {
                    $blocks[] = '# ' . $line;
                } elseif (preg_match('/^heading(\d)$/', $style, $hm)) {
                    $lvl = max(1, min(6, (int)$hm[1]));
                    $blocks[] = str_repeat('#', $lvl) . ' ' . $line;
                } elseif ($isList || str_contains($style, 'list')) {
                    $blocks[] = '- ' . $line;
                } else {
                    $blocks[] = $line;
                }
            }
        }
    } else {
        $blocks[] = knowledge_xml_text($xml);
    }

    if (isset($parts['word/footnotes.xml'])) {
        $fnText = trim(knowledge_xml_text($parts['word/footnotes.xml']));
        if ($fnText !== '') {
            $blocks[] = "## Footnotes\n\n" . $fnText;
        }
    }

    $body = doc2md_polish(implode("\n\n", $blocks));
    if ($body !== '' && !preg_match('/^#\s+/', $body)) {
        $body = '# ' . $title . "\n\n" . $body;
    }
    return [$body, 'php-fallback:docx', ['tables' => $tables]];
}

function doc2md_pptx_to_md(string $bytes, string $title): array
{
    $parts = knowledge_zip_entries($bytes, '#^ppt/(slides/slide|notesSlides/notesSlide)\d+\.xml$#', DOC2MD_MAX_ZIP_BYTES);
    $slides = array_filter($parts, fn($k) => str_starts_with($k, 'ppt/slides/'), ARRAY_FILTER_USE_KEY);
    if ($slides === []) {
        throw new InvalidArgumentException('no slides in this .pptx');
    }
    uksort($slides, fn($a, $b) => (int)preg_replace('/\D/', '', $a) <=> (int)preg_replace('/\D/', '', $b));
    $blocks = [];
    $tables = 0;
    foreach ($slides as $path => $xml) {
        $num = (int)preg_replace('/\D/', '', $path);
        $slideTables = [];
        $xmlNoTbl = preg_replace_callback('#<a:tbl\b[^>]*>(.*?)</a:tbl>#s', function (array $m) use (&$slideTables, &$tables): string {
            preg_match_all('#<a:tr\b[^>]*>(.*?)</a:tr>#s', $m[1], $trs);
            $rows = [];
            foreach ($trs[1] as $tr) {
                preg_match_all('#<a:tc\b[^>]*>(.*?)</a:tc>#s', $tr, $tcs);
                $row = [];
                foreach ($tcs[1] as $tc) {
                    $row[] = trim(knowledge_xml_text($tc, 'a:p'));
                }
                if ($row !== []) {
                    $rows[] = $row;
                }
            }
            $tmd = doc2md_rows_to_table($rows);
            if ($tmd !== '') {
                $tables++;
                $slideTables[] = $tmd;
            }
            return '';
        }, $xml) ?? $xml;
        $lines = array_values(array_filter(array_map('trim', explode("\n", knowledge_xml_text($xmlNoTbl, 'a:p'))), fn($l) => $l !== ''));
        $sTitle = $lines !== [] ? array_shift($lines) : '';
        $sec = $sTitle !== '' ? "## Slide {$num}: {$sTitle}" : "## Slide {$num}";
        $partsOut = [$sec];
        if ($lines !== []) {
            $partsOut[] = implode("\n", array_map(fn($l) => '- ' . $l, $lines));
        }
        foreach ($slideTables as $st) {
            $partsOut[] = $st;
        }
        $notePath = "ppt/notesSlides/notesSlide{$num}.xml";
        if (isset($parts[$notePath])) {
            $notes = trim(knowledge_xml_text($parts[$notePath], 'a:p'));
            if ($notes !== '' && !ctype_digit($notes)) {
                $partsOut[] = "### Speaker Notes\n\n" . $notes;
            }
        }
        $blocks[] = implode("\n\n", $partsOut);
    }
    $body = '# ' . $title . "\n\n" . doc2md_polish(implode("\n\n", $blocks));
    return [$body, 'php-fallback:pptx', ['slides' => count($slides), 'tables' => $tables]];
}

function doc2md_xlsx_to_md(string $bytes, string $title): array
{
    $parts = knowledge_zip_entries($bytes, '#^xl/(sharedStrings\.xml|worksheets/sheet\d+\.xml|workbook\.xml)$#', DOC2MD_MAX_ZIP_BYTES);
    $shared = [];
    if (isset($parts['xl/sharedStrings.xml'])) {
        preg_match_all('#<si\b[^>]*>(.*?)</si>#s', $parts['xl/sharedStrings.xml'], $mm);
        foreach ($mm[1] as $si) {
            $shared[] = html_entity_decode(strip_tags($si), ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
    }
    $names = [];
    if (isset($parts['xl/workbook.xml'])) {
        preg_match_all('#<sheet\b[^>]*\bname="([^"]*)"#', $parts['xl/workbook.xml'], $nm);
        $names = array_map(fn($n) => html_entity_decode($n, ENT_QUOTES | ENT_XML1, 'UTF-8'), $nm[1]);
    }
    $sheets = array_filter($parts, fn($k) => str_starts_with($k, 'xl/worksheets/'), ARRAY_FILTER_USE_KEY);
    uksort($sheets, fn($a, $b) => (int)preg_replace('/\D/', '', $a) <=> (int)preg_replace('/\D/', '', $b));
    $sections = [];
    $tables = 0;
    $i = 0;
    foreach ($sheets as $xml) {
        $sname = $names[$i] ?? ('Sheet ' . ($i + 1));
        $i++;
        preg_match_all('#<row\b[^>]*>(.*?)</row>#s', $xml, $rowM);
        $rows = [];
        foreach (array_slice($rowM[1], 0, 2000) as $row) {
            preg_match_all('#<c\b([^>]*?)(?:/>|>(.*?)</c>)#s', $row, $cells, PREG_SET_ORDER);
            $vals = [];
            foreach ($cells as $c) {
                $attrs = $c[1];
                $inner = $c[2] ?? '';
                $v = preg_match('#<v>(.*?)</v>#s', $inner, $vm) ? $vm[1] : strip_tags($inner);
                if (preg_match('/\bt="s"/', $attrs)) {
                    $v = $shared[(int)$v] ?? '';
                } else {
                    $v = html_entity_decode($v, ENT_QUOTES | ENT_XML1, 'UTF-8');
                }
                $vals[] = trim($v);
            }
            if ($vals !== []) {
                $rows[] = $vals;
            }
        }
        $tmd = doc2md_rows_to_table($rows);
        if ($tmd !== '') {
            $tables++;
            $sections[] = "## Sheet: {$sname}\n\n{$tmd}";
        }
    }
    $body = '# ' . $title . "\n\n" . doc2md_polish(implode("\n\n", $sections));
    return [$body, 'php-fallback:xlsx', ['sheets' => count($sheets), 'tables' => $tables]];
}

function doc2md_csv_to_md(string $bytes, string $ext, string $title): array
{
    $raw = knowledge_clean_text($bytes);
    if ($raw === '') {
        throw new InvalidArgumentException('empty CSV/TSV file');
    }
    $delim = $ext === 'tsv' ? "\t" : ',';
    if ($ext === 'csv') {
        $firstLine = strtok($raw, "\n") ?: '';
        $best = ',';
        $bestCount = substr_count($firstLine, ',');
        foreach ([';', "\t", '|'] as $cand) {
            $cnt = substr_count($firstLine, $cand);
            if ($cnt > $bestCount) {
                $bestCount = $cnt;
                $best = $cand;
            }
        }
        $delim = $best;
    }
    $fp = fopen('php://temp', 'r+');
    fwrite($fp, $raw);
    rewind($fp);
    $rows = [];
    while (($row = fgetcsv($fp, 0, $delim, '"', '')) !== false && count($rows) < 2000) {
        $rows[] = array_map(fn($c) => (string)$c, $row);
    }
    fclose($fp);
    $tmd = doc2md_rows_to_table($rows);
    if ($tmd === '') {
        throw new InvalidArgumentException('no rows in CSV/TSV');
    }
    return ['# ' . $title . "\n\n" . $tmd, 'php-fallback:csv', ['tables' => 1]];
}

function doc2md_json_value_to_md(mixed $obj, int $level = 2): string
{
    if (is_array($obj) && $obj !== [] && array_is_list($obj) && is_array($obj[0] ?? null)) {
        $keys = [];
        $flat = true;
        foreach (array_slice($obj, 0, 50) as $item) {
            if (!is_array($item)) {
                $flat = false;
                break;
            }
            foreach ($item as $k => $v) {
                if (is_array($v)) {
                    $flat = false;
                    break 2;
                }
                if (!in_array((string)$k, $keys, true) && count($keys) < 12) {
                    $keys[] = (string)$k;
                }
            }
        }
        if ($flat && $keys !== []) {
            $rows = [$keys];
            foreach (array_slice($obj, 0, 500) as $item) {
                $r = [];
                foreach ($keys as $k) {
                    $r[] = (string)($item[$k] ?? '');
                }
                $rows[] = $r;
            }
            return doc2md_rows_to_table($rows);
        }
    }
    if (is_array($obj) && !array_is_list($obj) && $level <= 4) {
        $parts = [];
        $scalars = [];
        foreach ($obj as $k => $v) {
            if (is_array($v) && $v !== []) {
                if ($scalars !== []) {
                    $parts[] = implode("\n", $scalars);
                    $scalars = [];
                }
                $parts[] = str_repeat('#', $level) . " {$k}\n\n" . doc2md_json_value_to_md($v, $level + 1);
            } else {
                $val = is_bool($v) ? ($v ? 'true' : 'false') : (is_array($v) ? '[]' : (string)$v);
                $scalars[] = "- **{$k}:** {$val}";
            }
        }
        if ($scalars !== []) {
            $parts[] = implode("\n", $scalars);
        }
        return implode("\n\n", $parts);
    }
    return "```json\n" . json_encode($obj, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n```";
}

function doc2md_rtf_to_md(string $bytes, string $title): array
{
    $rtf = preg_replace('/\{\\\\fonttbl.*?\}|\{\\\\colortbl.*?\}|\{\\\\stylesheet.*?\}|\{\\\\info.*?\}/s', '', $bytes) ?? $bytes;
    $rtf = preg_replace('/\\\\(par|line|tab)\b ?/i', "\n", $rtf) ?? $rtf;
    $rtf = preg_replace_callback('/\\\\u(-?\d+)\??/', function (array $m): string {
        $code = (int)$m[1];
        if ($code < 0) {
            $code += 65536;
        }
        return mb_chr($code, 'UTF-8') ?: '';
    }, $rtf) ?? $rtf;
    $codepage = str_contains($rtf, '\ansicpg1256') ? 'Windows-1256' : 'Windows-1252';
    $rtf = preg_replace_callback("/\\\\'([0-9a-fA-F]{2})/", function (array $m) use ($codepage): string {
        return mb_convert_encoding(chr(hexdec($m[1])), 'UTF-8', $codepage);
    }, $rtf) ?? $rtf;
    $rtf = preg_replace('/\\\\[a-zA-Z]+-?\d* ?/', '', $rtf) ?? $rtf;
    $txt = str_replace(['{', '}'], '', $rtf);
    return [doc2md_structure_plain_text($txt, $title), 'php-fallback:rtf', []];
}

function doc2md_subtitles_to_md(string $bytes, string $ext, string $title): array
{
    $raw = knowledge_clean_text($bytes);
    if ($ext === 'vtt') {
        $raw = preg_replace('/^WEBVTT.*?\n\n/s', '', $raw) ?? $raw;
    }
    $lines = [];
    $curTime = '';
    foreach (explode("\n", $raw) as $ln) {
        $s = trim($ln);
        if ($s === '' || ctype_digit($s) || preg_match('/^(NOTE|STYLE|REGION)\b/', $s)) {
            continue;
        }
        if (preg_match('/^(\d{2}:\d{2}:\d{2})[.,]\d+\s*-->/', $s, $m)) {
            $hm = substr($m[1], 0, 5);
            if ($hm !== $curTime) {
                $curTime = $hm;
                $lines[] = "\n\n### [{$curTime}]\n\n";
            }
            continue;
        }
        $s = trim(strip_tags($s));
        if ($s !== '') {
            $lines[] = $s;
        }
    }
    $body = doc2md_polish('# ' . $title . "\n\n" . implode(' ', $lines));
    return [$body, "php-fallback:{$ext}", []];
}

function doc2md_ipynb_to_md(string $bytes, string $title): array
{
    $nb = json_decode(knowledge_clean_text($bytes), true);
    if (!is_array($nb)) {
        throw new InvalidArgumentException('invalid Jupyter notebook');
    }
    $lang = (string)($nb['metadata']['kernelspec']['language'] ?? 'python');
    $blocks = ['# ' . $title];
    foreach ((array)($nb['cells'] ?? []) as $cell) {
        $src = trim(implode('', (array)($cell['source'] ?? [])));
        if ($src === '') {
            continue;
        }
        if (($cell['cell_type'] ?? '') === 'markdown') {
            $blocks[] = $src;
        } elseif (($cell['cell_type'] ?? '') === 'code') {
            $blocks[] = "```{$lang}\n{$src}\n```";
        }
    }
    return [doc2md_polish(implode("\n\n", $blocks)), 'php-fallback:ipynb', []];
}

function doc2md_eml_to_md(string $bytes, string $title): array
{
    $raw = str_replace(["\r\n", "\r"], "\n", $bytes);
    $split = explode("\n\n", $raw, 2);
    $hdrBlock = $split[0] ?? '';
    $bodyRaw = $split[1] ?? '';
    $headers = [];
    $subj = $title;
    foreach (explode("\n", $hdrBlock) as $ln) {
        if (preg_match('/^(Subject|From|To|Cc|Date):\s*(.+)$/i', $ln, $m)) {
            $k = ucfirst(strtolower($m[1]));
            $v = trim($m[2]);
            $headers[] = "- **{$k}:** {$v}";
            if ($k === 'Subject' && $v !== '') {
                $subj = mb_substr($v, 0, 120);
            }
        }
    }
    $bodyTxt = str_contains($hdrBlock, 'text/html') ? doc2md_html_to_md($bodyRaw, $subj) : knowledge_clean_text($bodyRaw);
    $parts = ['# ' . $subj];
    if ($headers !== []) {
        $parts[] = implode("\n", $headers);
    }
    if ($bodyTxt !== '') {
        $parts[] = $bodyTxt;
    }
    return [doc2md_polish(implode("\n\n", $parts)), 'php-fallback:eml', []];
}

/**
 * Pure-PHP structured Markdown converter used as fallback when the doc2md microservice
 * is unavailable (e.g. unit tests or minimal setups).
 * @return array{markdown:string, body_markdown:string, title:string, filename:string, markdown_filename:string, source_format:string, engine:string, language:string, word_count:int, char_count:int, warnings:list<string>, meta:array<string,mixed>}
 */
function doc2md_php_convert(string $filename, string $bytes, bool $includeFrontmatter = true, ?string $titleOverride = null): array
{
    $cleanName = basename(str_replace('\\', '/', $filename));
    $ext = doc2md_extension_of($cleanName);
    if (!in_array($ext, DOC2MD_EXT, true)) {
        api_fail(422, "This file type (.$ext) is not supported for RAG conversion.");
    }
    if ($bytes === '') {
        api_fail(422, 'This file is empty.');
    }
    if (in_array($ext, ['doc', 'ppt', 'xls', ...DOC2MD_IMAGE_EXT], true)) {
        api_fail(503, "Converting .$ext files requires the doc2md converter service. Upload .docx/.pptx/.xlsx/.pdf/.md/.txt or enable doc2md.");
    }
    $title = trim((string)($titleOverride ?? ''));
    if ($title === '') {
        $title = knowledge_title_from($cleanName);
    }
    $warnings = [];
    $meta = [];
    try {
        [$body, $engine, $meta] = match (true) {
            in_array($ext, ['md', 'markdown'], true) => (function () use ($bytes): array {
                if (str_contains(substr($bytes, 0, 8000), "\0") && !str_starts_with($bytes, "\xFF\xFE") && !str_starts_with($bytes, "\xFE\xFF")) {
                    throw new InvalidArgumentException('not a text file');
                }
                return [doc2md_polish($bytes), 'php-fallback:markdown', []];
            })(),
            in_array($ext, DOC2MD_TEXT_EXT, true) => (function () use ($bytes, $ext, $title): array {
                if (str_contains(substr($bytes, 0, 8000), "\0") && !str_starts_with($bytes, "\xFF\xFE") && !str_starts_with($bytes, "\xFE\xFF")) {
                    throw new InvalidArgumentException('not a text file');
                }
                return [doc2md_structure_plain_text($bytes, $title), "php-fallback:{$ext}", []];
            })(),
            $ext === 'pdf' => (function () use ($bytes, $title): array {
                $raw = knowledge_clean_text(knowledge_pdf_text($bytes));
                if (!knowledge_readable($raw)) {
                    throw new InvalidArgumentException('no readable text in PDF (may be scanned or use CID/Arabic fonts; start doc2md service for full PyMuPDF4LLM + OCR)');
                }
                return [doc2md_structure_plain_text($raw, $title), 'php-fallback:pdf', []];
            })(),
            in_array($ext, ['docx', 'docm'], true) => doc2md_docx_to_md($bytes, $title),
            in_array($ext, ['pptx', 'pptm'], true) => doc2md_pptx_to_md($bytes, $title),
            in_array($ext, ['xlsx', 'xlsm'], true) => doc2md_xlsx_to_md($bytes, $title),
            in_array($ext, ['odt', 'odp', 'ods'], true) => ['# ' . $title . "\n\n" . doc2md_polish(knowledge_odt_text($bytes)), "php-fallback:{$ext}", []],
            in_array($ext, ['html', 'htm', 'xhtml'], true) => [doc2md_html_to_md($bytes, $title), 'php-fallback:html', []],
            $ext === 'rtf' => doc2md_rtf_to_md($bytes, $title),
            in_array($ext, ['csv', 'tsv'], true) => doc2md_csv_to_md($bytes, $ext, $title),
            in_array($ext, ['json', 'jsonl', 'ndjson'], true) => (function () use ($bytes, $ext, $title): array {
                $raw = knowledge_clean_text($bytes);
                if ($ext === 'json') {
                    $d = json_decode($raw, true);
                    if (is_array($d)) {
                        return ['# ' . $title . "\n\n" . doc2md_json_value_to_md($d), 'php-fallback:json', []];
                    }
                    return ['# ' . $title . "\n\n```json\n{$raw}\n```", 'php-fallback:json-raw', []];
                }
                $items = [];
                foreach (explode("\n", $raw) as $ln) {
                    $ln = trim($ln);
                    if ($ln !== '') {
                        $items[] = json_decode($ln, true) ?? ['raw' => $ln];
                    }
                }
                return ['# ' . $title . "\n\n" . doc2md_json_value_to_md($items), 'php-fallback:jsonl', []];
            })(),
            $ext === 'svg' => (function () use ($bytes, $title): array {
                $t = trim(html_entity_decode(strip_tags($bytes), ENT_QUOTES | ENT_XML1, 'UTF-8'));
                return ['# ' . $title . "\n\n" . doc2md_polish($t), 'php-fallback:svg', []];
            })(),
            $ext === 'xml' => ['# ' . $title . "\n\n```xml\n" . knowledge_clean_text($bytes) . "\n```", 'php-fallback:xml', []],
            in_array($ext, ['srt', 'vtt'], true) => doc2md_subtitles_to_md($bytes, $ext, $title),
            $ext === 'ipynb' => doc2md_ipynb_to_md($bytes, $title),
            $ext === 'eml' => doc2md_eml_to_md($bytes, $title),
            $ext === 'epub' => (function () use ($bytes, $title): array {
                $parts = knowledge_zip_entries($bytes, '#\.(xhtml|html|htm)$#i', DOC2MD_MAX_ZIP_BYTES);
                ksort($parts);
                $chs = [];
                foreach (array_slice($parts, 0, 60) as $html) {
                    $md = doc2md_html_to_md($html, $title);
                    if ($md !== '') {
                        $chs[] = $md;
                    }
                }
                if ($chs === []) {
                    throw new InvalidArgumentException('no readable chapters in EPUB');
                }
                return [doc2md_polish(implode("\n\n---\n\n", $chs)), 'php-fallback:epub', ['pages' => count($chs)]];
            })(),
            $ext === 'mbox' => (function () use ($bytes, $title): array {
                $parts = preg_split('/^From .+\n/m', knowledge_clean_text($bytes)) ?: [];
                $out = [];
                $idx = 0;
                foreach (array_slice($parts, 0, 40) as $p) {
                    if (trim($p) !== '') {
                        [$b] = doc2md_eml_to_md($p, 'Message ' . (++$idx));
                        $out[] = preg_replace('/^# /', '## ', $b, 1);
                    }
                }
                return [doc2md_polish('# ' . $title . "\n\n" . implode("\n\n---\n\n", $out)), 'php-fallback:mbox', []];
            })(),
            $ext === 'zip' => (function () use ($bytes, $title): array {
                $parts = knowledge_zip_entries($bytes, '#\.(txt|md|html|htm|csv|tsv|json|xml|yaml|yml)$#i', DOC2MD_MAX_ZIP_BYTES);
                $secs = [];
                foreach (array_slice($parts, 0, 20, true) as $name => $raw) {
                    $res = doc2md_php_convert(basename($name), $raw, false);
                    $secs[] = '## File: ' . basename($name) . "\n\n" . $res['body_markdown'];
                }
                if ($secs === []) {
                    throw new InvalidArgumentException('no supported text files in ZIP');
                }
                return [doc2md_polish('# ' . $title . "\n\n" . implode("\n\n---\n\n", $secs)), 'php-fallback:zip', ['pages' => count($secs)]];
            })(),
            default => (function () use ($bytes, $ext, $title): array {
                if (str_contains(substr($bytes, 0, 8000), "\0") && !str_starts_with($bytes, "\xFF\xFE") && !str_starts_with($bytes, "\xFE\xFF")) {
                    throw new InvalidArgumentException('not a text file');
                }
                $langTag = DOC2MD_CODE_LANG[$ext] ?? $ext;
                return ['# ' . $title . "\n\n```{$langTag}\n" . knowledge_clean_text($bytes) . "\n```", 'php-fallback:code', []];
            })(),
        };
    } catch (InvalidArgumentException $e) {
        api_fail(422, 'Could not read this file: ' . $e->getMessage() . '.');
    }

    $body = doc2md_polish($body);
    if ($body === '') {
        api_fail(422, 'No readable text was found in this file.');
    }
    $headings = preg_match_all('/^#{1,6}\s+/m', $body);
    $tables = (int)($meta['tables'] ?? 0);
    if ($tables === 0) {
        $tables = preg_match_all('/^\|(?:\s*:?-{3,}:?\s*\|)+\s*$/m', $body);
    }
    $meta['headings'] = $headings;
    $meta['tables'] = $tables;
    $lang = doc2md_detect_language($body);
    $words = preg_match_all('/[\p{L}\p{N}]+/u', $body);
    $mdFile = doc2md_markdown_filename($cleanName);
    if ($includeFrontmatter) {
        $full = (in_array($ext, ['md', 'markdown'], true) && str_starts_with($body, "---\n"))
            ? $body
            : doc2md_build_frontmatter($title, $cleanName, $ext, $engine, $lang, $words, $meta) . "\n\n" . $body;
    } else {
        $full = $body;
    }
    return [
        'title' => $title,
        'filename' => $cleanName,
        'markdown_filename' => $mdFile,
        'source_format' => $ext,
        'engine' => $engine,
        'language' => $lang,
        'word_count' => $words,
        'char_count' => mb_strlen($full),
        'markdown' => $full,
        'body_markdown' => $body,
        'warnings' => $warnings,
        'meta' => $meta,
    ];
}

/**
 * Converts ANY supported uploaded file into clean, structured Markdown (.md).
 * Calls the dedicated `doc2md` FastAPI service first, falling back cleanly to the
 * pure-PHP converter when `doc2md` is unreachable (never silently swallows 4xx errors).
 */
function doc2md_convert(string $filename, string $bytes, bool $includeFrontmatter = true, ?string $titleOverride = null): array
{
    $cleanName = basename(str_replace('\\', '/', $filename));
    $ext = doc2md_extension_of($cleanName);
    if (!in_array($ext, DOC2MD_EXT, true)) {
        api_fail(422, 'This file type is not supported. Supported: PDF, Word (.docx/.doc), PowerPoint (.pptx/.ppt), Excel (.xlsx/.xls), OpenDocument (.odt/.odp/.ods), HTML, RTF, CSV/TSV, JSON/JSONL, XML/SVG, YAML/TOML/INI, EPUB, EML/MBOX, IPYNB, SRT/VTT, images (OCR), ZIP, Markdown, text, and code files.');
    }
    if ($bytes === '') {
        api_fail(422, 'This file is empty.');
    }

    $payload = [
        'filename' => $cleanName,
        'data_base64' => base64_encode($bytes),
        'include_frontmatter' => $includeFrontmatter,
    ];
    if ($titleOverride !== null && trim($titleOverride) !== '') {
        $payload['title'] = mb_substr(trim($titleOverride), 0, 120);
    }

    $custom = doc2md_handler();
    $envUrl = trim((string)(getenv('DOC2MD_URL') ?: ''));
    if ($custom !== null) {
        [$status, $data] = $custom($payload);
    } elseif ($envUrl !== '') {
        $url = rtrim($envUrl, '/') . '/convert';
        [$status, $data] = doc2md_http_post_json($url, $payload, 90);
    } else {
        $status = 0;
        $data = null;
    }

    if ($status >= 200 && $status < 300 && is_array($data) && is_string($data['markdown'] ?? null) && trim($data['markdown']) !== '') {
        return [
            'title' => (string)($data['title'] ?? knowledge_title_from($cleanName)),
            'filename' => (string)($data['filename'] ?? $cleanName),
            'markdown_filename' => (string)($data['markdown_filename'] ?? doc2md_markdown_filename($cleanName)),
            'source_format' => (string)($data['source_format'] ?? $ext),
            'engine' => (string)($data['engine'] ?? 'doc2md'),
            'language' => (string)($data['language'] ?? doc2md_detect_language((string)$data['markdown'])),
            'word_count' => (int)($data['word_count'] ?? 0),
            'char_count' => (int)($data['char_count'] ?? mb_strlen((string)$data['markdown'])),
            'markdown' => (string)$data['markdown'],
            'body_markdown' => (string)($data['body_markdown'] ?? $data['markdown']),
            'warnings' => is_array($data['warnings'] ?? null) ? array_values(array_map('strval', $data['warnings'])) : [],
            'meta' => is_array($data['meta'] ?? null) ? $data['meta'] : [],
        ];
    }

    // Surface clear user-facing 4xx validation errors returned by doc2md (e.g., encrypted PDF, corrupted zip).
    if ($status >= 400 && $status < 500 && is_array($data) && is_string($data['detail'] ?? null)) {
        api_fail($status === 413 ? 413 : 422, $data['detail']);
    }

    return doc2md_php_convert($cleanName, $bytes, $includeFrontmatter, $titleOverride);
}

/**
 * Optional AI-assisted Markdown polishing via the broker (using Agent Father's configured LLM key).
 * Preserves all facts, numbers, prices, and tables verbatim; never leaks credentials.
 */
function doc2md_polish_with_ai(string $markdown, string $title, string $scope = ''): array
{
    $parsed = doc2md_parse_frontmatter($markdown);
    $body = trim($parsed['body']);
    if ($body === '') {
        api_fail(422, 'Document has no content to polish.');
    }
    // Cap input for safety & cost control; preserve frontmatter cleanly.
    $slice = mb_substr($body, 0, 28000);
    $truncated = mb_strlen($body) > mb_strlen($slice);
    $res = broker('POST', '/agentfather/markdown-polish', [
        'title' => $title,
        'markdown' => $slice,
    ], $scope !== '' ? ['scope' => $scope] : [], 90);
    $polished = trim((string)($res['markdown'] ?? ''));
    if ($polished === '' || mb_strlen($polished) < 20) {
        api_fail(502, 'AI polish returned empty Markdown.');
    }
    $meta = $parsed['meta'];
    $meta['converted_by'] = ((string)($meta['converted_by'] ?? 'doc2md')) . '+ai-polish';
    $meta['ai_polished'] = true;
    $lang = doc2md_detect_language($polished);
    $words = preg_match_all('/[\p{L}\p{N}]+/u', $polished);
    $full = doc2md_build_frontmatter(
        (string)($meta['title'] ?? $title),
        (string)($meta['source_file'] ?? $title),
        (string)($meta['source_format'] ?? 'md'),
        (string)$meta['converted_by'],
        $lang,
        $words,
        $meta
    ) . "\n\n" . doc2md_polish($polished);
    return [
        'markdown' => $full,
        'body_markdown' => doc2md_polish($polished),
        'truncated' => $truncated,
        'engine' => (string)$meta['converted_by'],
        'meta' => $meta,
        'chars' => mb_strlen($full),
    ];
}
