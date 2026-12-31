<?php
declare(strict_types=1);
/*
 * Hermes-backed Agent Father orchestrator + Streamable HTTP MCP server.
 *
 * Agent Father runs in its own isolated Hermes container (unmodified nousresearch/hermes-agent image)
 * and communicates with this API strictly over POST /internal/mcp using a session-derived token.
 * Every mutating request stages a validated proposal for explicit owner confirmation.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/agent_ops.php';
require_once __DIR__ . '/connectors.php';

/** Advisory lock class for Agent Father turns (the second key is the account). */
const AF_TURN_LOCK_CLASS = 74_062_211;
const AF_HERMES_LEGACY_GREETING = "Hi, I'm Agent Father. Tell me what kind of agent you'd like to build or update, and I'll walk through the options with you.";

/** @internal Allows unit/contract tests to mock the isolated Hermes HTTP API server. */
function set_hermes_handler(?callable $handler): void
{
    hermes_handler($handler, true);
}

function hermes_handler(?callable $override = null, bool $replace = false): ?callable
{
    static $handler = null;
    if ($replace) {
        $handler = $override;
    }
    return $handler;
}

/** @internal Allows unit/contract tests to mock the Hermes SSE streaming endpoint. */
function set_hermes_stream_handler(?callable $handler): void
{
    hermes_stream_handler($handler, true);
}

function hermes_stream_handler(?callable $override = null, bool $replace = false): ?callable
{
    static $handler = null;
    if ($replace) {
        $handler = $override;
    }
    return $handler;
}

/**
 * Each account's Agent Father gets its own MCP token, naming the account: "<tenant id>.<hmac>".
 * Its tool calls can then only read or change that account's agents.
 */
function af_mcp_token(string $tenantId): string
{
    $secret = (string)getenv('SESSION_SECRET');
    return $tenantId . '.' . hash_hmac('sha256', "agentfather-mcp-v2:$tenantId", $secret);
}

/** The account a valid MCP token belongs to, or null. */
function af_mcp_authorize(?string $provided): ?string
{
    $tenant = explode('.', (string)$provided, 2)[0];
    if (!is_uuid($tenant)) {
        return null;
    }
    return verify_csrf_token(af_mcp_token($tenant), $provided) ? $tenant : null;
}

function hermes_api_call(array $runtime, string $method, string $path, ?array $json = null, int $timeout = 150): array
{
    $custom = hermes_handler();
    if ($custom !== null) {
        return $custom($runtime, $method, $path, $json, $timeout);
    }

    $url = rtrim((string)$runtime['url'], '/') . $path;
    $ch = curl_init($url);
    $headers = ['Authorization: Bearer ' . (string)$runtime['api_key']];
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
    ];
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($body === false || $code === 0) {
        throw new StepError('Agent Father runtime is unreachable', 502);
    }
    $data = json_decode($body, true);
    return [$code, is_array($data) ? $data : ['raw' => $body]];
}

function ensure_hermes_session(array $runtime, string $hermesSessionId): void
{
    [$code] = hermes_api_call($runtime, 'GET', '/api/sessions/' . rawurlencode($hermesSessionId), null, 15);
    if ($code === 200) {
        return;
    }
    $title = 'Agent Father · ' . $hermesSessionId;
    [$createCode, $createBody] = hermes_api_call($runtime, 'POST', '/api/sessions', [
        'id' => $hermesSessionId,
        'title' => $title,
        'source' => 'api_server',
    ], 15);
    if ($createCode === 400 && (($createBody['error']['code'] ?? '') === 'invalid_title')) {
        $title .= '-' . bin2hex(random_bytes(3));
        [$createCode, $createBody] = hermes_api_call($runtime, 'POST', '/api/sessions', [
            'id' => $hermesSessionId,
            'title' => $title,
            'source' => 'api_server',
        ], 15);
    }
    if ($createCode >= 400 && $createCode !== 409) {
        $msg = $createBody['error']['message'] ?? $createBody['detail'] ?? "HTTP $createCode";
        throw new StepError("Could not start Agent Father session: $msg", 502);
    }
}

/** Validates optional pasted/attached images sent with an Agent Father chat turn. */
function af_sanitize_chat_images(array $raw): array
{
    if ($raw === []) {
        return [];
    }
    $allowed = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];
    $out = [];
    foreach (array_slice($raw, 0, 4) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $mime = strtolower(trim((string)($item['mime_type'] ?? '')));
        if (!in_array($mime, $allowed, true)) {
            api_fail(422, 'Unsupported image type. Use PNG, JPEG, WebP, or GIF.');
        }
        $b64 = trim((string)($item['data_base64'] ?? ''));
        if ($b64 === '') {
            continue;
        }
        // Strip optional data URI prefix if passed.
        if (str_contains($b64, ',')) {
            $b64 = substr($b64, strpos($b64, ',') + 1);
        }
        $decoded = base64_decode($b64, true);
        if ($decoded === false || $decoded === '') {
            api_fail(422, 'One of the attached images could not be read.');
        }
        if (strlen($decoded) > 4 * 1024 * 1024) {
            api_fail(413, 'Each attached image must be under 4 MB.');
        }
        $name = trim(basename(str_replace('\\', '/', (string)($item['name'] ?? 'image.png'))));
        $name = mb_substr($name !== '' ? $name : 'image.png', 0, 120);
        $out[] = [
            'name' => $name,
            'mime_type' => $mime,
            'data_base64' => base64_encode($decoded),
            'bytes' => strlen($decoded),
        ];
    }
    return $out;
}

/** Builds a Hermes v1.1.2-compatible session chat payload (OpenAI multimodal content parts for images). */
function af_hermes_message_payload(string $message, array $images = []): array
{
    if ($images === []) {
        return ['message' => $message];
    }
    $parts = [['type' => 'text', 'text' => $message]];
    foreach ($images as $img) {
        $mime = (string)($img['mime_type'] ?? 'image/png');
        $b64 = (string)($img['data_base64'] ?? '');
        if ($b64 === '') {
            continue;
        }
        $parts[] = [
            'type' => 'image_url',
            'image_url' => ['url' => 'data:' . $mime . ';base64,' . $b64],
        ];
    }
    return ['message' => count($parts) > 1 ? $parts : $message];
}

function send_hermes_chat_turn(array $runtime, string $hermesSessionId, string $message, array $images = [], bool $assumeSessionExists = false): string
{
    if (!$assumeSessionExists) {
        ensure_hermes_session($runtime, $hermesSessionId);
    }
    $payload = af_hermes_message_payload($message, $images);
    [$code, $resp] = hermes_api_call(
        $runtime,
        'POST',
        '/api/sessions/' . rawurlencode($hermesSessionId) . '/chat',
        $payload,
        150
    );
    // Fallback cleanly if an older Hermes API server rejects the optional images field.
    if ($images !== [] && in_array($code, [400, 422], true)) {
        $note = implode(', ', array_map(fn(array $img): string => $img['name'], $images));
        [$code, $resp] = hermes_api_call(
            $runtime,
            'POST',
            '/api/sessions/' . rawurlencode($hermesSessionId) . '/chat',
            ['message' => $message . "\n\n[User attached image(s): {$note}]"],
            150
        );
    }
    if ($code === 404) {
        ensure_hermes_session($runtime, $hermesSessionId);
        [$code, $resp] = hermes_api_call(
            $runtime,
            'POST',
            '/api/sessions/' . rawurlencode($hermesSessionId) . '/chat',
            $payload,
            150
        );
    }
    if ($code >= 400) {
        $msg = $resp['error']['message'] ?? $resp['detail'] ?? "Hermes returned HTTP $code";
        throw new StepError("Agent Father failed: $msg", 502);
    }
    $status = (string)($resp['status'] ?? 'completed');
    $content = trim((string)($resp['message']['content'] ?? ''));
    if ($status === 'failed' && $content === '') {
        $errDetail = $resp['error']['message'] ?? $resp['error'] ?? '';
        $suffix = is_string($errDetail) && $errDetail !== '' ? " ($errDetail)" : ' (check your provider API key or model).';
        throw new StepError('Agent Father could not complete this turn' . $suffix, 502);
    }
    return $content !== '' ? $content : 'Done.';
}

function af_tool_status_label(string $toolName): string
{
    $clean = strtolower(trim($toolName));
    $clean = (string)preg_replace('/^mcp__.+?__/', '', $clean);
    return match ($clean) {
        '_thinking', 'thinking', 'reasoning' => 'Thinking',
        'list_agents' => 'Checking your agents',
        'get_agent' => 'Reading agent details',
        'get_agent_logs' => 'Reading agent logs',
        'list_team' => 'Checking team members',
        'list_providers', 'list_connected_providers' => 'Checking providers',
        'list_skills', 'get_skills_catalog', 'list_skill_catalog' => 'Checking skills',
        'get_company_profile' => 'Reading company profile',
        'list_connected_apps' => 'Checking connected apps',
        'get_rag_status' => 'Checking RAG status',
        'search_agent_rag' => 'Searching RAG knowledge',
        'github_list_repos' => 'Listing GitHub repos',
        'github_list_issues' => 'Checking GitHub issues',
        'github_create_issue' => 'Creating GitHub issue',
        'github_read_file' => 'Reading GitHub file',
        'email_list_recent' => 'Checking recent emails',
        'propose_create_agent' => 'Drafting new agent',
        'propose_edit_agent' => 'Drafting agent updates',
        'propose_update_skills', 'propose_manage_skills' => 'Preparing skills update',
        'propose_update_features', 'propose_manage_features' => 'Preparing feature changes',
        'propose_switch_agent' => 'Preparing status change',
        'propose_redeploy_agent' => 'Preparing redeploy',
        'propose_delete_agent' => 'Preparing removal',
        'propose_send_email' => 'Drafting email',
        'ask_user_question' => 'Preparing questions',
        'set_chat_title' => 'Naming conversation',
        default => 'Working',
    };
}

/**
 * Feeds one decoded Hermes SSE event into the streaming turn accumulator and forwards
 * live deltas / human tool statuses to $onEvent.
 */
