<?php
declare(strict_types=1);

/**
 * Agent-Board: MCP-Endpunkt.
 *
 * Nur POST. JSON-RPC 2.0. Beantwortet:
 *   Fassung 2026-07-28: server/discover, tools/list, tools/call
 *   Fassung 2025-06-18: initialize, notifications/initialized, ping, tools/list, tools/call
 * Die Werkzeuge liegen in tools.php.
 */

const BOARD_MODERN_VERSION = '2026-07-28';
const BOARD_LEGACY_VERSION = '2025-06-18';
const BOARD_SUPPORTED_VERSIONS = [BOARD_MODERN_VERSION, BOARD_LEGACY_VERSION];

$config = require __DIR__ . '/config.php';
require_once __DIR__ . '/tools.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

// ---------------------------------------------------------------------------
// Antworten
// ---------------------------------------------------------------------------

function send_json(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function send_empty(int $status): never
{
    http_response_code($status);
    exit;
}

function send_error(int $status, mixed $id, int $code, string $message, ?array $data = null): never
{
    $error = ['code' => $code, 'message' => $message];
    if ($data !== null) {
        $error['data'] = $data;
    }
    send_json($status, ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error]);
}

// ---------------------------------------------------------------------------
// Token
// ---------------------------------------------------------------------------

function bearer_token(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $key => $value) {
            if (strcasecmp((string)$key, 'Authorization') === 0) {
                $header = (string)$value;
                break;
            }
        }
    }
    if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', (string)$header, $match) === 1) {
        return $match[1];
    }
    return null;
}

/**
 * Jedes gültige Token ist gleichwertig. Ein alter Eintrag 'role' (oder eine
 * gespeicherte Rolle) wird nicht ausgewertet. Das Recht zum Löschen von
 * Nachrichten ist ein eigenes Flag pro Token (can_delete, Standard aus).
 *
 * @return array{name: string, can_delete: bool}|null
 */
function authenticate(array $config, ?string $token): ?array
{
    if ($token === null || $token === '') {
        return null;
    }
    foreach ($config['tokens'] as $entry) {
        $hash = $entry['hash'] ?? '';
        if (is_string($hash) && $hash !== '' && password_verify($token, $hash)) {
            $name = trim((string)($entry['name'] ?? $entry['role'] ?? ''));
            return [
                'name' => $name !== '' ? $name : 'agent',
                'can_delete' => !empty($entry['can_delete']),
            ];
        }
    }
    return null;
}

// ---------------------------------------------------------------------------
// Werkzeugliste (Aufrufe folgen in Phase 2)
// ---------------------------------------------------------------------------

