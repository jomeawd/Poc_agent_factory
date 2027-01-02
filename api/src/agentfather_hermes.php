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
    if (defined('CURLOPT_TCP_KEEPALIVE')) {
        $opts[CURLOPT_TCP_KEEPALIVE] = 1;
    }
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
        240
    );
    // Fallback cleanly if an older Hermes API server rejects the optional images field.
    if ($images !== [] && in_array($code, [400, 422], true)) {
        $note = implode(', ', array_map(fn(array $img): string => $img['name'], $images));
        [$code, $resp] = hermes_api_call(
            $runtime,
            'POST',
            '/api/sessions/' . rawurlencode($hermesSessionId) . '/chat',
            ['message' => $message . "\n\n[User attached image(s): {$note}]"],
            240
        );
    }
    if ($code === 404) {
        ensure_hermes_session($runtime, $hermesSessionId);
        [$code, $resp] = hermes_api_call(
            $runtime,
            'POST',
            '/api/sessions/' . rawurlencode($hermesSessionId) . '/chat',
            $payload,
            240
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

function af_normalize_effort(string $effort): string
{
    $norm = strtolower(trim($effort));
    return match ($norm) {
        'low', 'fast' => 'low',
        'high', 'deep' => 'high',
        default => 'medium',
    };
}

/** Per-turn reasoning effort directive prepended upstream only (never stored in chat history or requiring container restarts). */
function af_effort_directive(string $effort): string
{
    return match (af_normalize_effort($effort)) {
        'low' => '[Effort: Low] Keep replies brief and direct. For agent tasks, minimize tool calls and skip optional clarifying questions when intent is reasonably clear.',
        'high' => '[Effort: High] Use deep architectural reasoning. Keep greetings instant with zero tools; for agent tasks, gather only relevant context (company profile, providers, active skills library, plus fleet/knowledge only if editing or RAG/circles apply) in one parallel step without duplicate reads, ask 1-2 clickable questions via ask_user_question only if essential, then craft comprehensive instructions and tight red lines.',
        default => '[Effort: Medium] Use balanced depth and clarity. Keep greetings instant with zero tools; for agent tasks, read relevant context in parallel and use ask_user_question only for essential clarifying choices.',
    };
}

function af_tool_status_label(string $toolName): string
{
    $clean = strtolower(trim($toolName));
    $clean = (string)preg_replace('/^(?:mcp__[^_]+(?:_[^_]+)*__|mcp_agent_factory_|agent_factory[.:])/', '', $clean);
    return match ($clean) {
        '_thinking', 'thinking', 'reasoning' => 'Thinking',
        'memory' => 'Checking memory',
        'session_search' => 'Searching past chats',
        'image_generate' => 'Generating image',
        'clarify' => 'Preparing questions',
        'todo' => 'Planning steps',
        'skills_list', 'skill_view' => 'Checking skills',
        'list_agents' => 'Checking your agents',
        'get_agent' => 'Reading agent details',
        'get_agent_logs' => 'Reading agent logs',
        'list_team' => 'Checking team members',
        'list_providers', 'list_connected_providers' => 'Checking providers',
        'list_skills', 'get_skills_catalog', 'list_skill_catalog' => 'Checking skills',
        'list_knowledge' => 'Checking knowledge circles',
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
        'propose_clone_agent' => 'Cloning agent draft',
        'propose_edit_agent' => 'Drafting agent updates',
        'propose_manage_skills', 'propose_update_skills' => 'Preparing skills update',
        'propose_manage_features', 'propose_update_features' => 'Preparing feature changes',
        'propose_switch_agent' => 'Preparing status change',
        'propose_redeploy_agent' => 'Preparing redeploy',
        'propose_delete_agent' => 'Preparing removal',
        'propose_update_company' => 'Drafting company update',
        'propose_assign_agent_members' => 'Preparing team assignment',
        'propose_save_custom_skill' => 'Drafting custom skill',
        'propose_delete_custom_skill' => 'Preparing skill deletion',
        'propose_toggle_library_item' => 'Preparing library toggle',
        'propose_save_knowledge_circle' => 'Drafting knowledge circle',
        'propose_delete_knowledge_circle' => 'Preparing circle removal',
        'propose_add_knowledge_note' => 'Drafting knowledge note',
        'propose_delete_knowledge_doc' => 'Preparing doc removal',
        'propose_add_shared_memory' => 'Drafting shared memory',
        'propose_forget_shared_memory' => 'Preparing memory removal',
        'propose_sync_knowledge' => 'Preparing knowledge sync',
        'propose_add_rag_note' => 'Drafting RAG note',
        'propose_train_and_apply_rag' => 'Preparing RAG training',
        'propose_add_rag_check' => 'Drafting RAG check',
        'propose_unpublish_rag' => 'Preparing RAG unpublish',
        'propose_send_email' => 'Drafting email',
        'ask_user_question' => 'Preparing questions',
        'set_chat_title' => 'Naming conversation',
        default => 'Working',
    };
}

function af_sanitize_tool_id(string $toolName): string
{
    $clean = strtolower(trim($toolName));
    $clean = (string)preg_replace('/^(?:mcp__[^_]+(?:_[^_]+)*__|mcp_agent_factory_|agent_factory[.:])/', '', $clean);
    $clean = (string)preg_replace('/[^a-z0-9_-]/', '', $clean);
    return substr($clean, 0, 64);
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
            $toolId = af_sanitize_tool_id($tool);
            $onEvent(['event' => 'status', 'label' => af_tool_status_label($tool), 'tool' => $toolId !== '' ? $toolId : null]);
        }
        return;
    }
    if ($event === 'tool.completed' || $event === 'tool.failed') {
        $tool = is_string($data['tool_name'] ?? null) ? $data['tool_name'] : '';
        $toolId = $tool !== '' ? af_sanitize_tool_id($tool) : '';
        $onEvent([
            'event' => 'status',
            'label' => 'Thinking',
            'tool' => $toolId !== '' ? $toolId : null,
            'done' => true,
            'failed' => $event === 'tool.failed',
        ]);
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
            return [$code, is_string($errBody) ? $errBody : '', $state, false, 0];
        }

        $url = rtrim((string)$runtime['url'], '/') . '/api/sessions/' . rawurlencode($hermesSessionId) . '/chat/stream';
        $ch = curl_init($url);
        $statusCode = 0;
        $sseBuffer = '';
        $errBody = '';
        $aborted = false;

        $curlOpts = [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_TIMEOUT => 300,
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
        ];
        if (defined('CURLOPT_TCP_KEEPALIVE')) {
            $curlOpts[CURLOPT_TCP_KEEPALIVE] = 1;
        }
        if (defined('CURLOPT_TCP_KEEPIDLE')) {
            $curlOpts[CURLOPT_TCP_KEEPIDLE] = 15;
        }
        if (defined('CURLOPT_TCP_KEEPINTVL')) {
            $curlOpts[CURLOPT_TCP_KEEPINTVL] = 5;
        }
        curl_setopt_array($ch, $curlOpts);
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
            return [0, '', $state, true, 0];
        }
        if ($ok === false && ($statusCode === 0 || ($errno !== 0 && $state['final'] === ''))) {
            return [$statusCode, $errBody, $state, false, $errno];
        }
        return [$statusCode, $errBody, $state, false, 0];
    };

    $runStream = function (array $reqPayload) use ($attempt, $shouldAbort): array {
        $res = $attempt($reqPayload);
        $code = $res[0] ?? 0;
        $state = $res[2];
        $errno = $res[4] ?? 0;
        $errLower = strtolower((string)($state['error'] ?? '') . ' ' . (string)($res[1] ?? ''));
        $transientUpstream = !$res[3] && $state['streamed'] === '' && $state['final'] === ''
            && ($errno !== 0
                || in_array($code, [429, 502, 503, 529], true)
                || ($state['error'] !== '' && preg_match('/rate.?limit|overloaded|429|529|temporar|timeout|connection/', $errLower)));
        // Self-heal once automatically on transient pre-token drops or upstream rate-limit/overload blips.
        if ($transientUpstream && ($shouldAbort === null || !$shouldAbort())) {
            $waitMs = (in_array($code, [429, 529], true) || str_contains($errLower, 'rate') || str_contains($errLower, 'overloaded')) ? 2000 : 450;
            usleep($waitMs * 1000);
            if ($shouldAbort === null || !$shouldAbort()) {
                $res = $attempt($reqPayload);
            }
        }
        return $res;
    };

    [$code, $errBody, $state, $aborted, $errno] = $runStream($payload);
    if ($aborted || $state['cancelled']) {
        return ['content' => '', 'cancelled' => true];
    }

    if ($images !== [] && in_array($code, [400, 422], true)) {
        $note = implode(', ', array_map(fn(array $img): string => $img['name'], $images));
        $payload = ['message' => $message . "\n\n[User attached image(s): {$note}]"];
        [$code, $errBody, $state, $aborted, $errno] = $runStream($payload);
        if ($aborted || $state['cancelled']) {
            return ['content' => '', 'cancelled' => true];
        }
    }

    if ($code === 404) {
        ensure_hermes_session($runtime, $hermesSessionId);
        [$code, $errBody, $state, $aborted, $errno] = $runStream($payload);
        if ($aborted || $state['cancelled']) {
            return ['content' => '', 'cancelled' => true];
        }
    }

    // Older Hermes images without /chat/stream OR pre-token stream disconnects fall back cleanly to synchronous turn.
    if (in_array($code, [404, 405, 501], true)
        || ($errno !== 0 && $state['streamed'] === '' && $state['final'] === '' && $custom === null)) {
        $fallback = send_hermes_chat_turn($runtime, $hermesSessionId, $message, $images, true);
        if ($fallback !== '') {
            $onEvent(['event' => 'delta', 'delta' => $fallback]);
        }
        return ['content' => $fallback, 'cancelled' => false];
    }

    if ($errno !== 0 && $state['final'] === '') {
        throw new StepError('Agent Father stream was interrupted', 502);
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
        "/^(hi|hello|hey|yo|sup|good morning|good afternoon|good evening|hola|buenas|buenos d[ií]as|buenas tardes|buenas noches|salut|bonjour|bonsoir|coucou|merci(?: beaucoup)?|au revoir|bonne journ[eé]e|bonne soir[eé]e|bonne nuit|[çc]a va|d['’]accord|hallo|guten tag|guten morgen|guten abend|ciao|buongiorno|buonasera|ol[aá]|oi|merhaba|selam|привет|مرحبا|مرحباً|اهلا|أهلا|أهلاً|هلا|يا هلا|هلو|سلام|السلام عليكم|ازيك|إزيك|عامل ايه|عامل إيه|اخبارك|أخبارك|صباح الخير|مساء الخير|شلونك|كيفك|كيف حالك)[!.؟?,\\s]*$/u",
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
        "/^(?:please\\s+|can you\\s+|could you\\s+|i want you to\\s+|help me\\s+|s['’]il vous pla[iî]t\\s*,?\\s*|s['’]il te pla[iî]t\\s*,?\\s*|est[- ]ce que (?:tu peux|vous pouvez)\\s+|tu peux\\s+|vous pouvez\\s+|peux[- ]tu\\s+|pouvez[- ]vous\\s+|dis[- ]moi\\s+|montre[- ]moi\\s+|fais[- ]moi\\s+|donne[- ]moi\\s+|merci de\\s+|j['’]aimerais\\s+|je veux\\s+|aide[- ]moi [àa]\\s+|por favor\\s*,?\\s*|puedes\\s+|podr[ií]as\\s+|quiero\\s+|bitte\\s*,?\\s*|kannst du\\s+|k[öo]nnten sie\\s+|من فضلك\\s+|لو سمحت\\s+|ممكن\\s+|عاوزك\\s+|عايزك\\s+|أريد\\s+|اريد\\s+)/iu",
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
        'after_msg_index' => array_key_exists('after_msg_index', $p) && $p['after_msg_index'] !== null ? (int)$p['after_msg_index'] : null,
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

/** Renames a saved Agent Father chat (single-line sanitized title, 1–60 chars). */
function af_chat_rename(string $chatId, array $u, string $rawTitle): array
{
    $chat = af_chat_row($chatId, $u);
    $clean = af_sanitize_chat_title($rawTitle);
    if ($clean === '') {
        api_fail(422, 'Provide a chat title (1–60 characters).');
    }
    q(
        'UPDATE agentfather_chats SET title=?, updated_at=now() WHERE id=? AND tenant_id=? AND user_id=?',
        $clean,
        $chat['id'],
        $u['tenant_id'],
        $u['id']
    );
    return af_chat_out(af_chat_row($chat['id'], $u));
}

function af_chat_ensure_runtime(array $u): array
{
    try {
        return broker('POST', '/agentfather/runtime/ensure', [
            'mcp_url' => 'http://api:8000/internal/mcp',
            'mcp_token' => af_mcp_token($u['tenant_id']),
        ], ['scope' => key_scope_for($u['tenant_id'])], 90);
    } catch (StepError $e) {
        $code = $e->getCode();
        api_fail($code >= 400 && $code < 500 ? $code : 502, $e->getMessage());
    }
}

/** @return array{chat: array, text: string, images: array, msgs: array, title: string, titleBeforeTurn: string, proposalsBefore: int, assumeSessionExists: bool, runtime: ?array} */
function af_chat_prepare_turn(string $chatId, array $u, string $rawText, array $rawImages = [], string $effort = 'medium', bool $ensureRuntime = true, bool $retry = false): array
{
    $images = af_sanitize_chat_images($rawImages);
    $chat = af_chat_row($chatId, $u);
    $turnActive = !empty($chat['active_turn_id'])
        && (!isset($chat['active_turn_expires_at']) || strtotime((string)$chat['active_turn_expires_at']) > time());
    if ($turnActive) {
        api_fail(409, 'A reply is already in progress for this chat. Wait for it to finish or click Stop.');
    }

    // Persist the user's message & chat title right away so switching views never loses it.
    $msgs = is_string($chat['messages']) ? json_decode($chat['messages'], true) : $chat['messages'];
    if (!is_array($msgs)) {
        $msgs = [];
    }
    if (($msgs[0]['role'] ?? '') === 'assistant' && ($msgs[0]['content'] ?? '') === AF_HERMES_LEGACY_GREETING) {
        array_shift($msgs);
    }

    $text = trim(redact($rawText));
    if ($retry) {
        // Drop the trailing assistant reply (if any) and reuse the trailing user message without duplicating it.
        if ($msgs !== [] && ($msgs[count($msgs) - 1]['role'] ?? '') === 'assistant') {
            array_pop($msgs);
        }
        if ($msgs !== [] && ($msgs[count($msgs) - 1]['role'] ?? '') === 'user') {
            if ($text === '') {
                $text = trim((string)($msgs[count($msgs) - 1]['content'] ?? ''));
            }
        } elseif ($text === '') {
            api_fail(422, 'There is no message to retry.');
        } else {
            $msgs[] = ['role' => 'user', 'content' => $text];
        }
    } else {
        if ($text === '' && $images === []) {
            api_fail(422, 'Type a message for Agent Father.');
        }
        if ($text === '' && $images !== []) {
            $text = 'Please review the attached image' . (count($images) === 1 ? '' : 's') . '.';
        }
        if (mb_strlen($text) > 24000) {
            api_fail(422, 'Message (including attached files) must be under 24,000 characters.');
        }
        $storedText = $text;
        if ($images !== []) {
            $imgList = implode(', ', array_map(fn(array $img): string => $img['name'], $images));
            $storedText .= "\n\n[Attached image" . (count($images) === 1 ? '' : 's') . ": {$imgList}]";
        }
        $msgs[] = ['role' => 'user', 'content' => $storedText];
    }
    if (mb_strlen($text) > 24000) {
        api_fail(422, 'Message (including attached files) must be under 24,000 characters.');
    }

    $normalizedEffort = af_normalize_effort($effort);
    $promptText = af_effort_directive($normalizedEffort) . "\n\n" . $text;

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

    $runtime = $ensureRuntime ? af_chat_ensure_runtime($u) : null;

    return [
        'chat' => $chat,
        'text' => $promptText,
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

function af_chat_send_message(string $chatId, array $u, string $rawText, array $rawImages = [], string $effort = 'medium', bool $retry = false): array
{
    // If the browser connection drops mid-turn, still finish saving Agent Father's reply so the UI recovers it cleanly.
    if (function_exists('ignore_user_abort')) {
        ignore_user_abort(true);
    }
    $prep = af_chat_prepare_turn($chatId, $u, $rawText, $rawImages, $effort, true, $retry);
    $chat = $prep['chat'];

    // One turn at a time per account (the tool calls of a turn find it by account), accounts in parallel.
    q('SELECT pg_advisory_lock(' . AF_TURN_LOCK_CLASS . ', hashtext(?))', $u['tenant_id']);
    $turnId = uuid4();
    $turnStopped = false;
    try {
        q(
            "UPDATE agentfather_chats SET active_turn_id=?, active_turn_expires_at = now() + interval '330 seconds', updated_at=now() WHERE id=? AND tenant_id=? AND user_id=?",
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
function af_chat_stream_message(string $chatId, array $u, string $rawText, array $rawImages = [], ?callable $emitFn = null, string $effort = 'medium', bool $retry = false): void
{
    // Defer runtime/ensure until AFTER SSE headers + initial status frame are flushed so cold boots never appear frozen.
    $prep = af_chat_prepare_turn($chatId, $u, $rawText, $rawImages, $effort, false, $retry);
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
    }

    $emit = function (string $event, array $data) use ($emitFn): void {
        if ($emitFn !== null) {
            $emitFn($event, $data);
            return;
        }
        // If the browser's SSE socket dropped, skip writing to the closed pipe while letting Hermes finish.
        if (function_exists('connection_aborted') && connection_aborted() === 1) {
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
    $emit('status', ['label' => 'Starting runtime']);

    q('SELECT pg_advisory_lock(' . AF_TURN_LOCK_CLASS . ', hashtext(?))', $u['tenant_id']);
    $turnId = uuid4();
    $turnStopped = false;
    $abortedLocally = false;
    $lastStopCheckAt = 0.0;
    $lastKeepaliveAt = microtime(true);
    $reply = '';
    $streamErr = null;

    // Never abort Hermes on HTTP/SSE connection_aborted(): honor ignore_user_abort(true) so a transient
    // client blip finishes cleanly on the server and the UI recovers the saved reply silently. Only explicit
    // /stop (clearing active_turn_id) cancels the upstream LLM run.
    $shouldAbort = function () use ($chat, $turnId, &$lastStopCheckAt, &$lastKeepaliveAt, &$abortedLocally, $emitFn): bool {
        if ($abortedLocally) {
            return true;
        }
        $now = microtime(true);
        if ($emitFn === null && (!function_exists('connection_aborted') || connection_aborted() === 0)
            && ($now - $lastKeepaliveAt) >= 5.0) {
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
            "UPDATE agentfather_chats SET active_turn_id=?, active_turn_expires_at = now() + interval '330 seconds', updated_at=now() WHERE id=? AND tenant_id=? AND user_id=?",
            $turnId,
            $chat['id'],
            $u['tenant_id'],
            $u['id']
        );
        try {
            $runtime = af_chat_ensure_runtime($u);
        } catch (Throwable $e) {
            $streamErr = $e instanceof HttpError || $e instanceof StepError
                ? $e
                : new StepError('Could not start Agent Father runtime.', 502);
            $runtime = null;
        }

        if ($runtime !== null && !$shouldAbort()) {
            $emit('status', ['label' => 'Working']);
            $res = send_hermes_chat_stream(
                $runtime,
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
                        $payload = ['label' => $label];
                        if (is_string($ev['tool'] ?? null) && $ev['tool'] !== '') {
                            $payload['tool'] = $ev['tool'];
                        }
                        if (!empty($ev['done'])) {
                            $payload['done'] = true;
                        }
                        if (!empty($ev['failed'])) {
                            $payload['failed'] = true;
                        }
                        $emit('status', $payload);
                    }
                },
                $shouldAbort
            );
            if ($res['cancelled'] || $abortedLocally) {
                $turnStopped = true;
            } else {
                $reply = redact(af_keep_reply_images($res['content'], $chat));
            }
        } elseif ($abortedLocally) {
            $turnStopped = true;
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
                $patch = is_array($payload['patch'] ?? null) ? $payload['patch'] : [];
                $notes = [];
                if ($patch !== []) {
                    $agent = edit_agent((string)$p['agent_id'], $u, $patch);
                    $notes[] = "Updated {$agent['name']}";
                }
                if (array_key_exists('member_ids', $payload) && is_array($payload['member_ids'])) {
                    $memRes = set_agent_members($u, (string)$p['agent_id'], $payload['member_ids']);
                    $memEmails = implode(', ', array_column($memRes['members'], 'email')) ?: 'nobody';
                    $notes[] = "Assigned to {$memEmails}";
                }
                $note = ($notes ? implode('; ', $notes) : 'Updated agent') . '.';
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
            case 'company':
                require_manager($u, 'update the company profile');
                $comp = is_array($payload['company'] ?? null) ? $payload['company'] : [];
                [$validComp, $compErr] = validate_company($comp);
                if ($validComp === null) {
                    api_fail(422, $compErr ?? 'Invalid company profile.');
                }
                save_company($u['tenant_id'], $validComp);
                $queued = 0;
                if (!empty($payload['apply_to_agents'])) {
                    $queued = apply_company_to_agents($u['tenant_id']);
                }
                $note = "Updated company profile ({$validComp['name']})."
                    . ($queued > 0 ? " Queued redeploy for $queued running agent(s)." : '');
                break;
            case 'members':
                $memRes = set_agent_members($u, (string)$p['agent_id'], is_array($payload['member_ids'] ?? null) ? $payload['member_ids'] : []);
                $emails = implode(', ', array_column($memRes['members'], 'email')) ?: 'nobody';
                $note = "Updated team assignment for " . ($payload['agent_name'] ?? 'agent') . ": {$emails}.";
                break;
            case 'skill_library':
                require_manager($u, 'manage the skills library');
                $op = (string)($payload['op'] ?? '');
                if ($op === 'save_custom') {
                    $saved = save_custom_skill($u['tenant_id'], (array)($payload['skill'] ?? []), $payload['skill_id'] ?? null);
                    $note = "Saved custom skill \"{$saved['name']}\" ({$saved['id']}).";
                } elseif ($op === 'delete_custom') {
                    delete_custom_skill($u['tenant_id'], (string)($payload['skill_id'] ?? ''));
                    $note = "Deleted custom skill ({$payload['skill_id']}).";
                } elseif ($op === 'toggle_item') {
                    $enabled = (bool)($payload['enabled'] ?? false);
                    set_account_skill($u['tenant_id'], (string)($payload['item_id'] ?? ''), $enabled);
                    $note = ($enabled ? 'Enabled ' : 'Disabled ') . ($payload['item_name'] ?? $payload['item_id']) . ' in the skills library.';
                } else {
                    api_fail(422, 'Unsupported skill library operation.');
                }
                break;
            case 'circle':
                require_manager($u, 'manage knowledge circles');
                $op = (string)($payload['op'] ?? '');
                if ($op === 'create') {
                    $res = knowledge_circle_create($u, (array)($payload['circle'] ?? []));
                    $note = "Created knowledge circle \"{$res['circle']['name']}\".";
                } elseif ($op === 'update') {
                    $res = knowledge_circle_update($u, (string)($payload['circle_id'] ?? ''), (array)($payload['circle'] ?? []));
                    $note = "Updated knowledge circle \"{$res['circle']['name']}\".";
                } elseif ($op === 'delete') {
                    knowledge_circle_delete($u, (string)($payload['circle_id'] ?? ''));
                    $note = 'Deleted knowledge circle ' . ($payload['circle_name'] ?? '') . '.';
                } else {
                    api_fail(422, 'Unsupported circle operation.');
                }
                break;
            case 'knowledge':
                $op = (string)($payload['op'] ?? '');
                if ($op === 'add_note') {
                    $docRes = knowledge_add_doc(
                        $u,
                        $payload['agent_id'] ?? null,
                        $payload['circle_id'] ?? null,
                        [
                            'title' => (string)($payload['title'] ?? ''),
                            'text' => (string)($payload['content'] ?? ''),
                        ]
                    );
                    $note = "Added knowledge note \"{$docRes['doc']['title']}\".";
                } elseif ($op === 'delete_doc') {
                    knowledge_delete_doc($u, (string)($payload['doc_id'] ?? ''));
                    $note = 'Removed knowledge document ' . ($payload['doc_title'] ?? '') . '.';
                } elseif ($op === 'sync') {
                    $syncRes = knowledge_sync($u);
                    $synced = is_array($syncRes['synced'] ?? null) ? $syncRes['synced'] : [];
                    $skipped = is_array($syncRes['skipped'] ?? null) ? $syncRes['skipped'] : [];
                    $note = $synced
                        ? 'Synced knowledge on ' . implode(', ', $synced) . '.'
                        : 'Knowledge is already up to date.';
                    if ($skipped) {
                        $note .= ' Skipped ' . count($skipped) . ' agent(s).';
                    }
                } else {
                    api_fail(422, 'Unsupported knowledge operation.');
                }
                break;
            case 'memory':
                $op = (string)($payload['op'] ?? '');
                if ($op === 'add') {
                    $memRes = knowledge_memory_add_manual($u, (string)($payload['circle_id'] ?? ''), ['fact' => (string)($payload['fact'] ?? '')]);
                    $note = 'Added shared memory fact (' . (int)($memRes['added'] ?? 0) . ' saved).';
                } elseif ($op === 'forget') {
                    knowledge_memory_forget($u, (string)($payload['memory_id'] ?? ''));
                    $note = 'Forgot shared memory fact.';
                } else {
                    api_fail(422, 'Unsupported shared memory operation.');
                }
                break;
            case 'rag':
                $op = (string)($payload['op'] ?? '');
                if ($op === 'add_note') {
                    $docInput = [
                        'title' => (string)($payload['title'] ?? ''),
                        'text' => (string)($payload['content'] ?? ''),
                    ];
                    if (!empty($payload['run_id'])) {
                        $res = fine_tune_add_doc($u, (string)$payload['run_id'], $docInput);
                        $note = "Added RAG note \"{$res['doc']['title']}\" to run {$res['run']['id']}.";
                    } else {
                        $res = fine_tune_create_run($u, (string)$p['agent_id'], $docInput + ['note' => (string)($payload['note'] ?? '')]);
                        $note = "Created draft RAG run {$res['run']['id']} with \"{$payload['title']}\".";
                    }
                } elseif ($op === 'train_or_apply') {
                    $run = fine_tune_run_row($u, (string)($payload['run_id'] ?? ''));
                    if ($run['status'] === 'completed') {
                        $res = fine_tune_apply($u, (string)$run['id']);
                        $note = !empty($res['live'])
                            ? "Published RAG run {$run['id']} live."
                            : "Scheduled RAG run {$run['id']} for next deploy.";
                    } else {
                        $res = fine_tune_train_start($u, (string)$run['id']);
                        $note = "Queued RAG training for run {$res['run']['id']}. Apply it once completed.";
                    }
                } elseif ($op === 'add_check') {
                    $res = fine_tune_add_check($u, (string)($payload['run_id'] ?? ''), [
                        'question' => (string)($payload['question'] ?? ''),
                        'expected' => (string)($payload['expected'] ?? ''),
                    ]);
                    $note = 'Added RAG verification check (' . (!empty($res['check']['passed']) ? 'passed' : 'needs review') . ').';
                } elseif ($op === 'unpublish') {
                    fine_tune_unpublish($u, (string)$p['agent_id']);
                    $note = 'Unpublished active RAG corpus from ' . ($payload['agent_name'] ?? 'agent') . '.';
                } else {
                    api_fail(422, 'Unsupported RAG operation.');
                }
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

/** Allows manually editing a pending create or edit proposal directly from the Action Card. */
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
    if ($p['status'] !== 'pending' || !in_array($p['action_type'], ['create', 'edit'], true)) {
        api_fail(409, 'Only pending create or edit proposals can be edited here.');
    }
    $payload = is_string($p['payload']) ? json_decode($p['payload'], true) : $p['payload'];
    $targetKey = $p['action_type'] === 'create' ? 'config' : 'patch';
    $cfg = is_array($payload[$targetKey] ?? null) ? $payload[$targetKey] : [];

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
    if (array_key_exists('model', $body) && $body['model'] !== null && $body['model'] !== '') {
        $model = trim((string)$body['model']);
        if (!in_array($model, array_values(AF_MODELS), true)) {
            api_fail(422, "Unknown model '$model'.");
        }
        $enabledProviders = $GLOBALS['af_enabled_providers'] ?? null;
        if (is_array($enabledProviders) && !in_array(AF_MODEL_PROVIDER[$model], $enabledProviders, true)) {
            api_fail(422, "Model '$model' requires a connected provider (" . AF_MODEL_PROVIDER[$model] . ').');
        }
        $cfg['model'] = $model;
    }
    if (array_key_exists('allowed_users', $body)) {
        $rawUsers = $body['allowed_users'];
        if (is_string($rawUsers)) {
            $rawUsers = array_values(array_filter(array_map('trim', preg_split('/[\r\n,\s]+/', $rawUsers) ?: [])));
        }
        if (!is_array($rawUsers)) {
            api_fail(422, 'Allowed users must be numeric Telegram IDs.');
        }
        $cleanUsers = [];
        foreach (array_slice($rawUsers, 0, 50) as $uid) {
            $s = trim((string)$uid);
            if ($s === '') {
                continue;
            }
            if (!preg_match('/^\d{5,15}$/', $s)) {
                api_fail(422, "Invalid Telegram user ID: '$s' (expected 5–15 digits).");
            }
            $cleanUsers[$s] = $s;
        }
        $cfg['allowed_users'] = array_values($cleanUsers);
    }

    $payload[$targetKey] = $cfg;
    $title = $p['action_type'] === 'create'
        ? 'Create agent: ' . ($cfg['name'] ?? 'agent')
        : (string)$p['title'];
    $summary = (string)$p['summary'];
    if ($p['action_type'] === 'edit') {
        $fields = array_keys($cfg);
        if (!empty($payload['member_ids'])) {
            $fields[] = 'members';
        }
        $summary = 'Update ' . ($fields ? implode(', ', $fields) : 'agent') . ' on ' . ($payload['agent_name'] ?? 'agent') . '.';
    }
    $updated = q1(
        'UPDATE agentfather_proposals SET title=?, summary=?, payload=?::jsonb WHERE id=? AND tenant_id=? AND user_id=? RETURNING *',
        $title,
        $summary,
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
            'description' => "List what this account's Skills library offers: catalog and custom skills (by catalog_id) and built-in tools (set with features), with whether each runtime has the key it needs. Pass include_inactive=true to also inspect turned-off library items.",
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'include_inactive' => ['type' => 'boolean', 'description' => 'Include skills and tools currently turned off in the Skills library'],
                ],
            ],
        ],
        [
            'name' => 'list_knowledge',
            'description' => 'Inspect Knowledge Circles, shared documents, agent documents, shared memory counts, and sync status for this account.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        ],
        [
            'name' => 'propose_create_agent',
            'description' => 'Stage a validated proposal to create a new WhatsApp/Telegram AI agent. Write job, instructions, and prohibited_tasks in the user\'s exact language and dialect/register unless the user asks for another language. Explicitly authorize sharing uploaded RAG / Fine Tuning / Knowledge files while keeping specific safety/business red lines narrow. Never ask for or pass a Telegram bot token here; the confirmation Action Card provides an optional secure Telegram token field.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => '2-40 characters (letters, digits, spaces, - _ \')'],
                    'job' => ['type' => 'string', 'description' => 'Short 3-160 char role summary in the user\'s language/dialect'],
                    'instructions' => ['type' => 'string', 'description' => 'System instructions (5-4000 chars) in the user\'s language/dialect'],
                    'prohibited_tasks' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'runtime' => ['type' => 'string', 'enum' => ['hermes'], 'description' => 'Only hermes is allowed (openclaw is disabled to keep server memory low).'],
                    'model' => ['type' => 'string', 'description' => 'Model ID from list_connected_providers'],
                    'allowed_users' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Optional numeric Telegram user IDs (empty = anyone)'],
                    'skills' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'catalog_id' => ['type' => 'string', 'description' => 'Active skill id from list_skill_catalog'],
                                'id' => ['type' => 'string'],
                                'name' => ['type' => 'string'],
                                'description' => ['type' => 'string'],
                                'instructions' => ['type' => 'string'],
                                'enabled' => ['type' => 'boolean'],
                            ],
                        ],
                    ],
                    'features' => [
                        'type' => 'object',
                        'properties' => [
                            'memory' => ['type' => 'boolean'],
                            'web_search' => ['type' => 'boolean'],
                            'web_pages' => ['type' => 'boolean'],
                            'browser' => ['type' => 'boolean'],
                            'code' => ['type' => 'boolean'],
                            'files' => ['type' => 'boolean'],
                            'media' => ['type' => 'boolean'],
                            'voice' => ['type' => 'boolean'],
                            'scheduled_tasks' => ['type' => 'boolean'],
                            'reasoning' => ['type' => 'string', 'enum' => ['off', 'low', 'medium', 'high']],
                            'auto_escalate' => ['type' => 'boolean'],
                            'response_style' => ['type' => 'string', 'enum' => ['concise', 'balanced', 'detailed']],
                            'welcome_message' => ['type' => 'string'],
                        ],
                    ],
                    'for_members' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Managers only: emails of the team members this agent is for (one or more, from list_team). Omit to create it for the current user.'],
                ],
                'required' => ['name', 'job', 'instructions', 'runtime', 'model'],
            ],
        ],
        [
            'name' => 'propose_clone_agent',
            'description' => 'Clone an existing agent (instructions, red lines, skills, features, model) into a new staged create proposal with a new name.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'agent' => ['type' => 'string', 'description' => 'Source agent UUID or exact name'],
                    'name' => ['type' => 'string', 'description' => 'New agent name (2-40 chars)'],
                    'job' => ['type' => 'string', 'description' => 'Optional updated job description'],
                    'model' => ['type' => 'string', 'description' => 'Optional model override from list_connected_providers'],
                    'for_members' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Managers only: optional emails/IDs to assign the cloned agent to'],
                ],
                'required' => ['agent', 'name'],
            ],
        ],
        [
            'name' => 'propose_edit_agent',
            'description' => 'Atomically stage one proposal to edit an existing agent: config fields, skills, features, and/or team member assignments (single confirmation and single container redeploy).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'agent' => ['type' => 'string', 'description' => 'Agent UUID or name'],
                    'name' => ['type' => 'string'],
                    'job' => ['type' => 'string'],
                    'instructions' => ['type' => 'string', 'description' => '5-4000 characters'],
                    'prohibited_tasks' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'runtime' => ['type' => 'string', 'enum' => ['hermes'], 'description' => 'Only hermes is allowed (openclaw is disabled to keep server memory low).'],
                    'model' => ['type' => 'string'],
                    'allowed_users' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'skills' => [
                        'type' => 'array',
                        'description' => 'Optional complete replacement list of skills (supports catalog_id or full {id, name, description, instructions, enabled})',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'catalog_id' => ['type' => 'string'],
                                'id' => ['type' => 'string'],
                                'name' => ['type' => 'string'],
                                'description' => ['type' => 'string'],
                                'instructions' => ['type' => 'string'],
                                'enabled' => ['type' => 'boolean'],
                            ],
                        ],
                    ],
                    'features' => [
                        'type' => 'object',
                        'description' => 'Optional feature/tool updates merged into current agent features',
                        'properties' => [
                            'memory' => ['type' => 'boolean'],
                            'web_search' => ['type' => 'boolean'],
                            'web_pages' => ['type' => 'boolean'],
                            'browser' => ['type' => 'boolean'],
                            'code' => ['type' => 'boolean'],
                            'files' => ['type' => 'boolean'],
                            'media' => ['type' => 'boolean'],
                            'voice' => ['type' => 'boolean'],
                            'scheduled_tasks' => ['type' => 'boolean'],
                            'reasoning' => ['type' => 'string', 'enum' => ['off', 'low', 'medium', 'high']],
                            'auto_escalate' => ['type' => 'boolean'],
                            'response_style' => ['type' => 'string', 'enum' => ['concise', 'balanced', 'detailed']],
                            'welcome_message' => ['type' => 'string'],
                        ],
                    ],
                    'for_members' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Managers only: emails or UUIDs of team members assigned to this agent'],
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
                    'skill' => [
                        'type' => 'object',
                        'description' => 'Custom skill definition',
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'name' => ['type' => 'string'],
                            'description' => ['type' => 'string'],
                            'instructions' => ['type' => 'string'],
                            'enabled' => ['type' => 'boolean'],
                        ],
                    ],
                    'skills' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'id' => ['type' => 'string'],
                                'name' => ['type' => 'string'],
                                'description' => ['type' => 'string'],
                                'instructions' => ['type' => 'string'],
                                'enabled' => ['type' => 'boolean'],
                            ],
                        ],
                    ],
                ],
                'required' => ['agent', 'operation'],
            ],
        ],
        [
            'name' => 'propose_manage_features',
            'description' => 'Stage a proposal to toggle or configure built-in runtime tools (memory, web_search, web_pages, browser, code, files, media, voice, scheduled_tasks) and behavior options (reasoning, auto_escalate, response_style, welcome_message).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'agent' => ['type' => 'string', 'description' => 'Agent UUID or name'],
                    'features' => [
                        'type' => 'object',
                        'properties' => [
                            'memory' => ['type' => 'boolean'],
                            'web_search' => ['type' => 'boolean'],
                            'web_pages' => ['type' => 'boolean'],
                            'browser' => ['type' => 'boolean'],
                            'code' => ['type' => 'boolean'],
                            'files' => ['type' => 'boolean'],
                            'media' => ['type' => 'boolean'],
                            'voice' => ['type' => 'boolean'],
                            'scheduled_tasks' => ['type' => 'boolean'],
                            'reasoning' => ['type' => 'string', 'enum' => ['off', 'low', 'medium', 'high']],
                            'auto_escalate' => ['type' => 'boolean'],
                            'response_style' => ['type' => 'string', 'enum' => ['concise', 'balanced', 'detailed']],
                            'welcome_message' => ['type' => 'string'],
                        ],
                    ],
                ],
                'required' => ['agent', 'features'],
            ],
        ],
        [
            'name' => 'propose_update_company',
            'description' => 'Managers only: stage a proposal to update the company profile (name, domain, description) and optionally redeploy running agents with it.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string'],
                    'domain' => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                    'apply_to_agents' => ['type' => 'boolean', 'description' => 'True to queue redeploy for running agents after saving'],
                ],
            ],
        ],
        [
            'name' => 'propose_assign_agent_members',
            'description' => 'Managers only: stage a proposal to assign an existing agent to one or more team members (emails or user IDs from list_team).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'agent' => ['type' => 'string', 'description' => 'Agent UUID or exact name'],
                    'members' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Team member emails or UUIDs'],
                ],
                'required' => ['agent', 'members'],
            ],
        ],
        [
            'name' => 'propose_save_custom_skill',
            'description' => 'Managers only: create or update a reusable custom skill in the account Skills library.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string', 'description' => 'Existing custom skill ID when updating'],
                    'name' => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                    'instructions' => ['type' => 'string', 'description' => 'Markdown skill instructions'],
                ],
                'required' => ['name', 'instructions'],
            ],
        ],
        [
            'name' => 'propose_delete_custom_skill',
            'description' => 'Managers only: remove a custom skill from the account Skills library.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'string', 'description' => 'Custom skill ID']],
                'required' => ['id'],
            ],
        ],
        [
            'name' => 'propose_toggle_library_item',
            'description' => 'Managers only: turn a catalog/custom skill or built-in tool (e.g. tool:browser, tool:code, tool:web-pages) on or off in the account Skills library.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string', 'description' => 'Skill ID or tool:<id>'],
                    'enabled' => ['type' => 'boolean'],
                ],
                'required' => ['id', 'enabled'],
            ],
        ],
        [
            'name' => 'propose_save_knowledge_circle',
            'description' => 'Managers only: create or update a knowledge circle grouping agents to share docs and optional live shared memory.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'circle_id' => ['type' => 'string', 'description' => 'Existing circle UUID to update (omit to create)'],
                    'name' => ['type' => 'string', 'description' => 'Circle name (2-40 chars)'],
                    'color' => ['type' => 'string', 'description' => 'Optional visual tag'],
                    'agents' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Agent UUIDs or exact names'],
                    'pool' => ['type' => 'boolean'],
                    'memory' => ['type' => 'boolean'],
                    'memory_personal' => ['type' => 'boolean'],
                    'live' => ['type' => 'boolean'],
                ],
                'required' => ['name'],
            ],
        ],
        [
            'name' => 'propose_delete_knowledge_circle',
            'description' => 'Managers only: delete a knowledge circle and its shared facts/docs.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['circle_id' => ['type' => 'string']],
                'required' => ['circle_id'],
            ],
        ],
        [
            'name' => 'propose_add_knowledge_note',
            'description' => 'Attach a Markdown knowledge note to either a specific agent OR a knowledge circle (managers only for circles).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'agent' => ['type' => 'string', 'description' => 'Target agent UUID or exact name (omit if circle_id is set)'],
                    'circle_id' => ['type' => 'string', 'description' => 'Target circle UUID (omit if agent is set)'],
                    'title' => ['type' => 'string', 'description' => 'Document title'],
                    'content' => ['type' => 'string', 'description' => 'Markdown knowledge note body'],
                ],
                'required' => ['title', 'content'],
            ],
        ],
        [
            'name' => 'propose_delete_knowledge_doc',
            'description' => 'Remove a knowledge document by doc_id (managers only for circle docs).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['doc_id' => ['type' => 'string']],
                'required' => ['doc_id'],
            ],
        ],
        [
            'name' => 'propose_add_shared_memory',
            'description' => 'Managers only: add a persistent shared memory fact to a knowledge circle.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'circle_id' => ['type' => 'string'],
                    'fact' => ['type' => 'string'],
                ],
                'required' => ['circle_id', 'fact'],
            ],
        ],
        [
            'name' => 'propose_forget_shared_memory',
            'description' => 'Managers only: forget/remove a shared memory fact by memory_id.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['memory_id' => ['type' => 'string']],
                'required' => ['memory_id'],
            ],
        ],
        [
            'name' => 'propose_sync_knowledge',
            'description' => 'Trigger an immediate knowledge sync across agents so updated circle docs/facts take effect.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        ],
        [
            'name' => 'propose_add_rag_note',
            'description' => 'Create a draft Fine Tuning / RAG run (or append to an existing draft run_id) with a Markdown knowledge note for an agent.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'agent' => ['type' => 'string', 'description' => 'Agent UUID or exact name'],
                    'run_id' => ['type' => 'string', 'description' => 'Optional existing draft run UUID'],
                    'title' => ['type' => 'string'],
                    'content' => ['type' => 'string'],
                    'note' => ['type' => 'string', 'description' => 'Optional short description for a new run'],
                ],
                'required' => ['agent', 'title', 'content'],
            ],
        ],
        [
            'name' => 'propose_train_and_apply_rag',
            'description' => 'Start training on a draft/failed RAG run, or apply/publish a completed RAG run live to its agent.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['run_id' => ['type' => 'string']],
                'required' => ['run_id'],
            ],
        ],
        [
            'name' => 'propose_add_rag_check',
            'description' => 'Add a custom Q&A verification check to a Fine Tuning / RAG run.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'run_id' => ['type' => 'string'],
                    'question' => ['type' => 'string'],
                    'expected' => ['type' => 'string'],
                ],
                'required' => ['run_id', 'question', 'expected'],
            ],
        ],
        [
            'name' => 'propose_unpublish_rag',
            'description' => 'Unpublish active Fine Tuning / RAG corpus from an agent (preserving past runs).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['agent' => ['type' => 'string', 'description' => 'Agent UUID or exact name']],
                'required' => ['agent'],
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
            'description' => 'MANDATORY UI QUESTION TOOL whenever you need clarification before creating/editing an agent: shows 1-3 crisp questions with clickable options in the UI dock above the input. NEVER write numbered questions, plain-text option lists, or "(recommended)" text bullets in chat prose instead of calling this tool. Keep labels 2-5 words and descriptions <= 12 words in the user\'s exact language/dialect, with the best recommended choice first. Skip questioning and call propose_* directly when the request is already clear.',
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
    $afterMsgIndex = null;
    try {
        $lenRow = q1(
            "SELECT jsonb_array_length(COALESCE(messages, '[]'::jsonb)) AS n FROM agentfather_chats WHERE id=? AND tenant_id=?",
            $ctx['chat_id'],
            $ctx['tenant_id']
        );
        if (is_array($lenRow) && isset($lenRow['n']) && is_numeric($lenRow['n'])) {
            $afterMsgIndex = (int)$lenRow['n'];
        }
    } catch (Throwable) {
        $afterMsgIndex = null;
    }
    q(
        'INSERT INTO agentfather_proposals(id, chat_id, tenant_id, user_id, agent_id, action_type, title, summary, payload, after_msg_index) VALUES (?,?,?,?,?,?,?,?,?::jsonb,?)',
        $pid,
        $ctx['chat_id'],
        $ctx['tenant_id'],
        $ctx['user_id'],
        $agentId,
        $actionType,
        $title,
        $summary,
        json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        $afterMsgIndex
    );
    return [
        'status' => 'pending_confirmation',
        'proposal_id' => $pid,
        'action_type' => $actionType,
        'title' => $title,
        'summary' => $summary,
        'after_msg_index' => $afterMsgIndex,
        'note' => 'Action Card created for the owner. Summarize the proposal and ask them to click Approve & Apply.',
    ];
}