function af_handle_hermes_sse_event(string $event, array $data, array &$state, callable $onEvent): void
{
    if ($event === 'assistant.delta') {
        $delta = is_string($data['delta'] ?? null) ? $data['delta'] : '';
        if ($delta !== '') {
            $state['streamed'] .= $delta;
            $onEvent(['event' => 'delta', 'delta' => $delta]);
        }
        return;
    }
    if ($event === 'tool.started' || $event === 'tool.progress') {
        $tool = is_string($data['tool_name'] ?? null) ? $data['tool_name'] : '';
        if ($tool !== '') {
            $onEvent(['event' => 'status', 'label' => af_tool_status_label($tool)]);
        }
        return;
    }
    if ($event === 'tool.completed' || $event === 'tool.failed') {
        $onEvent(['event' => 'status', 'label' => 'Thinking']);
        return;
    }
    if ($event === 'assistant.completed') {
        $content = is_string($data['content'] ?? null) ? trim($data['content']) : '';
        if ($content !== '') {
            $state['final'] = $content;
        }
        return;
    }
    if ($event === 'run.cancelled') {
        $state['cancelled'] = true;
        return;
    }
    if ($event === 'run.failed' || $event === 'error') {
        $msg = $data['message'] ?? $data['error']['message'] ?? $data['error'] ?? '';
        if (is_string($msg) && trim($msg) !== '') {
            $state['error'] = trim($msg);
        }
    }
}

/**
 * Parses complete SSE blocks (separated by blank lines) out of $buffer and calls $onFrame($event, $data).
 * Keeps any incomplete trailing block in $buffer so multi-byte UTF-8 characters split across TCP packets stay intact.
 */
function af_consume_sse_buffer(string &$buffer, callable $onFrame): void
{
    $buffer = str_replace("\r\n", "\n", $buffer);
    while (($sep = strpos($buffer, "\n\n")) !== false) {
        $block = substr($buffer, 0, $sep);
        $buffer = substr($buffer, $sep + 2);
        $event = 'message';
        $dataLines = [];
        foreach (explode("\n", $block) as $line) {
            if ($line === '' || str_starts_with($line, ':')) {
                continue;
            }
            if (str_starts_with($line, 'event:')) {
                $event = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $dataLines[] = ltrim(substr($line, 5), ' ');
            }
        }
        if ($dataLines === []) {
            continue;
        }
        $raw = implode("\n", $dataLines);
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $onFrame($event, $decoded);
        }
    }
}

/**
 * Streams one Agent Father turn via Hermes's native POST /api/sessions/{id}/chat/stream SSE endpoint.
 * Returning non-zero from $shouldAbort immediately closes the upstream socket so Hermes interrupts the LLM run.
 *
 * @return array{content: string, cancelled: bool}
 */
function send_hermes_chat_stream(
    array $runtime,
    string $hermesSessionId,
    string $message,
    array $images,
    bool $assumeSessionExists,
    callable $onEvent,
    ?callable $shouldAbort = null
): array {
    if (!$assumeSessionExists) {
        ensure_hermes_session($runtime, $hermesSessionId);
    }
    $payload = af_hermes_message_payload($message, $images);

    $custom = hermes_stream_handler();
    $attempt = function (array $reqPayload) use ($runtime, $hermesSessionId, $onEvent, $shouldAbort, $custom): array {
        $state = ['streamed' => '', 'final' => '', 'error' => '', 'cancelled' => false];
        if ($custom !== null) {
            [$code, $errBody] = $custom(
                $runtime,
                '/api/sessions/' . rawurlencode($hermesSessionId) . '/chat/stream',
                $reqPayload,
                function (string $event, array $data) use (&$state, $onEvent): void {
                    af_handle_hermes_sse_event($event, $data, $state, $onEvent);
                },
                $shouldAbort
            );
            return [$code, is_string($errBody) ? $errBody : '', $state, false];
        }

        $url = rtrim((string)$runtime['url'], '/') . '/api/sessions/' . rawurlencode($hermesSessionId) . '/chat/stream';
        $ch = curl_init($url);
        $statusCode = 0;
        $sseBuffer = '';
        $errBody = '';
        $aborted = false;

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_TIMEOUT => 200,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . (string)$runtime['api_key'],
                'Content-Type: application/json',
                'Accept: text/event-stream',
            ],
            CURLOPT_POSTFIELDS => json_encode($reqPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => function () use ($shouldAbort, &$aborted): int {
                if ($shouldAbort !== null && $shouldAbort()) {
                    $aborted = true;
                    return 1;
                }
                return 0;
            },
            CURLOPT_HEADERFUNCTION => function ($curl, string $header) use (&$statusCode): int {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $hm)) {
                    $statusCode = (int)$hm[1];
                }
                return strlen($header);
            },
            CURLOPT_WRITEFUNCTION => function ($curl, string $chunk) use (&$statusCode, &$sseBuffer, &$errBody, &$state, $onEvent, $shouldAbort, &$aborted): int {
                if ($shouldAbort !== null && $shouldAbort()) {
                    $aborted = true;
                    return 0;
                }
                if ($statusCode >= 400) {
                    if (strlen($errBody) < 16384) {
                        $errBody .= $chunk;
                    }
                    return strlen($chunk);
                }
                $sseBuffer .= $chunk;
                af_consume_sse_buffer($sseBuffer, function (string $event, array $data) use (&$state, $onEvent): void {
                    af_handle_hermes_sse_event($event, $data, $state, $onEvent);
                });
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($httpCode > 0) {
            $statusCode = $httpCode;
        }
        if ($sseBuffer !== '' && $statusCode < 400) {
            $sseBuffer .= "\n\n";
            af_consume_sse_buffer($sseBuffer, function (string $event, array $data) use (&$state, $onEvent): void {
                af_handle_hermes_sse_event($event, $data, $state, $onEvent);
            });
        }
        if ($aborted || $errno === 42) { // CURLE_ABORTED_BY_CALLBACK
            return [0, '', $state, true];
        }
        if ($ok === false && $statusCode === 0) {
            throw new StepError('Agent Father runtime is unreachable', 502);
        }
        return [$statusCode, $errBody, $state, false];
    };

    [$code, $errBody, $state, $aborted] = $attempt($payload);
    if ($aborted || $state['cancelled']) {
        return ['content' => '', 'cancelled' => true];
    }

    if ($images !== [] && in_array($code, [400, 422], true)) {
        $note = implode(', ', array_map(fn(array $img): string => $img['name'], $images));
        $payload = ['message' => $message . "\n\n[User attached image(s): {$note}]"];
        [$code, $errBody, $state, $aborted] = $attempt($payload);
        if ($aborted || $state['cancelled']) {
            return ['content' => '', 'cancelled' => true];
        }
    }

    if ($code === 404) {
        ensure_hermes_session($runtime, $hermesSessionId);
        [$code, $errBody, $state, $aborted] = $attempt($payload);
        if ($aborted || $state['cancelled']) {
            return ['content' => '', 'cancelled' => true];
        }
    }

    // Older Hermes images without /chat/stream fall back cleanly to the synchronous endpoint.
    if (in_array($code, [404, 405, 501], true)) {
        $fallback = send_hermes_chat_turn($runtime, $hermesSessionId, $message, $images, true);
        if ($fallback !== '') {
            $onEvent(['event' => 'delta', 'delta' => $fallback]);
        }
        return ['content' => $fallback, 'cancelled' => false];
    }

    if ($code >= 400) {
        $decoded = json_decode($errBody, true);
        $msg = is_array($decoded) ? ($decoded['error']['message'] ?? $decoded['detail'] ?? "Hermes returned HTTP $code") : "Hermes returned HTTP $code";
        throw new StepError("Agent Father failed: $msg", 502);
    }

    $content = $state['final'] !== '' ? $state['final'] : trim($state['streamed']);
    if ($content === '' && $state['error'] !== '') {
        throw new StepError('Agent Father could not complete this turn (' . $state['error'] . ')', 502);
    }
    return ['content' => $content !== '' ? $content : 'Done.', 'cancelled' => false];
}

// ---------------------------------------------------------------- Chat + Proposal Persistence

function af_chat_list(array $u): array
{
    // Count messages directly in Postgres so opening/updating chat never loads 50 full JSONB transcripts.
    $rows = q(
        "SELECT id, title, channel, jsonb_array_length(COALESCE(messages, '[]'::jsonb)) AS message_count, created_at, updated_at
         FROM agentfather_chats
         WHERE tenant_id=? AND user_id=? AND COALESCE(channel, 'web') <> 'whatsapp'
         ORDER BY updated_at DESC LIMIT 50",
        $u['tenant_id'],
        $u['id']
    );
    return array_map(function (array $r): array {
        if (array_key_exists('message_count', $r)) {
            $count = (int)$r['message_count'];
        } else {
            $msgs = is_string($r['messages'] ?? null) ? json_decode($r['messages'], true) : ($r['messages'] ?? null);
            $count = is_array($msgs) ? count($msgs) : 0;
        }
        return [
            'id' => $r['id'],
            'title' => $r['title'],
            'channel' => $r['channel'] ?? 'web',
            'message_count' => $count,
            'created_at' => (new DateTimeImmutable($r['created_at']))->format(DATE_ATOM),
            'updated_at' => (new DateTimeImmutable($r['updated_at']))->format(DATE_ATOM),
        ];
    }, $rows);
}