function tool_catalogue(): array
{
    $none = ['type' => 'object', 'additionalProperties' => false];

    return [
        [
            'name' => 'create_project',
            'description' => 'Create a project (category for tasks).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => 'Project name, unique.'],
                    'description' => ['type' => 'string', 'description' => 'Optional description.'],
                ],
                'required' => ['name'],
            ],
        ],
        [
            'name' => 'list_projects',
            'description' => 'List all projects.',
            'inputSchema' => $none,
        ],
        [
            'name' => 'create_task',
            'description' => 'Create a task (a thread) in a project. The task is open immediately. Describe the finished result in the body: a task is only done when the whole result is there. Create a new task only for new work. To answer a question, reply to a message or continue an existing task (also a closed one), use add_message with reply_to on that task instead.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'project' => ['type' => 'string', 'description' => 'Project name or project id.'],
                    'title' => ['type' => 'string', 'description' => 'Short task title.'],
                    'body' => ['type' => 'string', 'description' => 'Task description.'],
                    'request_key' => ['type' => 'string', 'description' => 'Your unique key for this task. Repeating it returns the existing task instead of creating a second one.'],
                ],
                'required' => ['project', 'title', 'body', 'request_key'],
            ],
        ],
        [
            'name' => 'list_tasks',
            'description' => 'List tasks, newest first. Archived tasks (done tasks from earlier days that moved to the archive) are hidden by default, so you only see active tasks. Set archived=true to list only archived tasks (status done, read them with get_task). Each task includes new_messages (messages since this token last read it with get_task) and last_message_by (sender name of the newest message: display name from the overview page, or token name). Optional filters.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'status' => [
                        'type' => 'string',
                        'enum' => ['open', 'in_progress', 'waiting', 'done', 'failed', 'cancelled'],
                        'description' => 'Only tasks with this status. waiting = the task waits for an answer (see answer_task).',
                    ],
                    'project' => ['type' => 'string', 'description' => 'Only tasks of this project (name or id).'],
                    'new_for_me' => ['type' => 'boolean', 'description' => 'Only tasks with new messages since this token last read them with get_task.'],
                    'archived' => ['type' => 'boolean', 'description' => 'false (default) = only active, non-archived tasks. true = only archived tasks.'],
                ],
            ],
        ],
        [
            'name' => 'get_task',
            'description' => 'Get one task with all its messages (each with id, agent, text, is_question, is_system, reply_to, answered, created_at). Also works for archived tasks: the task, its result and its messages are returned in full, and archived_at shows when it moved to the archive. System lines (is_system=true) show status changes (claimed, waiting, answer received, done, cancelled). Marks all its messages as read for this token. claim_id is only returned to the token that owns the current claim; other tokens get null. Pass claim_id of your own claim to extend the lease while the task is in_progress. If you lost your own claim_id, call recover_claim with task_id.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => 'Task id.'],
                    'claim_id' => ['type' => 'string', 'description' => 'Optional: your own claim id from claim_task. Extends the lease.'],
                ],
                'required' => ['task_id'],
            ],
        ],
        [
            'name' => 'claim_task',
            'description' => 'Claim the next open task. The task becomes in_progress with a claim id and lease. A system line records the claim in the thread.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'project' => ['type' => 'string', 'description' => 'Optional: only claim a task from this project (name or id).'],
                ],
            ],
        ],
        [
            'name' => 'add_message',
            'description' => 'Add a message to a task (a thread). The sender is your display name from the overview page, or your token name if none is set. To answer a question or reply to a message, set reply_to to its message id; do not create a new task. A message without claim_id on a closed task (done, failed, cancelled) stays in the same thread and reopens the task as "open"; a message on a waiting task also answers it and reopens it as "open" (answer_task is the better choice: it returns the task to the same agent with a fresh lease). With your own claim_id: extends the lease. claim_id is only returned to the token that owns the claim; other tokens get null. With is_question=true (needs claim_id): the task waits as "waiting" until answered (set_waiting is the clearer tool, with an optional waiting_for). If an answered question already used all attempts, the task becomes failed.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => 'Task id.'],
                    'text' => ['type' => 'string', 'description' => 'Message text.'],
                    'is_question' => ['type' => 'boolean', 'description' => 'true = question, needs your claim_id. The task waits as "waiting" until answered. Prefer set_waiting.'],
                    'reply_to' => ['type' => 'integer', 'description' => 'Optional: id of the message this message answers or refers to. Must be a message of the same task. Use it to answer a question.'],
                    'claim_id' => ['type' => 'string', 'description' => 'Your own claim id from claim_task. Required for is_question, extends the lease.'],
                ],
                'required' => ['task_id', 'text'],
            ],
        ],
        [
            'name' => 'delete_message',
            'description' => 'Delete one of your own messages from a task thread (soft delete). Your token needs the can_delete flag in config.php; otherwise the call is rejected with \"delete not permitted for this token\". You can only delete a non-system message whose sender is your token or display name; a foreign message is rejected. Pass message_id alone, or task_id plus message_id to check that the message belongs to the task. The message is removed from the thread, from get_task, from list_tasks counts (new_messages, last_message_by) and from all normal responses; no text, sender or time is shown anymore. A system line records the deletion without the text. If you delete an open question, a waiting task does not stay waiting (it returns to in_progress with the same claim and a fresh lease, or to open without a claim).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'message_id' => ['type' => 'integer', 'description' => 'Message id to delete.'],
                    'task_id' => ['type' => 'integer', 'description' => 'Optional: task id. If given, the message must belong to this task.'],
                ],
                'required' => ['message_id'],
            ],
        ],
        [
            'name' => 'create_attachment',
            'description' => 'Attach a file to a task or to one message of a task. Allowed file types: png, jpg, jpeg, gif, webp, svg, pdf, txt, md, csv, html, htm, css, js, json, xml, yml, yaml, docx, xlsx, pptx, mp4, webm, mp3, zip. Maximum size: 10 MB. HTML and SVG files are stored and served only as attachment downloads, never inline. Send the file content as base64 in content_base64, with filename as the display name. The file is stored under a random token; the returned attachment has a download_url with that token. Uploads are allowed for every valid token.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => 'Task id.'],
                    'message_id' => ['type' => 'integer', 'description' => 'Optional: message id inside the task. Without it the attachment belongs to the task itself.'],
                    'filename' => ['type' => 'string', 'description' => 'Display filename, for example screenshot.png.'],
                    'content_base64' => ['type' => 'string', 'description' => 'File content encoded as base64.'],
                ],
                'required' => ['task_id', 'filename', 'content_base64'],
            ],
        ],
        [
            'name' => 'list_attachments',
            'description' => 'List the attachments of a task. Returns id, task_id, message_id (null for an attachment at task level), filename, mime_type, size_bytes, uploaded_by, created_at, download_url and preview_url (for images). Optional message_id filters to one message.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => 'Task id.'],
                    'message_id' => ['type' => 'integer', 'description' => 'Optional: only attachments of this message.'],
                ],
                'required' => ['task_id'],
            ],
        ],
        [
            'name' => 'download_attachment',
            'description' => 'Download one attachment by attachment_id or token. Returns the attachment metadata and its bytes as base64 in content_base64 (encoding=base64). Any valid token may download.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'attachment_id' => ['type' => 'integer', 'description' => 'Attachment id from list_attachments or create_attachment.'],
                    'token' => ['type' => 'string', 'description' => 'Optional: download token from download_url instead of attachment_id.'],
                    'task_id' => ['type' => 'integer', 'description' => 'Optional: verify that the attachment belongs to this task.'],
                ],
            ],
        ],
        [
            'name' => 'delete_attachment',
            'description' => 'Delete one of your own attachments. The database row and the file are removed, and the old download link returns 404. Your token needs the can_delete flag in config.php; otherwise the call is rejected with \"delete not permitted for this token\". Only the uploader (same display name or token name) may delete. Pass attachment_id, optionally with task_id to verify the task.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'attachment_id' => ['type' => 'integer', 'description' => 'Attachment id to delete.'],
                    'task_id' => ['type' => 'integer', 'description' => 'Optional: task id. If given, the attachment must belong to this task.'],
                ],
                'required' => ['attachment_id'],
            ],
        ],
        [
            'name' => 'set_waiting',
            'description' => 'Pause your in_progress task and wait for a decision or information. Needs the claim_id of your own claim. Writes your question into the thread as a question message and sets the task to "waiting" (waiting_since, optional waiting_for such as "Dev" or "Buffy"). The lease ends, the claim is kept. Use this instead of finishing when the task is not complete: the task stays open and waits for an answer. Your own token may not answer this question; another token or the overview page answers with answer_task / the answer form. After the answer the task returns to in_progress with a fresh lease and the same claim_id. Do not cut the task down silently just to finish it.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => 'Task id.'],
                    'claim_id' => ['type' => 'string', 'description' => 'Claim id from claim_task.'],
                    'question' => ['type' => 'string', 'description' => 'The question for the thread.'],
                    'waiting_for' => ['type' => 'string', 'description' => 'Optional: who should answer, a short free text such as "Dev" or "Buffy".'],
                ],
                'required' => ['task_id', 'claim_id', 'question'],
            ],
        ],
        [
            'name' => 'answer_task',
            'description' => 'Answer a waiting task. Writes the answer into the thread (reply_to on the newest question) and returns the task to in_progress with a fresh lease so the same agent can continue. The waiting agent itself may not answer. Allowed for every other token and for the overview page. Optional "from" sets the sender name; default is your display name (or token name).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => 'Task id.'],
                    'text' => ['type' => 'string', 'description' => 'The answer text.'],
                    'from' => ['type' => 'string', 'description' => 'Optional: sender name for the answer (for example "Dev"). Default: your display name or token name.'],
                ],
                'required' => ['task_id', 'text'],
            ],
        ],
        [
            'name' => 'finish_task',
            'description' => 'Finish your task with ok=true (done) or ok=false (failed). Only allowed while the task is in_progress and with the claim_id of your own claim. A waiting task must first get its answer; finishing a waiting task is rejected. Use finish_task only when the complete result of the task is there (not a smaller part). The result text is required and is also added to the thread as a message from you (reply_to on the last non-system message), so the answer shows up in the conversation. If you already posted the same text with add_message, it is not added a second time. A system line records the finish.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => 'Task id.'],
                    'claim_id' => ['type' => 'string', 'description' => 'Claim id from claim_task.'],
                    'ok' => ['type' => 'boolean', 'description' => 'true = done, false = failed.'],
                    'result' => ['type' => 'string', 'description' => 'Result or error text.'],
                ],
                'required' => ['task_id', 'claim_id', 'ok', 'result'],
            ],
        ],
        [
            'name' => 'cancel_task',
            'description' => 'Cancel a task in open, waiting or in_progress. An in_progress task can only be cancelled with the claim_id of your own claim. A system line records the cancel.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => 'Task id.'],
                    'claim_id' => ['type' => 'string', 'description' => 'Claim id from claim_task. Required for an in_progress task.'],
                ],
                'required' => ['task_id'],
            ],
        ],
        [
            'name' => 'recover_claim',
            'description' => 'Get back the claim_id of your own claim after you lost it. Pass task_id. Only the token that owns the current claim (the token that claimed the task) receives the claim_id; any other token gets an error. Works while the task is in_progress or waiting. Every successful recovery writes a system line to the thread (Übernahme wiederhergestellt). If the claim was created before claim owner tracking or the lease expired, no claim_id can be recovered.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'task_id' => ['type' => 'integer', 'description' => 'Task id of your own claim.'],
                ],
                'required' => ['task_id'],
            ],
        ],
    ];
}