function validate_pending_questions(mixed $raw): array
{
    if (!is_array($raw) || count($raw) < 1) {
        api_fail(422, 'questions must be a list of 1 to 3 questions.');
    }
    // Clamp minor overflow cleanly instead of rejecting and falling back to plain-text chat questions.
    if (count($raw) > 3) {
        $raw = array_slice(array_values($raw), 0, 3);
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
        if (!is_array($opts) || count($opts) < 2) {
            api_fail(422, 'Each question must have 2 to 5 options.');
        }
        if (count($opts) > 5) {
            $opts = array_slice(array_values($opts), 0, 5);
        }
        $cleanOpts = [];
        $hasRec = false;
        foreach ($opts as $opt) {
            if (is_string($opt)) {
                $opt = ['label' => $opt, 'description' => '', 'recommended' => false];
            } elseif (!is_array($opt)) {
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

/** Resolves connected model providers lazily (only for MCP tools that inspect or validate models/skills). */
function af_enabled_providers(): array
{
    $existing = $GLOBALS['af_enabled_providers'] ?? null;
    if (is_array($existing)) {
        return $existing;
    }
    if (!function_exists('enabled_providers')) {
        return [];
    }
    $resolved = enabled_providers();
    $GLOBALS['af_enabled_providers'] = $resolved;
    return $resolved;
}

/** Normalizes `skills` arguments in propose_create_agent / propose_edit_agent (supports catalog_id, id, string slugs, or full custom objects). */
function af_normalize_mcp_skills(mixed $rawSkills, string $tenantId): array
{
    if (!is_array($rawSkills)) {
        api_fail(422, 'skills must be an array.');
    }
    $skills = [];
    foreach ($rawSkills as $skItem) {
        if (is_string($skItem)) {
            $cid = trim($skItem);
            if ($cid !== '') {
                $skills = apply_skill_operation($skills, 'add', ['catalog_id' => $cid], $tenantId);
            }
            continue;
        }
        if (!is_array($skItem)) {
            api_fail(422, 'Each skill must be an object.');
        }
        if (!empty($skItem['catalog_id']) && empty($skItem['instructions'])) {
            $skills = apply_skill_operation($skills, 'add', [
                'catalog_id' => (string)$skItem['catalog_id'],
                'enabled' => $skItem['enabled'] ?? true,
            ], $tenantId);
        } elseif (empty($skItem['catalog_id']) && empty($skItem['instructions']) && !empty($skItem['id'])) {
            $skills = apply_skill_operation($skills, 'add', [
                'catalog_id' => (string)$skItem['id'],
                'enabled' => $skItem['enabled'] ?? true,
            ], $tenantId);
        } else {
            $skills = apply_skill_operation($skills, 'add', $skItem, $tenantId);
        }
    }
    return $skills;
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
                // Keep list_agents compact (omit multi-KB skill instructions; get_agent returns full details).
                'skills' => array_map(fn($sk) => [
                    'id' => (string)($sk['id'] ?? ''),
                    'name' => (string)($sk['name'] ?? ''),
                    'enabled' => (bool)($sk['enabled'] ?? true),
                ], decode_agent_skills($a)),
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
            $enabledProviders = af_enabled_providers();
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
            $enabledProviders = af_enabled_providers();
            $includeInactive = ($args['include_inactive'] ?? false) === true;
            $lib = account_skill_library($u['tenant_id'], $enabledProviders);
            if ($includeInactive) {
                $skillsOut = array_values(array_map(fn($sk) => [
                    'id' => $sk['id'],
                    'name' => $sk['name'],
                    'description' => $sk['description'],
                    'source' => $sk['source'],
                    'active' => (bool)($sk['active'] ?? true),
                ], $lib['skills'] ?? []));
                $toolsOut = array_values(array_map(fn($t) => [
                    'id' => 'tool:' . $t['id'],
                    'feature' => $t['feature'],
                    'name' => $t['name'],
                    'description' => $t['description'],
                    'active' => (bool)($t['active'] ?? false),
                    'ready_for' => array_keys(array_filter($t['ready'])),
                    'needs' => $t['how'],
                    'risk' => $t['risk'],
                ], $lib['tools'] ?? []));
                return [
                    'skills' => $skillsOut,
                    'tools' => $toolsOut,
                    'note' => 'Includes inactive skills and tools. Managers can enable/disable them with propose_toggle_library_item before attaching them to agents.',
                    'features' => feature_catalog(),
                ];
            }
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

        case 'list_knowledge':
            return knowledge_overview($u);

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
            $enabledProviders = af_enabled_providers();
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
            $skills = af_normalize_mcp_skills($args['skills'] ?? [], $u['tenant_id']);
            [$cleanFeatures, $ftErr] = validate_features($args['features'] ?? []);
            if ($cleanFeatures === null) {
                api_fail(422, $ftErr ?? 'Invalid features');
            }
            assert_tools_allowed($u['tenant_id'], $cleanFeatures);
            // A manager may create the agent for one or more members of the company (it appears in their lists).
            $memberIds = resolve_agent_members($u, $args['for_members'] ?? (string)($args['for_member'] ?? ''));
            $forEmails = $memberIds === [$u['id']] ? [] : array_map(fn($id) => team_member($u, $id)['email'] ?? $id, $memberIds);
            $summary = "Create {$validCfg['name']} ({$validCfg['runtime']} · {$validCfg['model']}) on WhatsApp (or Telegram if you add a bot token below)"
                . ($skills ? ' with ' . count($skills) . ' skill(s)' : '')
                . ($forEmails ? ' for ' . implode(', ', $forEmails) : '') . '.';
            return mcp_create_proposal($ctx, null, 'create', "Create agent: {$validCfg['name']}", $summary, [
                'config' => $validCfg,
                'skills' => $skills,
                'features' => (object)$cleanFeatures,
                'member_ids' => $memberIds,
            ]);

        case 'propose_clone_agent':
            $enabledProviders = af_enabled_providers();
            $src = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            $newName = trim((string)($args['name'] ?? ''));
            $cloneModel = trim((string)($args['model'] ?? $src['model']));
            $cfgInput = [
                'name' => $newName,
                'job' => trim((string)($args['job'] ?? $src['job'])),
                'instructions' => (string)$src['instructions'],
                'prohibited_tasks' => json_decode((string)$src['prohibited_tasks'], true) ?: [],
                'channel_type' => 'whatsapp',
                'runtime' => 'hermes',
                'model' => $cloneModel,
                'allowed_users' => json_decode((string)$src['allowed_users'], true) ?: [],
            ];
            [$validCfg, $cfgErr] = validate_config($cfgInput);
            if (!$validCfg) {
                api_fail(422, $cfgErr ?? 'Invalid clone configuration');
            }
            if (!in_array(AF_MODEL_PROVIDER[$validCfg['model']], $enabledProviders, true)) {
                api_fail(422, "Model '{$validCfg['model']}' requires a connected provider (" . AF_MODEL_PROVIDER[$validCfg['model']] . ').');
            }
            $cloneSkills = decode_agent_skills($src);
            $cloneFeatures = decode_agent_features($src);
            assert_tools_allowed($u['tenant_id'], $cloneFeatures);
            $memberIds = resolve_agent_members($u, $args['for_members'] ?? '');
            $forEmails = $memberIds === [$u['id']] ? [] : array_map(fn($id) => team_member($u, $id)['email'] ?? $id, $memberIds);
            $summary = "Clone {$src['name']} as {$validCfg['name']} ({$validCfg['model']})"
                . ($cloneSkills ? ' with ' . count($cloneSkills) . ' skill(s)' : '')
                . ($forEmails ? ' for ' . implode(', ', $forEmails) : '') . '.';
            return mcp_create_proposal($ctx, null, 'create', "Create agent: {$validCfg['name']}", $summary, [
                'config' => $validCfg,
                'skills' => $cloneSkills,
                'features' => (object)$cloneFeatures,
                'member_ids' => $memberIds,
                'cloned_from' => $src['id'],
            ]);

        case 'propose_edit_agent':
            $a = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            $patch = [];
            foreach (['name', 'job', 'instructions', 'prohibited_tasks', 'runtime', 'model', 'allowed_users'] as $k) {
                if (array_key_exists($k, $args)) {
                    $patch[$k] = $k === 'allowed_users' ? array_values(array_map('strval', (array)$args[$k])) : $args[$k];
                }
            }
            $memberIds = null;
            $forEmails = [];
            if (array_key_exists('for_members', $args)) {
                require_manager($u, 'assign agents');
                $rawRefs = is_array($args['for_members']) ? $args['for_members'] : [];
                if (count($rawRefs) > TEAM_MAX_MEMBERS) {
                    api_fail(422, 'Too many team members.');
                }
                $memberIds = [];
                foreach ($rawRefs as $ref) {
                    $mem = team_member($u, trim((string)$ref)) ?? api_fail(404, 'Team member not found: ' . (string)$ref);
                    $memberIds[$mem['id']] = $mem['id'];
                    $forEmails[$mem['id']] = $mem['email'];
                }
                $memberIds = array_values($memberIds);
                $forEmails = array_values($forEmails);
            }
            if (array_key_exists('skills', $args)) {
                $patch['skills'] = af_normalize_mcp_skills($args['skills'], $u['tenant_id']);
            }
            if (array_key_exists('features', $args)) {
                if (!is_array($args['features'])) {
                    api_fail(422, 'features must be an object.');
                }
                $curFeatures = decode_agent_features($a);
                $mergedFeatures = array_merge($curFeatures, $args['features']);
                if (array_key_exists('welcome_message', $mergedFeatures) && trim((string)$mergedFeatures['welcome_message']) === '') {
                    unset($mergedFeatures['welcome_message']);
                }
                [$cleanFeatures, $ftErr] = validate_features($mergedFeatures);
                if ($cleanFeatures === null) {
                    api_fail(422, $ftErr ?? 'Invalid features');
                }
                assert_tools_allowed($u['tenant_id'], $cleanFeatures, $curFeatures);
                $patch['features'] = (object)$cleanFeatures;
            }
            if ($patch === [] && $memberIds === null) {
                api_fail(422, 'Provide at least one field, skill, feature, or member assignment to update.');
            }
            if (array_key_exists('runtime', $patch)) {
                $editRuntime = strtolower(trim((string)$patch['runtime']));
                if ($editRuntime !== 'hermes') {
                    api_fail(422, "Only the 'hermes' runtime is allowed in Agent Father. OpenClaw is disabled to keep server memory low.");
                }
                $patch['runtime'] = 'hermes';
            }
            if ($patch !== []) {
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
                if (array_key_exists('model', $patch) && !in_array(AF_MODEL_PROVIDER[$validCfg['model']], af_enabled_providers(), true)) {
                    api_fail(422, "Model '{$validCfg['model']}' requires a connected provider.");
                }
            }
            $summaryFields = array_keys($patch);
            if ($memberIds !== null) {
                $summaryFields[] = 'members';
            }
            $payload = [
                'agent_name' => $a['name'],
                'patch' => $patch,
            ];
            if ($memberIds !== null) {
                $payload['member_ids'] = $memberIds;
                $payload['member_emails'] = $forEmails;
            }
            $summary = "Update " . implode(', ', $summaryFields) . " on {$a['name']}"
                . ($patch !== [] && in_array($a['state'], ['active', 'unhealthy'], true) ? ' and redeploy container.' : '.');
            return mcp_create_proposal($ctx, $a['id'], 'edit', "Edit agent: {$a['name']}", $summary, $payload);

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

        case 'propose_update_company':
            require_manager($u, 'update the company profile');
            $cur = company_profile($u['tenant_id']) ?? ['name' => '', 'domain' => '', 'description' => ''];
            $merged = [
                'name' => array_key_exists('name', $args) ? (string)$args['name'] : $cur['name'],
                'domain' => array_key_exists('domain', $args) ? (string)$args['domain'] : $cur['domain'],
                'description' => array_key_exists('description', $args) ? (string)$args['description'] : $cur['description'],
            ];
            [$validComp, $compErr] = validate_company($merged);
            if ($validComp === null) {
                api_fail(422, $compErr ?? 'Invalid company profile.');
            }
            $applyToAgents = ($args['apply_to_agents'] ?? false) === true;
            $summary = "Update company profile to \"{$validComp['name']}\" ({$validComp['domain']})"
                . ($applyToAgents ? ' and redeploy running agents.' : '.');
            return mcp_create_proposal($ctx, null, 'company', "Update company: {$validComp['name']}", $summary, [
                'company' => $validComp,
                'apply_to_agents' => $applyToAgents,
            ]);

        case 'propose_assign_agent_members':
            require_manager($u, 'assign agents');
            $a = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            $refs = is_array($args['members'] ?? null) ? $args['members'] : [];
            if (count($refs) > TEAM_MAX_MEMBERS) {
                api_fail(422, 'Too many team members.');
            }
            $memberIds = [];
            $emails = [];
            foreach ($refs as $ref) {
                $mem = team_member($u, trim((string)$ref)) ?? api_fail(404, 'Team member not found: ' . (string)$ref);
                $memberIds[$mem['id']] = $mem['id'];
                $emails[$mem['id']] = $mem['email'];
            }
            $memberIds = array_values($memberIds);
            $emails = array_values($emails);
            $summary = "Assign {$a['name']} to " . ($emails ? implode(', ', $emails) : 'nobody (managers only)') . '.';
            return mcp_create_proposal($ctx, $a['id'], 'members', "Assign members: {$a['name']}", $summary, [
                'agent_name' => $a['name'],
                'member_ids' => $memberIds,
                'member_emails' => $emails,
            ]);

        case 'propose_save_custom_skill':
            require_manager($u, 'manage the skills library');
            $skillId = isset($args['id']) && trim((string)$args['id']) !== '' ? trim((string)$args['id']) : null;
            $skillName = trim((string)($args['name'] ?? ''));
            $skillDesc = trim((string)($args['description'] ?? ''));
            $skillInst = trim((string)($args['instructions'] ?? ''));
            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($skillName)) ?? '', '-');
            $checkId = $skillId ?? substr('my-' . ($slug !== '' ? $slug : 'skill'), 0, 50);
            [$clean, $err] = validate_skills([[
                'id' => $checkId, 'name' => $skillName, 'description' => $skillDesc, 'instructions' => $skillInst, 'enabled' => true,
            ]]);
            if ($clean === null) {
                api_fail(422, $err ?? 'Invalid skill.');
            }
            $verb = $skillId !== null ? 'Update' : 'Create';
            return mcp_create_proposal($ctx, null, 'skill_library', "$verb custom skill: {$clean[0]['name']}", "$verb reusable custom skill \"{$clean[0]['name']}\" in the account Skills library.", [
                'op' => 'save_custom',
                'skill_id' => $skillId,
                'skill' => ['name' => $clean[0]['name'], 'description' => $clean[0]['description'], 'instructions' => $clean[0]['instructions']],
            ]);

        case 'propose_delete_custom_skill':
            require_manager($u, 'manage the skills library');
            $skillId = trim((string)($args['id'] ?? ''));
            if ($skillId === '' || !q1('SELECT 1 FROM account_custom_skills WHERE tenant_id=? AND id=?', $u['tenant_id'], $skillId)) {
                api_fail(404, 'Custom skill not found.');
            }
            return mcp_create_proposal($ctx, null, 'skill_library', "Delete custom skill: $skillId", "Remove custom skill '$skillId' from the account Skills library (agents keep existing copies).", [
                'op' => 'delete_custom',
                'skill_id' => $skillId,
            ]);

        case 'propose_toggle_library_item':
            require_manager($u, 'manage the skills library');
            $itemId = trim((string)($args['id'] ?? ''));
            if (!is_bool($args['enabled'] ?? null)) {
                api_fail(422, 'enabled must be boolean.');
            }
            $enabled = (bool)$args['enabled'];
            $itemName = $itemId;
            $risk = null;
            if (str_starts_with($itemId, 'tool:')) {
                $tid = substr($itemId, 5);
                $toolRow = null;
                foreach (tool_catalog() as $t) {
                    if ($t['id'] === $tid) {
                        $toolRow = $t;
                        break;
                    }
                }
                if ($toolRow === null) {
                    api_fail(404, "Unknown tool: $itemId");
                }
                $itemName = $toolRow['name'];
                $risk = $enabled ? $toolRow['risk'] : null;
            } else {
                $sk = find_library_skill($u['tenant_id'], $itemId);
                if ($sk === null) {
                    api_fail(404, "Unknown skill: $itemId");
                }
                $itemName = $sk['name'];
            }
            $verb = $enabled ? 'Enable' : 'Disable';
            $summary = "$verb \"$itemName\" in the account Skills library." . ($risk ? " Risk: $risk" : '');
            return mcp_create_proposal($ctx, null, 'skill_library', "$verb library item: $itemName", $summary, [
                'op' => 'toggle_item',
                'item_id' => $itemId,
                'item_name' => $itemName,
                'enabled' => $enabled,
                'risk' => $risk,
            ]);

        case 'propose_save_knowledge_circle':
            require_manager($u, 'manage knowledge circles');
            $circleId = isset($args['circle_id']) && trim((string)$args['circle_id']) !== '' ? trim((string)$args['circle_id']) : null;
            if ($circleId !== null) {
                knowledge_circle_row($u, $circleId);
            }
            $fields = knowledge_circle_fields($args, $circleId !== null);
            $agentIds = null;
            $agentNames = [];
            if (array_key_exists('agents', $args)) {
                if (!is_array($args['agents'])) {
                    api_fail(422, 'agents must be a list of agent names or UUIDs.');
                }
                $agentIds = [];
                foreach ($args['agents'] as $ref) {
                    $resolved = mcp_resolve_agent((string)$ref, $u);
                    $agentIds[$resolved['id']] = $resolved['id'];
                    $agentNames[$resolved['id']] = $resolved['name'];
                }
                $agentIds = array_values($agentIds);
                $agentNames = array_values($agentNames);
                $fields['agents'] = $agentIds;
            }
            $op = $circleId !== null ? 'update' : 'create';
            $label = $fields['name'] ?? ($circleId ?? 'circle');
            $verb = $op === 'create' ? 'Create' : 'Update';
            $summary = "$verb knowledge circle \"$label\"" . ($agentNames ? ' with ' . implode(', ', $agentNames) : '') . '.';
            return mcp_create_proposal($ctx, null, 'circle', "$verb circle: $label", $summary, [
                'op' => $op,
                'circle_id' => $circleId,
                'circle' => $fields,
                'agent_names' => $agentNames,
            ]);

        case 'propose_delete_knowledge_circle':
            require_manager($u, 'delete knowledge circles');
            $circleId = trim((string)($args['circle_id'] ?? ''));
            $c = knowledge_circle_row($u, $circleId);
            return mcp_create_proposal($ctx, null, 'circle', "Delete circle: {$c['name']}", "Delete knowledge circle \"{$c['name']}\" and its shared docs/facts.", [
                'op' => 'delete',
                'circle_id' => $c['id'],
                'circle_name' => $c['name'],
            ]);

        case 'propose_add_knowledge_note':
            $title = trim((string)($args['title'] ?? ''));
            $content = trim((string)($args['content'] ?? ''));
            if (mb_strlen($title) < 2 || mb_strlen($title) > 120) {
                api_fail(422, 'Note title must be 2–120 characters.');
            }
            if ($content === '' || mb_strlen($content) > 50000) {
                api_fail(422, 'Note content must be 1–50,000 characters.');
            }
            $hasAgent = isset($args['agent']) && trim((string)$args['agent']) !== '';
            $hasCircle = isset($args['circle_id']) && trim((string)$args['circle_id']) !== '';
            if ($hasAgent === $hasCircle) {
                api_fail(422, 'Specify either agent or circle_id (not both).');
            }
            $targetAgentId = null;
            $targetCircleId = null;
            $targetLabel = '';
            if ($hasAgent) {
                $a = mcp_resolve_agent((string)$args['agent'], $u);
                $targetAgentId = $a['id'];
                $targetLabel = "agent {$a['name']}";
            } else {
                require_manager($u, 'add files to a knowledge circle');
                $c = knowledge_circle_row($u, trim((string)$args['circle_id']));
                $targetCircleId = $c['id'];
                $targetLabel = "circle \"{$c['name']}\"";
            }
            return mcp_create_proposal($ctx, $targetAgentId, 'knowledge', "Add knowledge: $title", "Add Markdown note \"$title\" (" . mb_strlen($content) . " chars) to $targetLabel.", [
                'op' => 'add_note',
                'agent_id' => $targetAgentId,
                'circle_id' => $targetCircleId,
                'target_label' => $targetLabel,
                'title' => $title,
                'filename' => (preg_replace('/[^a-z0-9\-]+/i', '-', strtolower($title)) ?: 'note') . '.md',
                'content' => redact($content),
            ]);

        case 'propose_delete_knowledge_doc':
            $docId = trim((string)($args['doc_id'] ?? ''));
            $d = knowledge_doc_row($u, $docId);
            if (!empty($d['circle_id'])) {
                require_manager($u, 'remove files from a knowledge circle');
            }
            return mcp_create_proposal($ctx, $d['agent_id'] ?? null, 'knowledge', "Remove doc: {$d['title']}", "Remove knowledge document \"{$d['title']}\" from Knowledge storage.", [
                'op' => 'delete_doc',
                'doc_id' => $d['id'],
                'doc_title' => $d['title'],
            ]);

        case 'propose_add_shared_memory':
            require_manager($u, "change a circle's shared memory");
            $circleId = trim((string)($args['circle_id'] ?? ''));
            $c = knowledge_circle_row($u, $circleId);
            $fact = trim(preg_replace('/\s+/u', ' ', (string)($args['fact'] ?? '')) ?? '');
            if (mb_strlen($fact) < 3 || mb_strlen($fact) > KNOWLEDGE_MEMORY_FACT_MAX) {
                api_fail(422, 'Write a fact (3 to ' . KNOWLEDGE_MEMORY_FACT_MAX . ' characters).');
            }
            return mcp_create_proposal($ctx, null, 'memory', "Add shared memory: {$c['name']}", "Save fact to circle \"{$c['name']}\": " . mb_substr($fact, 0, 120), [
                'op' => 'add',
                'circle_id' => $c['id'],
                'circle_name' => $c['name'],
                'fact' => redact($fact),
            ]);

        case 'propose_forget_shared_memory':
            require_manager($u, "change a circle's shared memory");
            $memId = trim((string)($args['memory_id'] ?? ''));
            $mem = is_uuid($memId) ? q1('SELECT * FROM knowledge_memories WHERE id=? AND tenant_id=?', $memId, $u['tenant_id']) : null;
            if (!$mem) {
                api_fail(404, 'Shared memory fact not found.');
            }
            return mcp_create_proposal($ctx, null, 'memory', 'Forget shared memory', 'Remove shared memory fact: ' . mb_substr((string)$mem['fact'], 0, 120), [
                'op' => 'forget',
                'memory_id' => $mem['id'],
                'fact' => (string)$mem['fact'],
            ]);

        case 'propose_sync_knowledge':
            return mcp_create_proposal($ctx, null, 'knowledge', 'Sync knowledge across agents', 'Queue knowledge sync so updated documents and shared memory facts take effect on all agents.', [
                'op' => 'sync',
            ]);

        case 'propose_add_rag_note':
            $a = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            $title = trim((string)($args['title'] ?? ''));
            $content = trim((string)($args['content'] ?? ''));
            $runId = isset($args['run_id']) && trim((string)$args['run_id']) !== '' ? trim((string)$args['run_id']) : null;
            if ($runId !== null) {
                fine_tune_run_row($u, $runId);
            }
            if (mb_strlen($title) < 2 || mb_strlen($title) > 120) {
                api_fail(422, 'Note title must be 2–120 characters.');
            }
            if ($content === '' || mb_strlen($content) > 50000) {
                api_fail(422, 'RAG note content must be 1–50,000 characters.');
            }
            $summary = $runId !== null
                ? "Add RAG note \"$title\" to draft run $runId for {$a['name']}."
                : "Create draft RAG training run for {$a['name']} with note \"$title\".";
            return mcp_create_proposal($ctx, $a['id'], 'rag', "Add RAG note: {$a['name']}", $summary, [
                'op' => 'add_note',
                'agent_name' => $a['name'],
                'run_id' => $runId,
                'title' => $title,
                'filename' => (preg_replace('/[^a-z0-9\-]+/i', '-', strtolower($title)) ?: 'note') . '.md',
                'content' => redact($content),
                'note' => trim((string)($args['note'] ?? '')),
            ]);

        case 'propose_train_and_apply_rag':
            $runId = trim((string)($args['run_id'] ?? ''));
            $run = fine_tune_run_row($u, $runId);
            $isCompleted = $run['status'] === 'completed';
            $action = $isCompleted ? 'Apply RAG run' : 'Start RAG training';
            $summary = $isCompleted
                ? "Publish completed RAG run $runId live to its agent."
                : "Queue training on RAG run $runId (you can apply it once verification finishes).";
            return mcp_create_proposal($ctx, $run['agent_id'], 'rag', "$action: " . substr($runId, 0, 8), $summary, [
                'op' => 'train_or_apply',
                'run_id' => $run['id'],
                'status' => $run['status'],
            ]);

        case 'propose_add_rag_check':
            $runId = trim((string)($args['run_id'] ?? ''));
            $run = fine_tune_run_row($u, $runId);
            $question = trim((string)($args['question'] ?? ''));
            $expected = trim((string)($args['expected'] ?? ''));
            if (mb_strlen($question) < 3 || mb_strlen($question) > 500) {
                api_fail(422, 'Question must be 3–500 characters.');
            }
            if (mb_strlen($expected) < 2 || mb_strlen($expected) > 500) {
                api_fail(422, 'Expected answer/keywords must be 2–500 characters.');
            }
            return mcp_create_proposal($ctx, $run['agent_id'], 'rag', 'Add RAG check', "Add Q&A check to run " . substr($runId, 0, 8) . ": $question", [
                'op' => 'add_check',
                'run_id' => $run['id'],
                'question' => $question,
                'expected' => $expected,
            ]);

        case 'propose_unpublish_rag':
            $a = mcp_resolve_agent((string)($args['agent'] ?? ''), $u);
            return mcp_create_proposal($ctx, $a['id'], 'rag', "Unpublish RAG: {$a['name']}", "Remove active Fine Tuning / RAG corpus from {$a['name']} (past runs are preserved).", [
                'op' => 'unpublish',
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