function af_chat_delete(string $chatId, array $u): array
{
    $chat = af_chat_row($chatId, $u);
    $pdo = pdo();
    $pdo->beginTransaction();
    try {
        q('DELETE FROM agentfather_proposals WHERE chat_id=? AND tenant_id=? AND user_id=?', $chat['id'], $u['tenant_id'], $u['id']);
        q('DELETE FROM agentfather_chats WHERE id=? AND tenant_id=? AND user_id=?', $chat['id'], $u['tenant_id'], $u['id']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['deleted' => true];
}

/** Cleans an AI-generated or heuristic chat title (single line, no quotes/markdown, max 60 chars). */
function af_sanitize_chat_title(string $raw): string
{
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $raw = mb_convert_encoding($raw, 'UTF-8', 'UTF-8');
    }
    $t = trim(str_replace(["\r", "\n", "\t"], ' ', $raw));
    $t = preg_replace('/^[#*_`"\'«»]+|[#*_`"\'«»]+$/u', '', $t) ?? $t;
    $t = preg_replace('/\s+/u', ' ', trim($t)) ?? trim($t);
    $t = preg_replace('/[.،,;؛:!؟?…]+$/u', '', $t) ?? $t;
    $t = trim($t);
    if ($t === '') {
        return '';
    }
    if (mb_strlen($t, 'UTF-8') > 60) {
        $slice = mb_substr($t, 0, 58, 'UTF-8');
        $sp = mb_strrpos($slice, ' ', 0, 'UTF-8');
        $t = trim($sp !== false && $sp >= 12 ? mb_substr($slice, 0, $sp, 'UTF-8') : $slice);
    }
    return $t;
}

/** True when a chat title is still default or just a greeting and should be replaced with a real topic title. */
function af_is_placeholder_chat_title(string $title): bool
{
    $norm = mb_strtolower(trim($title), 'UTF-8');
    if ($norm === '' || $norm === 'agent father' || $norm === 'new chat' || $norm === 'untitled') {
        return true;
    }
    return (bool)preg_match(
        '/^(hi|hello|hey|yo|sup|good morning|good afternoon|good evening|hola|buenas|buenos d[ií]as|buenas tardes|buenas noches|salut|bonjour|bonsoir|coucou|hallo|guten tag|guten morgen|guten abend|ciao|buongiorno|buonasera|ol[aá]|oi|merhaba|selam|привет|مرحبا|مرحباً|اهلا|أهلا|أهلاً|هلا|يا هلا|هلو|سلام|السلام عليكم|ازيك|إزيك|عامل ايه|عامل إيه|اخبارك|أخبارك|صباح الخير|مساء الخير|شلونك|كيفك|كيف حالك)[!.؟?,\s]*$/u',
        $norm
    );
}

/** Builds a clean, ChatGPT/Claude-style concise fallback title (100% UTF-8-safe for Arabic & multilingual text). */
function af_chat_title_from_text(string $text): string
{
    if (!mb_check_encoding($text, 'UTF-8')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
    $line = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    if ($line === '' || af_is_placeholder_chat_title($line)) {
        return 'New chat';
    }
    // Strip attachment markers and verbose polite openers while keeping the user's own language and dialect intact.
    $clean = preg_replace('/\[(?:Attached file|Pasted text|Attached image)s?:[^\]]*\]/iu', '', $line) ?? $line;
    $clean = preg_replace(
        "/^(?:please\\s+|can you\\s+|could you\\s+|i want you to\\s+|help me\\s+|s['’]il vous pla[iî]t\\s*,?\\s*|s['’]il te pla[iî]t\\s*,?\\s*|peux[- ]tu\\s+|pouvez[- ]vous\\s+|j['’]aimerais\\s+|je veux\\s+|aide[- ]moi [àa]\\s+|por favor\\s*,?\\s*|puedes\\s+|podr[ií]as\\s+|quiero\\s+|bitte\\s*,?\\s*|kannst du\\s+|k[öo]nnten sie\\s+|من فضلك\\s+|لو سمحت\\s+|ممكن\\s+|عاوزك\\s+|عايزك\\s+|أريد\\s+|اريد\\s+)/iu",
        '',
        trim($clean)
    ) ?? $clean;
    $withoutBoilerplate = preg_replace('/^(design a new ai agent( for our company)?|create a new ai agent( for)?|show all my current agents[^.]*|in \d+ (short |brief )?paragraphs?)/iu', '', trim($clean)) ?? $clean;
    // Use Unicode regex instead of byte-based ltrim() — non-ASCII chars like '،' share lead byte 0xD8 with 25 Arabic letters.
    $withoutBoilerplate = trim(preg_replace('/^[\s:\-—·,،.]+|[\s.،,;؛:!؟?…]+$/u', '', $withoutBoilerplate) ?? $withoutBoilerplate);
    if ($withoutBoilerplate !== '') {
        $clean = $withoutBoilerplate;
    } elseif (preg_match('/^(design|create) a new ai agent/iu', $line)) {
        return 'New agent design';
    } elseif (preg_match('/^show all my current agents/iu', $line)) {
        return 'Agents & channels overview';
    } else {
        $clean = $line;
    }
    $words = preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (count($words) > 6) {
        $clean = implode(' ', array_slice($words, 0, 6));
    }
    $title = af_sanitize_chat_title($clean);
    return $title !== '' ? $title : 'New chat';
}

function af_chat_get_or_create(array $u): array
{
    $row = q1(
        "SELECT * FROM agentfather_chats
         WHERE tenant_id=? AND user_id=? AND COALESCE(channel, 'web') <> 'whatsapp'
         ORDER BY updated_at DESC LIMIT 1",
        $u['tenant_id'],
        $u['id']
    );
    if ($row) {
        return $row;
    }
    return af_chat_create($u);
}

function af_chat_create(array $u, string $channel = 'web', ?string $externalChatId = null, string $title = 'Agent Father'): array
{
    $id = uuid4();
    $hermesSid = 'af_' . str_replace('-', '', $id);
    $msgs = [];
    q(
        'INSERT INTO agentfather_chats(id, tenant_id, user_id, title, channel, external_chat_id, hermes_session_id, messages) VALUES (?,?,?,?,?,?,?,?::jsonb)',
        $id,
        $u['tenant_id'],
        $u['id'],
        $title,
        $channel,
        $externalChatId,
        $hermesSid,
        json_encode($msgs, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
    );
    return q1('SELECT * FROM agentfather_chats WHERE id=? AND tenant_id=? AND user_id=?', $id, $u['tenant_id'], $u['id']);
}

/**
 * Images Agent Father generated: Hermes's API inlines them in the reply as data URLs. Each one is stored
 * apart and replaced by a short link, so the chat history stays small and redact() never touches image bytes.
 */
function af_keep_reply_images(string $reply, array $chat): string
{
    if (!str_contains($reply, '](data:image/')) {
        return $reply;
    }
    $magic = ['image/png' => "\x89PNG", 'image/jpeg' => "\xFF\xD8\xFF", 'image/webp' => 'RIFF', 'image/gif' => 'GIF8'];
    $kept = 0;
    $out = preg_replace_callback(
        '/!\[([^\]\n]{0,200})\]\(data:(image\/(?:png|jpeg|webp|gif));base64,([A-Za-z0-9+\/=]++)\)/',
        function (array $m) use ($chat, $magic, &$kept): string {
            $bytes = base64_decode($m[3], true);
            if ($kept >= 4 || $bytes === false || strlen($bytes) > 6 * 1024 * 1024 || !str_starts_with($bytes, $magic[$m[2]])) {
                return '';
            }
            $id = uuid4();
            q('INSERT INTO agentfather_images(id, tenant_id, chat_id, mime, data_b64) VALUES (?,?,?,?,?)',
                $id, $chat['tenant_id'], $chat['id'], $m[2], base64_encode($bytes));
            $kept++;
            return "![image](/api/agent-father/images/$id)";
        },
        $reply
    );
    return $out ?? $reply;
}

/** One generated image, for its owner only. */
function af_image_get(string $id, array $u): array
{
    $img = is_uuid($id) ? q1(
        'SELECT i.mime, i.data_b64 FROM agentfather_images i JOIN agentfather_chats c ON c.id = i.chat_id
         WHERE i.id=? AND i.tenant_id=? AND c.user_id=?',
        $id, $u['tenant_id'], $u['id']
    ) : null;
    return $img ?? api_fail(404, 'Image not found');
}

function af_chat_row(string $chatId, array $u): array
{
    if (!is_uuid($chatId)) {
        api_fail(404, 'Chat not found');
    }
    return q1('SELECT * FROM agentfather_chats WHERE id=? AND tenant_id=? AND user_id=?', $chatId, $u['tenant_id'], $u['id'])
        ?? api_fail(404, 'Chat not found');
}

function af_proposal_out(array $p): array
{
    return [
        'id' => $p['id'],
        'chat_id' => $p['chat_id'],
        'agent_id' => $p['agent_id'],
        'action_type' => $p['action_type'],
        'title' => $p['title'],
        'summary' => $p['summary'],
        'payload' => is_string($p['payload']) ? json_decode($p['payload'], true) : $p['payload'],
        'status' => $p['status'],
        'result_note' => $p['result_note'],
        'created_at' => (new DateTimeImmutable($p['created_at']))->format(DATE_ATOM),
        'applied_at' => $p['applied_at'] ? (new DateTimeImmutable($p['applied_at']))->format(DATE_ATOM) : null,
    ];
}

function af_chat_out(array $chat): array
{
    $proposals = q(
        'SELECT * FROM agentfather_proposals WHERE chat_id=? AND tenant_id=? AND user_id=? ORDER BY created_at ASC',
        $chat['id'],
        $chat['tenant_id'],
        $chat['user_id']
    );
    $pendingQ = isset($chat['pending_question']) && $chat['pending_question'] !== null
        ? (is_string($chat['pending_question']) ? json_decode($chat['pending_question'], true) : $chat['pending_question'])
        : null;
    $sessions = af_chat_list(['id' => $chat['user_id'], 'tenant_id' => $chat['tenant_id']]);
    $msgs = is_string($chat['messages']) ? json_decode($chat['messages'], true) : $chat['messages'];
    if (!is_array($msgs)) {
        $msgs = [];
    }
    if (($msgs[0]['role'] ?? '') === 'assistant' && ($msgs[0]['content'] ?? '') === AF_HERMES_LEGACY_GREETING) {
        array_shift($msgs);
    }
    return [
        'id' => $chat['id'],
        'title' => $chat['title'],
        'channel' => $chat['channel'] ?? 'web',
        'messages' => array_values($msgs),
        'pending_question' => is_array($pendingQ) ? $pendingQ : null,
        'proposals' => array_map('af_proposal_out', $proposals),
        'sessions' => $sessions,
        'turn_active' => !empty($chat['active_turn_id']) && (!isset($chat['active_turn_expires_at']) || strtotime((string)$chat['active_turn_expires_at']) > time()),
        'created_at' => (new DateTimeImmutable($chat['created_at']))->format(DATE_ATOM),
        'updated_at' => (new DateTimeImmutable($chat['updated_at']))->format(DATE_ATOM),
    ];
}

/** Marks an active Agent Father turn as stopped without waiting on the advisory lock. */
function af_chat_stop(string $chatId, array $u): array
{
    $chat = af_chat_row($chatId, $u);
    q(
        'UPDATE agentfather_chats SET active_turn_id=NULL, active_turn_expires_at=NULL, updated_at=now() WHERE id=? AND tenant_id=? AND user_id=?',
        $chat['id'],
        $u['tenant_id'],
        $u['id']
    );
    return ['stopped' => true];
}

/** @return array{chat: array, text: string, images: array, msgs: array, title: string, titleBeforeTurn: string, proposalsBefore: int, assumeSessionExists: bool, runtime: array} */
function af_chat_prepare_turn(string $chatId, array $u, string $rawText, array $rawImages = []): array
{
    $images = af_sanitize_chat_images($rawImages);
    $text = trim(redact($rawText));
    if ($text === '' && $images === []) {
        api_fail(422, 'Type a message for Agent Father.');
    }
    if ($text === '' && $images !== []) {
        $text = 'Please review the attached image' . (count($images) === 1 ? '' : 's') . '.';
    }
    if (mb_strlen($text) > 24000) {
        api_fail(422, 'Message (including attached files) must be under 24,000 characters.');
    }
    $chat = af_chat_row($chatId, $u);

    // Persist the user's message & chat title right away so switching views never loses it.
    $msgs = is_string($chat['messages']) ? json_decode($chat['messages'], true) : $chat['messages'];
    if (!is_array($msgs)) {
        $msgs = [];
    }
    $storedText = $text;
    if ($images !== []) {
        $imgList = implode(', ', array_map(fn(array $img): string => $img['name'], $images));
        $storedText .= "\n\n[Attached image" . (count($images) === 1 ? '' : 's') . ": {$imgList}]";
    }
    $msgs[] = ['role' => 'user', 'content' => $storedText];
    $nextTitle = af_is_placeholder_chat_title((string)$chat['title']) ? af_chat_title_from_text($text) : (string)$chat['title'];
    $titleBeforeTurn = $nextTitle;
    $proposalsBefore = (int)(q1('SELECT count(*) AS n FROM agentfather_proposals WHERE chat_id=? AND tenant_id=?', $chat['id'], $u['tenant_id'])['n'] ?? 0);
    // Existing multi-turn sessions skip the extra GET /api/sessions/{id} round-trip (404 still auto-creates & retries).
    $assumeSessionExists = count($msgs) > 1;
    q(
        'UPDATE agentfather_chats SET title=?, messages=?::jsonb, pending_question=NULL, updated_at=now() WHERE id=? AND tenant_id=? AND user_id=?',
        $nextTitle,
        json_encode($msgs, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        $chat['id'],
        $u['tenant_id'],
        $u['id']
    );

    try {
        // This account's own Agent Father (its own container, model key and token).
        $runtime = broker('POST', '/agentfather/runtime/ensure', [
            'mcp_url' => 'http://api:8000/internal/mcp',
            'mcp_token' => af_mcp_token($u['tenant_id']),
        ], ['scope' => key_scope_for($u['tenant_id'])], 90);
    } catch (StepError $e) {
        $code = $e->getCode();
        api_fail($code >= 400 && $code < 500 ? $code : 502, $e->getMessage());
    }

    return [
        'chat' => $chat,
        'text' => $text,
        'images' => $images,
        'msgs' => $msgs,
        'title' => $nextTitle,
        'titleBeforeTurn' => $titleBeforeTurn,
        'proposalsBefore' => $proposalsBefore,
        'assumeSessionExists' => $assumeSessionExists,
        'runtime' => $runtime,
    ];
}

function af_chat_finalize_turn(array $chat, array $u, array $msgs, string $titleBeforeTurn, int $proposalsBefore, string $reply): array
{
    $fresh = af_chat_row($chat['id'], $u);
    $freshMsgs = is_string($fresh['messages']) ? json_decode($fresh['messages'], true) : $fresh['messages'];
    if (!is_array($freshMsgs)) {
        $freshMsgs = $msgs;
    }
    $freshMsgs[] = ['role' => 'assistant', 'content' => $reply];

    // If the AI didn't call set_chat_title during the turn, promote a newly staged proposal title when available.
    $finalTitle = (string)$fresh['title'];
    try {
        if ($finalTitle === $titleBeforeTurn || af_is_placeholder_chat_title($finalTitle)) {
            $newProposals = q(
                'SELECT title FROM agentfather_proposals WHERE chat_id=? AND tenant_id=? ORDER BY created_at DESC LIMIT 1',
                $chat['id'],
                $u['tenant_id']
            );
            if (count($newProposals) > 0 && $proposalsBefore === 0) {
                $cand = af_sanitize_chat_title((string)($newProposals[0]['title'] ?? ''));
                if ($cand !== '') {
                    $finalTitle = $cand;
                }
            }
        }
    } catch (Throwable) {
        // Non-critical title promotion must never break a completed reply.
    }

    q(
        'UPDATE agentfather_chats SET title=?, messages=?::jsonb, updated_at=now() WHERE id=? AND tenant_id=? AND user_id=?',
        $finalTitle,
        json_encode($freshMsgs, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        $chat['id'],
        $u['tenant_id'],
        $u['id']
    );
    return af_chat_out(af_chat_row($chat['id'], $u));
}

function af_chat_send_message(string $chatId, array $u, string $rawText, array $rawImages = []): array
{
    // If the browser connection drops mid-turn, still finish saving Agent Father's reply so the UI recovers it cleanly.
    if (function_exists('ignore_user_abort')) {
        ignore_user_abort(true);
    }
    $prep = af_chat_prepare_turn($chatId, $u, $rawText, $rawImages);
    $chat = $prep['chat'];

    // One turn at a time per account (the tool calls of a turn find it by account), accounts in parallel.
    q('SELECT pg_advisory_lock(' . AF_TURN_LOCK_CLASS . ', hashtext(?))', $u['tenant_id']);
    $turnId = uuid4();
    $turnStopped = false;
    try {
        q(
            "UPDATE agentfather_chats SET active_turn_id=?, active_turn_expires_at = now() + interval '180 seconds', updated_at=now() WHERE id=? AND tenant_id=? AND user_id=?",
            $turnId,
            $chat['id'],
            $u['tenant_id'],
            $u['id']
        );
        $reply = redact(af_keep_reply_images(send_hermes_chat_turn($prep['runtime'], $chat['hermes_session_id'], $prep['text'], $prep['images'], $prep['assumeSessionExists']), $chat));
    } finally {
        // If /stop cleared active_turn_id while this turn was in flight, discard its stale reply cleanly.
        $cleared = q1(
            'UPDATE agentfather_chats SET active_turn_id=NULL, active_turn_expires_at=NULL WHERE id=? AND active_turn_id=? RETURNING id',
            $chat['id'],
            $turnId
        );
        $turnStopped = ($cleared === null);
        q('SELECT pg_advisory_unlock(' . AF_TURN_LOCK_CLASS . ', hashtext(?))', $u['tenant_id']);
    }

    if ($turnStopped) {
        return af_chat_out(af_chat_row($chat['id'], $u));
    }
    return af_chat_finalize_turn($chat, $u, $prep['msgs'], $prep['titleBeforeTurn'], $prep['proposalsBefore'], $reply);
}

/**
 * Streams an Agent Father turn over Server-Sent Events with real token streaming and instant
 * upstream cancellation when the user clicks Stop or disconnects.
 */
function af_chat_stream_message(string $chatId, array $u, string $rawText, array $rawImages = [], ?callable $emitFn = null): void
{
    $prep = af_chat_prepare_turn($chatId, $u, $rawText, $rawImages);
    $chat = $prep['chat'];

    if ($emitFn === null) {
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        @ini_set('output_buffering', 'off');
        @ini_set('zlib.output_compression', '0');
        http_response_code(200);
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('X-Accel-Buffering: no');
        header('Connection: keep-alive');
    }

    $emit = function (string $event, array $data) use ($emitFn): void {
        if ($emitFn !== null) {
            $emitFn($event, $data);
            return;
        }
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        echo "event: {$event}\n";
        echo "data: {$json}\n\n";
        if (function_exists('flush')) {
            @flush();
        }
    };

    $emit('meta', ['chat_id' => $chat['id'], 'title' => $prep['title']]);
    $emit('status', ['label' => 'Working']);

    q('SELECT pg_advisory_lock(' . AF_TURN_LOCK_CLASS . ', hashtext(?))', $u['tenant_id']);
    $turnId = uuid4();
    $turnStopped = false;
    $abortedLocally = false;
    $lastStopCheckAt = 0.0;
    $lastKeepaliveAt = microtime(true);
    $reply = '';
    $streamErr = null;

    $shouldAbort = function () use ($chat, $turnId, &$lastStopCheckAt, &$lastKeepaliveAt, &$abortedLocally, $emitFn): bool {
        if ($abortedLocally) {
            return true;
        }
        if ($emitFn === null && function_exists('connection_aborted') && connection_aborted() === 1) {
            $abortedLocally = true;
            return true;
        }
        $now = microtime(true);
        if ($emitFn === null && ($now - $lastKeepaliveAt) >= 15.0) {
            $lastKeepaliveAt = $now;
            echo ": keepalive\n\n";
            if (function_exists('flush')) {
                @flush();
            }
        }
        if (($now - $lastStopCheckAt) >= 0.35) {
            $lastStopCheckAt = $now;
            $row = q1('SELECT active_turn_id FROM agentfather_chats WHERE id=?', $chat['id']);
            if ($row === null || (string)($row['active_turn_id'] ?? '') !== $turnId) {
                $abortedLocally = true;
                return true;
            }
        }
        return false;
    };

    try {
        q(
            "UPDATE agentfather_chats SET active_turn_id=?, active_turn_expires_at = now() + interval '180 seconds', updated_at=now() WHERE id=? AND tenant_id=? AND user_id=?",
            $turnId,
            $chat['id'],
            $u['tenant_id'],
            $u['id']
        );
        $res = send_hermes_chat_stream(
            $prep['runtime'],
            $chat['hermes_session_id'],
            $prep['text'],
            $prep['images'],
            $prep['assumeSessionExists'],
            function (array $ev) use ($emit, $shouldAbort): void {
                if ($shouldAbort()) {
                    return;
                }
                if (($ev['event'] ?? '') === 'delta') {
                    $delta = is_string($ev['delta'] ?? null) ? redact($ev['delta']) : '';
                    if ($delta !== '') {
                        $emit('delta', ['delta' => $delta]);
                    }
                } elseif (($ev['event'] ?? '') === 'status') {
                    $label = is_string($ev['label'] ?? null) ? $ev['label'] : 'Working';
                    $emit('status', ['label' => $label]);
                }
            },
            $shouldAbort
        );
        if ($res['cancelled'] || $abortedLocally) {
            $turnStopped = true;
        } else {
            $reply = redact(af_keep_reply_images($res['content'], $chat));
        }
    } catch (Throwable $e) {
        $streamErr = $e;
    } finally {
        $cleared = q1(
            'UPDATE agentfather_chats SET active_turn_id=NULL, active_turn_expires_at=NULL WHERE id=? AND active_turn_id=? RETURNING id',
            $chat['id'],
            $turnId
        );
        if ($cleared === null) {
            $turnStopped = true;
        }
        q('SELECT pg_advisory_unlock(' . AF_TURN_LOCK_CLASS . ', hashtext(?))', $u['tenant_id']);
    }

    if ($turnStopped || $abortedLocally) {
        $emit('cancelled', ['chat_id' => $chat['id']]);
        return;
    }
    if ($streamErr !== null) {
        $detail = ($streamErr instanceof HttpError || $streamErr instanceof StepError)
            ? $streamErr->getMessage()
            : 'Internal error';
        $emit('error', ['detail' => $detail]);
        return;
    }

    $out = af_chat_finalize_turn($chat, $u, $prep['msgs'], $prep['titleBeforeTurn'], $prep['proposalsBefore'], $reply);
    $emit('done', ['chat' => $out]);
}

function af_apply_proposal(string $proposalId, array $u, array $body = []): array
{
    if (!is_uuid($proposalId)) {
        api_fail(404, 'Proposal not found');
    }
    $pdo = pdo();
    $pdo->beginTransaction();
    try {
        $p = q1(
            'SELECT * FROM agentfather_proposals WHERE id=? AND tenant_id=? AND user_id=? FOR UPDATE',
            $proposalId,
            $u['tenant_id'],
            $u['id']
        );
        if (!$p) {
            api_fail(404, 'Proposal not found');
        }
        if ($p['status'] !== 'pending') {
            api_fail(409, 'This action has already been ' . $p['status']);
        }
        $payload = is_string($p['payload']) ? json_decode($p['payload'], true) : $p['payload'];
        $agent = null;
        $note = '';
        $targetAgentId = $p['agent_id'];

        switch ($p['action_type']) {
            case 'create':
                $token = trim((string)($body['telegram_token'] ?? ''));
                $cfg = is_array($payload['config'] ?? null) ? $payload['config'] : [];
                if ($token === '') {
                    // WhatsApp-only deploy: no Telegram bot token or QR code required.
                    $cfg['channel_type'] = 'whatsapp';
                }
                $agent = provision_new_agent(
                    $u,
                    $cfg,
                    $token,
                    $payload['skills'] ?? [],
                    $payload['features'] ?? [],
                    null,
                    $payload['member_ids'] ?? (isset($payload['owner_user_id']) ? (string)$payload['owner_user_id'] : null),
                    (string)$p['id']
                );
                $targetAgentId = $agent['id'];
                $note = $token === ''
                    ? "Created agent {$agent['name']} (WhatsApp code #" . substr(strtolower((string)$agent['id']), 0, 8) . "). Deployment started."
                    : "Created agent {$agent['name']} ({$agent['channel_account']}). Deployment started.";
                break;
            case 'edit':
                $agent = edit_agent((string)$p['agent_id'], $u, $payload['patch']);
                $note = "Updated {$agent['name']}.";
                break;
            case 'skills':
                $agent = edit_agent((string)$p['agent_id'], $u, ['skills' => $payload['skills']]);
                $note = "Updated skills for {$agent['name']}.";
                break;
            case 'features':
                $agent = edit_agent((string)$p['agent_id'], $u, ['features' => $payload['features']]);
                $note = "Updated features for {$agent['name']}.";
                break;
            case 'switch':
                $agent = switch_agent((string)$p['agent_id'], $u, (bool)$payload['enabled']);
                $note = ((bool)$payload['enabled'] ? 'Switched On ' : 'Switched Off ') . $agent['name'] . '.';
                break;
            case 'redeploy':
                $agent = redeploy_agent((string)$p['agent_id'], $u);
                $note = "Redeploy queued for {$agent['name']}.";
                break;
            case 'delete':
                $res = delete_agent_now((string)$p['agent_id'], $u);
                $note = "Deletion queued for {$res['name']}.";
                break;
            case 'email_send':
                $sent = connectors_email_send($u, $payload);
                $note = "Email sent to {$sent['to']} from {$sent['from']}.";
                break;
            default:
                api_fail(422, 'Unsupported proposal action');
        }

        $updated = q1(
            "UPDATE agentfather_proposals SET status='applied', agent_id=?, result_note=?, applied_at=now() WHERE id=? AND tenant_id=? AND user_id=? RETURNING *",
            $targetAgentId,
            $note,
            $p['id'],
            $u['tenant_id'],
            $u['id']
        );
        $pdo->commit();
        return ['proposal' => af_proposal_out($updated), 'agent' => $agent];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Allows manually editing a pending create proposal directly from the Action Card. */
function af_update_proposal(string $proposalId, array $u, array $body): array
{
    if (!is_uuid($proposalId)) {
        api_fail(404, 'Proposal not found');
    }
    $p = q1(
        'SELECT * FROM agentfather_proposals WHERE id=? AND tenant_id=? AND user_id=?',
        $proposalId,
        $u['tenant_id'],
        $u['id']
    );
    if (!$p) {
        api_fail(404, 'Proposal not found');
    }
    if ($p['status'] !== 'pending' || $p['action_type'] !== 'create') {
        api_fail(409, 'Only pending create proposals can be edited here.');
    }
    $payload = is_string($p['payload']) ? json_decode($p['payload'], true) : $p['payload'];
    $cfg = is_array($payload['config'] ?? null) ? $payload['config'] : [];
    if (array_key_exists('name', $body)) {
        $name = trim((string)$body['name']);
        if (!preg_match("/^[A-Za-z0-9][A-Za-z0-9 _'\-]{1,39}$/", $name)) {
            api_fail(422, "Name must be 2–40 letters, digits, spaces, - _ '.");
        }
        $cfg['name'] = $name;
    }
    if (array_key_exists('job', $body)) {
        $job = trim((string)$body['job']);
        if (mb_strlen($job) < 3 || mb_strlen($job) > 160) {
            api_fail(422, 'Job description must be 3 to 160 characters.');
        }
        $cfg['job'] = $job;
    }
    if (array_key_exists('instructions', $body)) {
        $inst = trim((string)$body['instructions']);
        if (mb_strlen($inst) < 5 || mb_strlen($inst) > AF_INSTRUCTIONS_MAX) {
            api_fail(422, 'Instructions must be 5 to ' . AF_INSTRUCTIONS_MAX . ' characters.');
        }
        $cfg['instructions'] = $inst;
    }
    if (array_key_exists('prohibited_tasks', $body)) {
        $raw = $body['prohibited_tasks'];
        if (is_string($raw)) {
            $raw = array_values(array_filter(array_map('trim', preg_split('/[\r\n;]+/', $raw) ?: [])));
        }
        if (!is_array($raw)) {
            api_fail(422, 'Red lines must be a list of rules.');
        }
        $tasks = [];
        foreach (array_slice($raw, 0, 20) as $rule) {
            $r = trim((string)$rule);
            if ($r === '') {
                continue;
            }
            if (mb_strlen($r) > 300) {
                api_fail(422, 'Each red line must be under 300 characters.');
            }
            $tasks[] = $r;
        }
        $cfg['prohibited_tasks'] = $tasks;
    }
    $payload['config'] = $cfg;
    $title = 'Create ' . ($cfg['name'] ?? 'agent');
    $updated = q1(
        'UPDATE agentfather_proposals SET title=?, payload=?::jsonb WHERE id=? AND tenant_id=? AND user_id=? RETURNING *',
        $title,
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        $p['id'],
        $u['tenant_id'],
        $u['id']
    );
    return ['proposal' => af_proposal_out($updated)];
}

function af_reject_proposal(string $proposalId, array $u): array
{
    if (!is_uuid($proposalId)) {
        api_fail(404, 'Proposal not found');
    }
    $updated = q1(
        "UPDATE agentfather_proposals SET status='rejected', result_note='Dismissed by owner', applied_at=now()
         WHERE id=? AND tenant_id=? AND user_id=? AND status='pending' RETURNING *",
        $proposalId,
        $u['tenant_id'],
        $u['id']
    );
    if (!$updated) {
        $exists = q1('SELECT status FROM agentfather_proposals WHERE id=? AND tenant_id=? AND user_id=?', $proposalId, $u['tenant_id'], $u['id']);
        if (!$exists) {
            api_fail(404, 'Proposal not found');
        }
        api_fail(409, 'This action has already been ' . $exists['status']);
    }
    return ['proposal' => af_proposal_out($updated)];
}

// ---------------------------------------------------------------- Streamable HTTP MCP Server

function af_mcp_tools(): array
{
    return [
        [
            'name' => 'get_company_profile',
            'description' => "The user's company: name, field of activity and what it does. Read it before designing or editing agents, so they fit this business. Every deployed agent already receives it.",
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        ],
        [
            'name' => 'list_team',
            'description' => "Managers only: the people of the user's company (email, name, role manager/employee, number of agents). Use it to create an agent for an employee (propose_create_agent.for_member).",
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        ],
        [
            'name' => 'list_agents',
            'description' => "List the non-deleted AI agents this user may manage (a manager: every agent of the company, with its owner; an employee: only their own) with state, runtime, model, skills, features, channel, and (for a manager) the people it is assigned to.",
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        ],
        [
            'name' => 'get_agent',
            'description' => 'Get full details of one agent (instructions, prohibited tasks, skills, features, allowed users, recent events) by UUID or name.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['agent' => ['type' => 'string', 'description' => 'Agent UUID or exact name']],
                'required' => ['agent'],
            ],
        ],
        [
            'name' => 'get_agent_logs',
            'description' => 'Read recent platform events/logs for an agent by UUID or name.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'agent' => ['type' => 'string', 'description' => 'Agent UUID or name'],
                    'limit' => ['type' => 'integer', 'description' => 'Max events (1-40, default 20)'],
                ],
                'required' => ['agent'],
            ],
        ],
        [
            'name' => 'list_connected_providers',
            'description' => 'List connected agent model providers, allowed model IDs, and supported runtimes.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        ],
        [
            'name' => 'list_skill_catalog',
            'description' => "List what this account's Skills library offers: the skills turned on (catalog and the user's custom skills: the only ones you may attach, by catalog_id) and the built-in tools turned on (web search, memory: set them with features), with whether each runtime has the key it needs.",
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        ],
        [
            'name' => 'propose_create_agent',
            'description' => 'Stage a validated proposal to create a new Telegram/WhatsApp AI agent. Write job, instructions, and prohibited_tasks in the user\'s exact language and dialect/register unless the user asks for another language. Explicitly authorize sharing uploaded RAG / Fine Tuning / Knowledge files while keeping specific safety/business red lines narrow. Never ask for or pass a Telegram bot token here; the confirmation Action Card asks the owner securely.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => '2-40 characters'],
                    'job' => ['type' => 'string', 'description' => 'Short 3-160 char role summary in the user\'s language/dialect'],
                    'instructions' => ['type' => 'string', 'description' => 'System instructions (5-4000 chars) in the user\'s language/dialect'],
                    'prohibited_tasks' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'runtime' => ['type' => 'string', 'enum' => ['hermes'], 'description' => 'Only hermes is allowed (openclaw is disabled to keep server memory low).'],
                    'model' => ['type' => 'string', 'description' => 'Model ID from list_connected_providers'],
                    'allowed_users' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Optional numeric Telegram user IDs (empty = anyone)'],
                    'skills' => ['type' => 'array', 'items' => ['type' => 'object']],
                    'features' => ['type' => 'object'],
                    'for_members' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Managers only: emails of the team members this agent is for (one or more, from list_team). Omit to create it for the current user.'],
                ],
                'required' => ['name', 'job', 'instructions', 'runtime', 'model'],
            ],
        ],
        [
            'name' => 'propose_edit_agent',
            'description' => 'Stage a proposal to edit an existing agent (name, job, instructions, prohibited_tasks, runtime, model, allowed_users).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'agent' => ['type' => 'string', 'description' => 'Agent UUID or name'],
                    'name' => ['type' => 'string'],
                    'job' => ['type' => 'string'],
                    'instructions' => ['type' => 'string'],
                    'prohibited_tasks' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'runtime' => ['type' => 'string', 'enum' => ['hermes'], 'description' => 'Only hermes is allowed (openclaw is disabled to keep server memory low).'],
                    'model' => ['type' => 'string'],
                    'allowed_users' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => ['agent'],
            ],
        ],
        [
            'name' => 'propose_manage_skills',
            'description' => 'Stage a proposal to add, update, toggle, remove, or replace skills on an agent.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'agent' => ['type' => 'string', 'description' => 'Agent UUID or name'],
                    'operation' => ['type' => 'string', 'enum' => ['add', 'update', 'remove', 'toggle', 'replace']],
                    'catalog_id' => ['type' => 'string', 'description' => 'Optional ID from list_skill_catalog when adding'],
                    'skill_id' => ['type' => 'string', 'description' => 'Skill slug id for remove/toggle'],
                    'enabled' => ['type' => 'boolean'],
                    'skill' => ['type' => 'object', 'description' => 'Custom skill {id, name, description, instructions, enabled}'],
                    'skills' => ['type' => 'array', 'items' => ['type' => 'object']],
                ],
                'required' => ['agent', 'operation'],
            ],
        ],
        [
            'name' => 'propose_manage_features',
            'description' => 'Stage a proposal to toggle or configure platform features (memory, web_search, reasoning, auto_escalate, response_style, welcome_message).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'agent' => ['type' => 'string', 'description' => 'Agent UUID or name'],
                    'features' => ['type' => 'object'],
                ],
                'required' => ['agent', 'features'],
            ],
        ],
        [
            'name' => 'propose_switch_agent',
            'description' => 'Stage a proposal to switch an agent On (enabled=true) or Off (enabled=false).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'agent' => ['type' => 'string', 'description' => 'Agent UUID or name'],
                    'enabled' => ['type' => 'boolean'],
                ],
                'required' => ['agent', 'enabled'],
            ],
        ],
        [
            'name' => 'propose_redeploy_agent',
            'description' => 'Stage a proposal to restart/redeploy an agent container.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['agent' => ['type' => 'string', 'description' => 'Agent UUID or name']],
                'required' => ['agent'],
            ],
        ],
        [
            'name' => 'set_chat_title',
            'description' => 'Set a crisp, ChatGPT/Claude-style title (2-5 words, plain text, no quotes or trailing ellipsis) strictly matching the user\'s exact language, dialect, and phrasing style for the current conversation in History. Call once on the first substantive Agent Factory request (skip greetings or quick general chat).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string', 'description' => 'Short 2-5 word conversation title in the user\'s exact language, dialect, and style'],
                ],
                'required' => ['title'],
            ],
        ],
        [
            'name' => 'ask_user_question',
            'description' => 'Show 1-2 (max 3) crisp, domain-specific clarification questions with short clickable options (best Recommended choice first) in the UI dock above the input. Write question, label, and description strictly in the user\'s exact language, dialect, and register. Keep labels 2-5 words and descriptions a single short line (<= 12 words). Skip questioning and call propose_* directly when the request is already clear.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'questions' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'maxItems' => 3,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'question' => ['type' => 'string', 'description' => 'Clear question in the user\'s exact language, dialect, and register'],
                                'multi_select' => ['type' => 'boolean', 'description' => 'True to allow selecting multiple choices'],
                                'options' => [
                                    'type' => 'array',
                                    'minItems' => 2,
                                    'maxItems' => 5,
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'label' => ['type' => 'string', 'description' => 'Short 2-5 word option label in the user\'s language/dialect'],
                                            'description' => ['type' => 'string', 'description' => 'One concise line (<= 12 words) in the user\'s language/dialect'],
                                            'recommended' => ['type' => 'boolean', 'description' => 'True on the best recommended choice'],
                                        ],
                                        'required' => ['label'],
                                    ],
                                ],
                            ],
                            'required' => ['question', 'options'],
                        ],
                    ],
                ],
                'required' => ['questions'],
            ],
        ],
        [
            'name' => 'propose_delete_agent',
            'description' => 'Stage a proposal to permanently delete an agent and its container/volume/token.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['agent' => ['type' => 'string', 'description' => 'Agent UUID or name']],
                'required' => ['agent'],
            ],
        ],
        [
            'name' => 'list_connected_apps',
            'description' => 'Inspect which external apps are connected in Connect apps (WhatsApp, Telegram, My Browser, Email SMTP/IMAP, GitHub) and which are Coming soon.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        ],
        [
            'name' => 'github_list_repos',
            'description' => 'List repositories accessible to the connected GitHub account.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['limit' => ['type' => 'integer', 'description' => 'Max repositories (1-30, default 15)']],
            ],
        ],
        [
            'name' => 'github_list_issues',
            'description' => 'List issues or pull requests in a GitHub repository (owner/repo).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'repo' => ['type' => 'string', 'description' => 'Repository in owner/repo format'],
                    'state' => ['type' => 'string', 'enum' => ['open', 'closed', 'all']],
                    'limit' => ['type' => 'integer'],
                ],
                'required' => ['repo'],
            ],
        ],
        [
            'name' => 'github_create_issue',
            'description' => 'Create a new issue in a connected GitHub repository.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'repo' => ['type' => 'string', 'description' => 'Repository in owner/repo format'],
                    'title' => ['type' => 'string', 'description' => 'Issue title (1-250 chars)'],
                    'body' => ['type' => 'string', 'description' => 'Optional Markdown issue description'],
                ],
                'required' => ['repo', 'title'],
            ],
        ],
        [
            'name' => 'github_read_file',
            'description' => 'Read a file or directory listing from a connected GitHub repository.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'repo' => ['type' => 'string', 'description' => 'Repository in owner/repo format'],
                    'path' => ['type' => 'string', 'description' => 'File or directory path'],
                    'ref' => ['type' => 'string', 'description' => 'Optional branch or commit SHA'],
                ],
                'required' => ['repo', 'path'],
            ],
        ],
        [
            'name' => 'email_list_recent',
            'description' => 'Fetch headers (From, Subject, Date) of recent messages from the connected Email (IMAP) inbox.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['limit' => ['type' => 'integer', 'description' => 'Number of recent emails (1-15, default 8)']],
            ],
        ],
        [
            'name' => 'get_rag_status',
            'description' => 'Inspect detailed RAG & Document-to-Markdown status for an agent (attached files, formats, conversion engine, chunk count, Qdrant dense index, verification score, Knowledge docs).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['agent' => ['type' => 'string', 'description' => 'Agent UUID or exact name']],
                'required' => ['agent'],
            ],
        ],
        [
            'name' => 'search_agent_rag',
            'description' => 'Run a live read-only hybrid RAG search (Qdrant dense + BM25 + TF-IDF + Arabic light-stemming) across an agent\'s trained files and Knowledge Circle documents to inspect grounding and coverage.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'agent' => ['type' => 'string', 'description' => 'Agent UUID or exact name'],
                    'query' => ['type' => 'string', 'description' => 'Search query or question (1-500 chars)'],
                    'limit' => ['type' => 'integer', 'description' => 'Max excerpts (1-8, default 4)'],
                ],
                'required' => ['agent', 'query'],
            ],
        ],
        [
            'name' => 'propose_send_email',
            'description' => 'Stage an Action Card proposal for owner approval to send an email via the connected Email (SMTP) account.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'to' => ['type' => 'string', 'description' => 'Recipient email address'],
                    'subject' => ['type' => 'string', 'description' => 'Single-line subject (1-200 chars)'],
                    'body' => ['type' => 'string', 'description' => 'Plain-text email message body'],
                ],
                'required' => ['to', 'subject', 'body'],
            ],
        ],
    ];
}