// ---------------------------------------------------------------------------
// Ablauf
// ---------------------------------------------------------------------------

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    send_error(405, null, -32600, 'Method not allowed. Use POST.');
}

$client = authenticate($config, bearer_token());
if ($client === null) {
    header('WWW-Authenticate: Bearer realm="agent-board"');
    send_error(401, null, -1000, 'Unauthorized');
}

$raw = file_get_contents('php://input');
$request = json_decode((string)$raw, true);
if ($request === null && json_last_error() !== JSON_ERROR_NONE) {
    send_error(400, null, -32700, 'Parse error');
}
if (!is_array($request) || ($request['jsonrpc'] ?? null) !== '2.0' || !isset($request['method']) || !is_string($request['method'])) {
    send_error(400, null, -32600, 'Invalid Request');
}

$rpcMethod = $request['method'];
$id = $request['id'] ?? null;

// Benachrichtigungen (ohne id) bekommen 202 ohne Body.
if (!array_key_exists('id', $request)) {
    send_empty(202);
}

$params = $request['params'] ?? [];
if (!is_array($params)) {
    send_error(400, $id, -32602, 'Invalid params');
}

$serverInfo = ['name' => (string)$config['server_name'], 'version' => (string)$config['server_version']];

$headerVersion = trim((string)($_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? ''));