/** An agent of the user's company that this user may see (employees: only their own). */
function mcp_resolve_agent(string $ref, array $u): array
{
    $needle = trim($ref);
    if ($needle === '') {
        api_fail(422, 'Specify an agent name or ID.');
    }
    if (is_uuid($needle)) {
        return assert_agent_access(
            q1("SELECT * FROM agents WHERE id=? AND tenant_id=? AND state <> 'deleted'", $needle, $u['tenant_id']),
            $u,
            "Agent '$needle' not found."
        );
    }
    [$ownSql, $ownArgs] = agent_owner_filter($u);
    $rows = q("SELECT * FROM agents WHERE tenant_id=? AND state <> 'deleted' AND LOWER(name)=LOWER(?)$ownSql", $u['tenant_id'], $needle, ...$ownArgs);
    if (count($rows) === 1) {
        return $rows[0];
    }
    if (count($rows) > 1) {
        api_fail(409, "Multiple agents are named '$needle'. Specify the agent UUID.");
    }
    api_fail(404, "Agent '$needle' not found.");
}

function mcp_create_proposal(array $ctx, ?string $agentId, string $actionType, string $title, string $summary, array $payload): array
{
    $pid = uuid4();
    q(
        'INSERT INTO agentfather_proposals(id, chat_id, tenant_id, user_id, agent_id, action_type, title, summary, payload) VALUES (?,?,?,?,?,?,?,?,?::jsonb)',
        $pid,
        $ctx['chat_id'],
        $ctx['tenant_id'],
        $ctx['user_id'],
        $agentId,
        $actionType,
        $title,
        $summary,
        json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
    );
    return [
        'status' => 'pending_confirmation',
        'proposal_id' => $pid,
        'action_type' => $actionType,
        'title' => $title,
        'summary' => $summary,
        'note' => 'Action Card created for the owner. Summarize the proposal and ask them to click Approve & Apply.',
    ];
}