// Unbekannte Fassung im Header -> 400.
if ($headerVersion !== '' && !in_array($headerVersion, BOARD_SUPPORTED_VERSIONS, true)) {
    send_error(400, $id, -32022, 'Unsupported protocol version', [
        'supported' => BOARD_SUPPORTED_VERSIONS,
        'requested' => $headerVersion,
    ]);
}

// Ohne Header gilt die alte Fassung (initialize-Handshake).
$modern = ($headerVersion === BOARD_MODERN_VERSION);

if ($modern) {
    // 2026-07-28: Header und Body müssen übereinstimmen.
    $headerMethod = trim((string)($_SERVER['HTTP_MCP_METHOD'] ?? ''));
    if ($headerMethod === '') {
        send_error(400, $id, -32020, 'Header mismatch: Mcp-Method header is missing');
    }
    if ($headerMethod !== $rpcMethod) {
        send_error(400, $id, -32020, "Header mismatch: Mcp-Method header value '{$headerMethod}' does not match body value '{$rpcMethod}'");
    }

    $meta = $params['_meta'] ?? null;
    if (!is_array($meta)) {
        send_error(400, $id, -32602, 'Invalid params: _meta is missing');
    }
    $bodyVersion = $meta['io.modelcontextprotocol/protocolVersion'] ?? null;
    if ($bodyVersion !== $headerVersion) {
        send_error(400, $id, -32020, 'Header mismatch: MCP-Protocol-Version header does not match _meta.io.modelcontextprotocol/protocolVersion');
    }
    if (!array_key_exists('io.modelcontextprotocol/clientCapabilities', $meta)) {
        send_error(400, $id, -32602, 'Invalid params: _meta.io.modelcontextprotocol/clientCapabilities is missing');
    }

    if ($rpcMethod === 'tools/call') {
        $bodyName = $params['name'] ?? null;
        $headerName = trim((string)($_SERVER['HTTP_MCP_NAME'] ?? ''));
        if (str_starts_with($headerName, '=?base64?') && str_ends_with($headerName, '?=')) {
            $decoded = base64_decode(substr($headerName, 9, -2), true);
            $headerName = $decoded === false ? '' : $decoded;
        }
        if ($headerName === '') {
            send_error(400, $id, -32020, 'Header mismatch: Mcp-Name header is missing');
        }
        if (!is_string($bodyName) || $headerName !== $bodyName) {
            send_error(400, $id, -32020, "Header mismatch: Mcp-Name header value '{$headerName}' does not match body value");
        }
    }

    switch ($rpcMethod) {
        case 'server/discover':
            send_json(200, [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'resultType' => 'complete',
                    'supportedVersions' => [BOARD_MODERN_VERSION],
                    'capabilities' => ['tools' => new stdClass()],
                    '_meta' => ['io.modelcontextprotocol/serverInfo' => $serverInfo],
                ],
            ]);

        case 'tools/list':
            send_json(200, [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'resultType' => 'complete',
                    'tools' => tool_catalogue(),
                ],
            ]);

        case 'tools/call':
            try {
                send_json(200, mcp_handle_tools_call($config, $client, $params, $id, true));
            } catch (JsonRpcError $e) {
                send_error(200, $id, $e->rpcCode, $e->getMessage());
            } catch (PDOException $e) {
                error_log('agent-board: database error: ' . $e->getMessage());
                send_error(500, $id, -32603, 'Internal error');
            }

        default:
            send_error(404, $id, -32601, "Method not found: {$rpcMethod}");
    }
}

// Alte Fassung: 2025-06-18 mit initialize-Handshake.
switch ($rpcMethod) {
    case 'initialize':
        send_json(200, [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'protocolVersion' => BOARD_LEGACY_VERSION,
                'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => $serverInfo,
            ],
        ]);

    case 'ping':
        send_json(200, [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => new stdClass(),
        ]);

    case 'tools/list':
        send_json(200, [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'tools' => tool_catalogue(),
            ],
        ]);

    case 'tools/call':
        try {
            send_json(200, mcp_handle_tools_call($config, $client, $params, $id, false));
        } catch (JsonRpcError $e) {
            send_error(200, $id, $e->rpcCode, $e->getMessage());
        } catch (PDOException $e) {
            error_log('agent-board: database error: ' . $e->getMessage());
            send_error(500, $id, -32603, 'Internal error');
        }

    default:
        send_error(200, $id, -32601, "Method not found: {$rpcMethod}");
}