function validate_pending_questions(mixed $raw): array
{
    if (!is_array($raw) || count($raw) < 1 || count($raw) > 3) {
        api_fail(422, 'questions must be a list of 1 to 3 questions.');
    }
    $clean = [];
    foreach ($raw as $item) {
        if (!is_array($item)) {
            api_fail(422, 'Each question must be an object.');
        }
        $qText = trim(redact((string)($item['question'] ?? '')));
        if (mb_strlen($qText) < 2 || mb_strlen($qText) > 400) {
            api_fail(422, 'Question text must be 2-400 characters.');
        }
        $opts = $item['options'] ?? null;
        if (!is_array($opts) || count($opts) < 2 || count($opts) > 5) {
            api_fail(422, 'Each question must have 2 to 5 options.');
        }
        $cleanOpts = [];
        $hasRec = false;
        foreach ($opts as $opt) {
            if (!is_array($opt)) {
                api_fail(422, 'Each option must be an object.');
            }
            $label = trim(redact((string)($opt['label'] ?? '')));
            if (mb_strlen($label) < 1 || mb_strlen($label) > 140) {
                api_fail(422, 'Option label must be 1-140 characters.');
            }
            $desc = trim(redact((string)($opt['description'] ?? '')));
            if (mb_strlen($desc) > 240) {
                $desc = mb_substr($desc, 0, 240);
            }
            $rec = (bool)($opt['recommended'] ?? false);
            if ($rec && !$hasRec) {
                $hasRec = true;
            } else {
                $rec = false;
            }
            $cleanOpts[] = ['label' => $label, 'description' => $desc, 'recommended' => $rec];
        }
        if (!$hasRec) {
            $cleanOpts[0]['recommended'] = true;
        }
        // Always put the recommended choice first so the UI and user scan predictably.
        usort($cleanOpts, fn($a, $b) => ($b['recommended'] ? 1 : 0) <=> ($a['recommended'] ? 1 : 0));
        $clean[] = [
            'question' => $qText,
            'multi_select' => (bool)($item['multi_select'] ?? false),
            'options' => $cleanOpts,
        ];
    }
    return ['id' => uuid4(), 'questions' => $clean];
}

/** The turn in progress of the account whose Agent Father is calling (from its MCP token). */
function mcp_active_context(?string $tenantId = null): array
{
    $tenantId ??= $GLOBALS['af_mcp_tenant'] ?? null;
    if (!is_string($tenantId) || !is_uuid($tenantId)) {
        api_fail(401, 'Unknown Agent Father account.');
    }
    $row = q1(
        'SELECT id AS chat_id, tenant_id, user_id FROM agentfather_chats WHERE tenant_id=? AND active_turn_id IS NOT NULL AND active_turn_expires_at > now() ORDER BY updated_at DESC LIMIT 1',
        $tenantId
    );
    if (!$row) {
        api_fail(409, 'No active Agent Father turn context.');
    }
    return $row;
}

function mcp_call_tool(string $name, array $args, ?array $ctxOverride = null): array
{
    $ctx = $ctxOverride ?? mcp_active_context();
    $u = ['id' => $ctx['user_id'], 'tenant_id' => $ctx['tenant_id']] + (isset($ctx['role']) ? ['role' => $ctx['role']] : []);
    $enabledProviders = $GLOBALS['af_enabled_providers'] ?? [];

    switch ($name) {
        case 'list_team':
            return team_list($u) + ['you' => $u['id']];

        case 'list_agents':
            [$ownSql, $ownArgs] = agent_owner_filter($u);
            $rows = q("SELECT * FROM agents WHERE tenant_id=? AND state <> 'deleted'$ownSql ORDER BY created_at DESC", $u['tenant_id'], ...$ownArgs);
            $owners = array_column(q('SELECT id, email FROM users WHERE tenant_id=?', $u['tenant_id']), 'email', 'id');
            $membersOf = agent_member_ids($u['tenant_id'], array_column($rows, 'id'));
            $waNumber = $rows ? platform_whatsapp_number() : null;
            return array_map(fn($a) => public_agent($a, active_job($a['id'], $u['tenant_id'])) + [
                'skills' => decode_agent_skills($a),
                'whatsapp' => wa_agent_access($a, $waNumber),
                'rag' => function_exists('agent_rag_summary') ? agent_rag_summary($u['tenant_id'], (string)$a['id']) : ['active' => false],
                'assigned_to' => array_values(array_filter(array_map(fn($id) => $owners[$id] ?? null, $membersOf[$a['id']] ?? []))),
            ], $rows);

        case 'get_agent':
            $a = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            return agent_detail_payload($a, $u) + [
                'whatsapp' => wa_agent_access($a, platform_whatsapp_number()),
                'rag' => function_exists('agent_rag_summary') ? agent_rag_summary($u['tenant_id'], (string)$a['id']) : ['active' => false],
            ];

        case 'get_agent_logs':
            $a = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            $limit = max(1, min(40, (int)($args['limit'] ?? 20)));
            $events = q(
                "SELECT timestamp, type, state, result, duration_ms FROM events WHERE agent_id=? AND tenant_id=? ORDER BY id DESC LIMIT $limit",
                $a['id'],
                $u['tenant_id']
            );
            return ['agent_id' => $a['id'], 'name' => $a['name'], 'state' => $a['state'], 'events' => $events];

        case 'get_company_profile':
            return ['company' => company_profile($u['tenant_id'])
                ?? 'Not set yet: ask the user to fill in their company profile (Company in the dashboard).'];

        case 'list_connected_providers':
            $models = [];
            foreach (AF_MODELS as $label => $id) {
                $prov = AF_MODEL_PROVIDER[$id];
                $models[] = ['id' => $id, 'label' => $label, 'provider' => $prov, 'connected' => in_array($prov, $enabledProviders, true)];
            }
            return [
                'connected_providers' => $enabledProviders,
                'runtimes' => ['hermes'],
                'models' => $models,
            ];

        case 'list_skill_catalog':
            $lib = account_skill_library($u['tenant_id'], $enabledProviders);
            return [
                'skills' => array_map(
                    fn($sk) => array_intersect_key($sk, ['id' => 1, 'name' => 1, 'description' => 1, 'source' => 1]),
                    active_skill_catalog($u['tenant_id'])
                ),
                'tools' => array_values(array_map(fn($t) => [
                    'feature' => $t['feature'], 'name' => $t['name'], 'description' => $t['description'],
                    'ready_for' => array_keys(array_filter($t['ready'])),
                    'needs' => $t['how'],
                    'risk' => $t['risk'],
                ], array_filter($lib['tools'], fn($t) => $t['active']))),
                'note' => 'Offer only these skills and tools: the user turned the others off in the Skills tab. A tool not ready for the '
                    . "agent's runtime needs its key in Model providers first (say so).",
                'features' => feature_catalog(),
            ];

        case 'set_chat_title':
            $cleanTitle = af_sanitize_chat_title((string)($args['title'] ?? ''));
            if (mb_strlen($cleanTitle, 'UTF-8') < 2) {
                api_fail(422, 'Provide a short title (2-60 characters).');
            }
            q(
                'UPDATE agentfather_chats SET title=?, updated_at=now() WHERE id=? AND tenant_id=? AND user_id=?',
                $cleanTitle,
                $ctx['chat_id'],
                $ctx['tenant_id'],
                $ctx['user_id']
            );
            return ['ok' => true, 'title' => $cleanTitle];

        case 'ask_user_question':
            $payload = validate_pending_questions($args['questions'] ?? null);
            q(
                'UPDATE agentfather_chats SET pending_question=?::jsonb, updated_at=now() WHERE id=? AND tenant_id=? AND user_id=?',
                json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                $ctx['chat_id'],
                $ctx['tenant_id'],
                $ctx['user_id']
            );
            return [
                'status' => 'question_displayed_to_user',
                'question_count' => count($payload['questions']),
                'note' => 'Interactive question card is now shown above the input. Reply with 1 short sentence restating what you understood for their company and inviting them to pick below (never repeat the options in text).',
            ];

        case 'propose_create_agent':
            $requestedRuntime = strtolower(trim((string)($args['runtime'] ?? 'hermes')));
            if ($requestedRuntime === '') {
                $requestedRuntime = 'hermes';
            }
            if ($requestedRuntime !== 'hermes') {
                api_fail(422, "Only the 'hermes' runtime is allowed in Agent Father. OpenClaw is disabled to keep server memory low.");
            }
            $cfgInput = [
                'name' => trim((string)($args['name'] ?? '')),
                'job' => trim((string)($args['job'] ?? '')),
                'instructions' => trim((string)($args['instructions'] ?? '')),
                'prohibited_tasks' => $args['prohibited_tasks'] ?? [],
                'channel_type' => 'telegram',
                'runtime' => 'hermes',
                'model' => (string)($args['model'] ?? ''),
                'allowed_users' => array_values(array_map('strval', (array)($args['allowed_users'] ?? []))),
            ];
            [$validCfg, $cfgErr] = validate_config($cfgInput);
            if (!$validCfg) {
                api_fail(422, $cfgErr ?? 'Invalid configuration');
            }
            if (!in_array(AF_MODEL_PROVIDER[$validCfg['model']], $enabledProviders, true)) {
                api_fail(422, "Model '{$validCfg['model']}' requires a connected provider (" . AF_MODEL_PROVIDER[$validCfg['model']] . ').');
            }
            $skills = [];
            foreach ((array)($args['skills'] ?? []) as $skItem) {
                if (is_array($skItem)) {
                    $skills = apply_skill_operation($skills, 'add', $skItem, $u['tenant_id']);
                }
            }
            [$cleanFeatures, $ftErr] = validate_features($args['features'] ?? []);
            if ($cleanFeatures === null) {
                api_fail(422, $ftErr ?? 'Invalid features');
            }
            assert_tools_allowed($u['tenant_id'], $cleanFeatures);
            // A manager may create the agent for one or more members of the company (it appears in their lists).
            $memberIds = resolve_agent_members($u, $args['for_members'] ?? (string)($args['for_member'] ?? ''));
            $forEmails = $memberIds === [$u['id']] ? [] : array_map(fn($id) => team_member($u, $id)['email'] ?? $id, $memberIds);
            $summary = "Create {$validCfg['name']} ({$validCfg['runtime']} · {$validCfg['model']}) on Telegram"
                . ($skills ? ' with ' . count($skills) . ' skill(s)' : '')
                . ($forEmails ? ' for ' . implode(', ', $forEmails) : '') . '.';
            return mcp_create_proposal($ctx, null, 'create', "Create agent: {$validCfg['name']}", $summary, [
                'config' => $validCfg,
                'skills' => $skills,
                'features' => (object)$cleanFeatures,
                'member_ids' => $memberIds,
            ]);

        case 'propose_edit_agent':
            $a = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            $patch = [];
            foreach (['name', 'job', 'instructions', 'prohibited_tasks', 'runtime', 'model', 'allowed_users'] as $k) {
                if (array_key_exists($k, $args)) {
                    $patch[$k] = $k === 'allowed_users' ? array_values(array_map('strval', (array)$args[$k])) : $args[$k];
                }
            }
            if ($patch === []) {
                api_fail(422, 'Provide at least one field to update.');
            }
            if (array_key_exists('runtime', $patch)) {
                $editRuntime = strtolower(trim((string)$patch['runtime']));
                if ($editRuntime !== 'hermes') {
                    api_fail(422, "Only the 'hermes' runtime is allowed in Agent Father. OpenClaw is disabled to keep server memory low.");
                }
                $patch['runtime'] = 'hermes';
            }
            $merged = [
                'name' => $patch['name'] ?? $a['name'],
                'job' => $patch['job'] ?? $a['job'],
                'instructions' => $patch['instructions'] ?? $a['instructions'],
                'prohibited_tasks' => $patch['prohibited_tasks'] ?? (json_decode((string)$a['prohibited_tasks'], true) ?: []),
                'channel_type' => $a['channel_type'],
                'runtime' => $patch['runtime'] ?? $a['runtime'],
                'model' => $patch['model'] ?? $a['model'],
                'allowed_users' => $patch['allowed_users'] ?? (json_decode((string)$a['allowed_users'], true) ?: []),
            ];
            [$validCfg, $cfgErr] = validate_config($merged);
            if (!$validCfg) {
                api_fail(422, $cfgErr ?? 'Invalid agent configuration');
            }
            if (array_key_exists('model', $patch) && !in_array(AF_MODEL_PROVIDER[$validCfg['model']], $enabledProviders, true)) {
                api_fail(422, "Model '{$validCfg['model']}' requires a connected provider.");
            }
            $summary = "Update " . implode(', ', array_keys($patch)) . " on {$a['name']}"
                . (in_array($a['state'], ['active', 'unhealthy'], true) ? ' and redeploy container.' : '.');
            return mcp_create_proposal($ctx, $a['id'], 'edit', "Edit agent: {$a['name']}", $summary, [
                'agent_name' => $a['name'],
                'patch' => $patch,
            ]);

        case 'propose_manage_skills':
            $a = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            $op = (string)($args['operation'] ?? '');
            $nextSkills = apply_skill_operation(decode_agent_skills($a), $op, $args, $u['tenant_id']);
            $names = array_map(fn($s) => $s['name'] . (($s['enabled'] ?? true) ? '' : ' (off)'), $nextSkills);
            $summary = "Apply skill change ($op) on {$a['name']}. Active skills: " . ($names ? implode(', ', $names) : 'none') . '.';
            return mcp_create_proposal($ctx, $a['id'], 'skills', "Update skills: {$a['name']}", $summary, [
                'agent_name' => $a['name'],
                'operation' => $op,
                'skills' => $nextSkills,
            ]);

        case 'propose_manage_features':
            $a = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            $incoming = $args['features'] ?? null;
            if (!is_array($incoming) || $incoming === []) {
                api_fail(422, 'Provide features to update.');
            }
            $merged = array_merge(decode_agent_features($a), $incoming);
            if (array_key_exists('welcome_message', $merged) && trim((string)$merged['welcome_message']) === '') {
                unset($merged['welcome_message']);
            }
            [$cleanFeatures, $ftErr] = validate_features($merged);
            if ($cleanFeatures === null) {
                api_fail(422, $ftErr ?? 'Invalid features');
            }
            assert_tools_allowed($u['tenant_id'], $cleanFeatures, decode_agent_features($a));
            $summary = "Update features (" . implode(', ', array_keys($incoming)) . ") on {$a['name']}.";
            return mcp_create_proposal($ctx, $a['id'], 'features', "Update features: {$a['name']}", $summary, [
                'agent_name' => $a['name'],
                'features' => (object)$cleanFeatures,
            ]);

        case 'propose_switch_agent':
            $a = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            $on = $args['enabled'] ?? null;
            if (!is_bool($on)) {
                api_fail(422, 'enabled must be boolean.');
            }
            $jobType = switch_job_type($a['state'], $on);
            if ($jobType === null) {
                api_fail(409, "{$a['name']} is already " . ($on ? 'on' : 'off') . '.');
            }
            $label = $on ? 'Turn On' : 'Turn Off';
            return mcp_create_proposal($ctx, $a['id'], 'switch', "$label: {$a['name']}", "$label agent {$a['name']} ({$a['channel_account']}).", [
                'agent_name' => $a['name'],
                'enabled' => $on,
            ]);

        case 'propose_redeploy_agent':
            $a = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            return mcp_create_proposal($ctx, $a['id'], 'redeploy', "Redeploy: {$a['name']}", "Rebuild and restart {$a['name']} keeping its data volume.", [
                'agent_name' => $a['name'],
            ]);

        case 'propose_delete_agent':
            $a = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            return mcp_create_proposal($ctx, $a['id'], 'delete', "Delete agent: {$a['name']}", "Permanently stop {$a['name']} ({$a['channel_account']}) and remove its container, volume, and bot token.", [
                'agent_name' => $a['name'],
            ]);

        case 'list_connected_apps':
            return connectors_summary($u);

        case 'github_list_repos':
            return connectors_github_action($u, 'list_repos', ['limit' => (int)($args['limit'] ?? 15)]);

        case 'github_list_issues':
            return connectors_github_action($u, 'list_issues', [
                'repo' => (string)($args['repo'] ?? ''),
                'state' => (string)($args['state'] ?? 'open'),
                'limit' => (int)($args['limit'] ?? 15),
            ]);

        case 'github_create_issue':
            return connectors_github_action($u, 'create_issue', [
                'repo' => (string)($args['repo'] ?? ''),
                'title' => (string)($args['title'] ?? ''),
                'body' => (string)($args['body'] ?? ''),
            ]);

        case 'github_read_file':
            return connectors_github_action($u, 'read_file', [
                'repo' => (string)($args['repo'] ?? ''),
                'path' => (string)($args['path'] ?? ''),
                'ref' => (string)($args['ref'] ?? ''),
            ]);

        case 'email_list_recent':
            return connectors_email_list($u, (int)($args['limit'] ?? 8));

        case 'get_rag_status':
            $a = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            $rag = function_exists('agent_rag_summary') ? agent_rag_summary($u['tenant_id'], (string)$a['id']) : ['active' => false];
            $docFormats = [];
            try {
                if (!empty($rag['run_id'])) {
                    foreach (q('SELECT source_format, conversion_engine, count(*) AS n FROM fine_tune_docs WHERE tenant_id=? AND run_id=? GROUP BY source_format, conversion_engine', $u['tenant_id'], (string)$rag['run_id']) as $fr) {
                        $docFormats[] = ['format' => (string)($fr['source_format'] ?? ''), 'engine' => (string)($fr['conversion_engine'] ?? ''), 'count' => (int)($fr['n'] ?? 0)];
                    }
                }
            } catch (Throwable) {
                // Soft defaults in minimal mocks.
            }
            return [
                'agent_id' => $a['id'],
                'name' => $a['name'],
                'rag' => $rag,
                'doc_formats' => $docFormats,
                'doc2md_enabled' => true,
            ];

        case 'search_agent_rag':
            $a = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            $query = trim((string)($args['query'] ?? ''));
            if ($query === '' || mb_strlen($query) > 500) {
                api_fail(422, 'Provide a search query (1 to 500 characters).');
            }
            $limit = max(1, min(8, (int)($args['limit'] ?? 4)));
            if (!function_exists('agent_build_rag_context')) {
                return ['agent_id' => $a['id'], 'name' => $a['name'], 'has_rag' => false, 'context' => ''];
            }
            $built = agent_build_rag_context($a, $query, ['channel' => 'fine_tuning', 'max_chars' => 5500, 'dense_timeout' => 5, 'limit' => $limit]);
            return [
                'agent_id' => $a['id'],
                'name' => $a['name'],
                'query' => $query,
                'limit' => $limit,
                'has_rag' => (bool)($built['meta']['has_rag'] ?? false),
                'rag_mode' => (string)($built['meta']['rag_mode'] ?? 'none'),
                'files' => $built['meta']['files'] ?? [],
                'chunks_used' => (int)($built['meta']['chunks_used'] ?? 0),
                'context' => $built['context'],
            ];

        case 'propose_send_email':
            $to = trim((string)($args['to'] ?? ''));
            $subject = trim((string)($args['subject'] ?? ''));
            $emailBody = trim((string)($args['body'] ?? ''));
            if ($to === '' || preg_match('/[\r\n\0]/', $to) || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
                api_fail(422, 'Specify a valid recipient email address.');
            }
            if ($subject === '' || preg_match('/[\r\n\0]/', $subject) || mb_strlen($subject) > 200) {
                api_fail(422, 'Subject must be 1–200 characters on a single line.');
            }
            if ($emailBody === '' || mb_strlen($emailBody) > 10000) {
                api_fail(422, 'Email body must be 1–10000 characters.');
            }
            $summary = connectors_summary($u);
            if (empty($summary['email']['configured'])) {
                api_fail(409, 'Email is not connected yet. Open Connect apps to connect Email (SMTP/IMAP) first.');
            }
            return mcp_create_proposal($ctx, null, 'email_send', "Send email: $subject", "Send email from {$summary['email']['account']} to $to.", [
                'to' => $to,
                'subject' => $subject,
                'body' => redact($emailBody),
            ]);

        default:
            api_fail(404, "Unknown MCP tool: $name");
    }
}

/** Handles one JSON-RPC 2.0 MCP message and returns ['status' => int, 'body' => ?array]. */
function handle_mcp_payload(array $rpc, ?array $ctxOverride = null): array
{
    $id = $rpc['id'] ?? null;
    $method = (string)($rpc['method'] ?? '');
    $params = is_array($rpc['params'] ?? null) ? $rpc['params'] : [];

    if ($id === null && str_starts_with($method, 'notifications/')) {
        return ['status' => 202, 'body' => null];
    }

    $ok = fn(mixed $result) => ['status' => 200, 'body' => ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]];
    $err = fn(int $code, string $msg) => ['status' => 200, 'body' => ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]]];

    switch ($method) {
        case 'initialize':
            $reqVersion = (string)($params['protocolVersion'] ?? '2025-03-26');
            $supported = ['2024-11-05', '2025-03-26', '2025-06-18', '2025-11-25'];
            $version = in_array($reqVersion, $supported, true) ? $reqVersion : '2025-03-26';
            return $ok([
                'protocolVersion' => $version,
                'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'agent-factory-mcp', 'version' => '1.0.0'],
            ]);
        case 'ping':
            return $ok(new stdClass());
        case 'tools/list':
            return $ok(['tools' => af_mcp_tools()]);
        case 'tools/call':
            $toolName = (string)($params['name'] ?? '');
            $toolArgs = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            try {
                $res = mcp_call_tool($toolName, $toolArgs, $ctxOverride);
                return $ok([
                    'content' => [['type' => 'text', 'text' => json_encode($res, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]],
                    'isError' => false,
                ]);
            } catch (HttpError $e) {
                return $ok([
                    'content' => [['type' => 'text', 'text' => $e->getMessage()]],
                    'isError' => true,
                ]);
            }
        default:
            return $err(-32601, "Method not found: $method");
    }
}
