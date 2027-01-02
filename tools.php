<?php
declare(strict_types=1);

/**
 * Agent-Board: eine Funktion pro Werkzeug.
 *
 * mcp_handle_tools_call() ruft die Werkzeuge auf und verpackt die Antwort
 * für tools/call. Fehler der Werkzeuglogik kommen als Ergebnis mit
 * isError=true zurück, Protokollfehler als JsonRpcError.
 */

require_once __DIR__ . '/db.php';

final class JsonRpcError extends RuntimeException
{
    public function __construct(public readonly int $rpcCode, string $message)
    {
        parent::__construct($message);
    }
}

final class ToolError extends RuntimeException
{
}

// ---------------------------------------------------------------------------
// Spezifikation der Werkzeuge
// ---------------------------------------------------------------------------

/**
 * Alle Werkzeuge. Jedes Token darf jedes Werkzeug nutzen; es gibt keine Rollen.
 *
 * @return list<string>
 */
function mcp_tool_names(): array
{
    return [
        'create_project',
        'list_projects',
        'create_task',
        'list_tasks',
        'get_task',
        'claim_task',
        'add_message',
        'delete_message',
        'create_attachment',
        'list_attachments',
        'download_attachment',
        'delete_attachment',
        'set_waiting',
        'answer_task',
        'finish_task',
        'cancel_task',
        'recover_claim',
    ];
}

function mcp_task_statuses(): array
{
    return ['open', 'in_progress', 'waiting', 'done', 'failed', 'cancelled'];
}

// ---------------------------------------------------------------------------
// Einstieg für tools/call
// ---------------------------------------------------------------------------

/**
 * @return array{isError: bool, text: string}
 */
function mcp_call_tool(array $config, array $client, string $name, array $args): array
{
    // Permission flags live on the token entry in config.php. When a caller
    // passes only the token name (for example tests calling this function
    // directly), resolve the flag from the matching token entry.
    if (!array_key_exists('can_delete', $client)) {
        $client['can_delete'] = false;
        $clientName = trim((string)($client['name'] ?? ''));
        foreach (($config['tokens'] ?? []) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $entryName = trim((string)($entry['name'] ?? $entry['role'] ?? ''));
            if ($entryName !== '' && $entryName === $clientName) {
                $client['can_delete'] = !empty($entry['can_delete']);
                break;
            }
        }
    }

    try {
        $pdo = db($config);
        // Daily archive run: done tasks from before today (Europe/Berlin).
        archive_done_tasks($pdo);
        $data = match ($name) {
            'create_project' => tool_create_project($pdo, $config, $client, $args),
            'list_projects'  => tool_list_projects($pdo),
            'create_task'    => tool_create_task($pdo, $config, $client, $args),
            'list_tasks'     => tool_list_tasks($pdo, $config, $client, $args),
            'get_task'       => tool_get_task($pdo, $config, $client, $args),
            'claim_task'     => tool_claim_task($pdo, $config, $client, $args),
            'add_message'    => tool_add_message($pdo, $config, $client, $args),
            'delete_message' => tool_delete_message($pdo, $config, $client, $args),
            'create_attachment'   => tool_create_attachment($pdo, $config, $client, $args),
            'list_attachments'    => tool_list_attachments($pdo, $config, $client, $args),
            'download_attachment' => tool_download_attachment($pdo, $config, $client, $args),
            'delete_attachment'   => tool_delete_attachment($pdo, $config, $client, $args),
            'set_waiting'    => tool_set_waiting($pdo, $config, $client, $args),
            'answer_task'    => tool_answer_task($pdo, $config, $client, $args),
            'finish_task'    => tool_finish_task($pdo, $config, $client, $args),
            'cancel_task'    => tool_cancel_task($pdo, $config, $client, $args),
            'recover_claim'  => tool_recover_claim($pdo, $config, $client, $args),
        };
    } catch (ToolError $e) {
        return ['isError' => true, 'text' => $e->getMessage()];
    }

    return [
        'isError' => false,
        'text' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
    ];
}

/**
 * Baut die JSON-RPC-Antwort für tools/call.
 */
function mcp_handle_tools_call(array $config, array $client, array $params, mixed $id, bool $modern): array
{
    $name = $params['name'] ?? null;
    if (!is_string($name) || $name === '') {
        throw new JsonRpcError(-32602, 'Invalid params: name is missing');
    }
    if (!in_array($name, mcp_tool_names(), true)) {
        throw new JsonRpcError(-32602, "Unknown tool: {$name}");
    }

    $args = $params['arguments'] ?? [];
    if ($args === null) {
        $args = [];
    }
    if (!is_array($args) || ($args !== [] && array_is_list($args))) {
        throw new JsonRpcError(-32602, 'Invalid params: arguments must be an object');
    }

    $result = mcp_call_tool($config, $client, $name, $args);

    $payload = [
        'content' => [['type' => 'text', 'text' => $result['text']]],
        'isError' => $result['isError'],
    ];
    if ($modern) {
        $payload = ['resultType' => 'complete'] + $payload;
    }

    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $payload];
}

// ---------------------------------------------------------------------------
// Werkzeuge
// ---------------------------------------------------------------------------

function tool_create_project(PDO $pdo, array $config, array $client, array $args): array
{
    $name = arg_str($args, 'name', true, 190);
    $description = arg_str($args, 'description', false, (int)$config['max_text_length']);

    try {
        $pdo->prepare('INSERT INTO projects (name, description) VALUES (?, ?)')
            ->execute([$name, $description === '' ? null : $description]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new ToolError("Project '{$name}' already exists");
        }
        throw $e;
    }

    $project = find_project_by_id($pdo, (int)$pdo->lastInsertId());
    return ['project' => out_project($project)];
}

function tool_list_projects(PDO $pdo): array
{
    $rows = $pdo->query('SELECT * FROM projects ORDER BY name ASC')->fetchAll();
    return ['projects' => array_map('out_project', $rows)];
}

function tool_create_task(PDO $pdo, array $config, array $client, array $args): array
{
    $projectValue = arg_str($args, 'project', true, 190);
    $title = arg_str($args, 'title', true, 255);
    $body = arg_text($args, 'body', true, (int)$config['max_text_length']);
    $requestKey = arg_str($args, 'request_key', true, 190);

    $project = find_project($pdo, $projectValue);
    if ($project === null) {
        throw new ToolError("Unknown project: {$projectValue}");
    }

    $select = $pdo->prepare(
        'SELECT t.*, p.name AS project_name FROM tasks t JOIN projects p ON p.id = t.project_id WHERE t.request_key = ?'
    );

    // Wiederholung: gleiche request_key liefert die vorhandene Aufgabe.
    $select->execute([$requestKey]);
    $existing = $select->fetch();
    if ($existing) {
        return ['task' => out_task($existing, $existing['project_name']), 'existing' => true];
    }

    try {
        $pdo->prepare("INSERT INTO tasks (project_id, request_key, title, body, status) VALUES (?, ?, ?, ?, 'open')")
            ->execute([(int)$project['id'], $requestKey, $title, $body]);
    } catch (PDOException $e) {
        // Zwei gleichzeitige Anfragen mit gleichem request_key.
        if ($e->getCode() === '23000') {
            $select->execute([$requestKey]);
            $existing = $select->fetch();
            if ($existing) {
                return ['task' => out_task($existing, $existing['project_name']), 'existing' => true];
            }
        }
        throw $e;
    }

    $task = load_task($pdo, (int)$pdo->lastInsertId());
    return ['task' => out_task($task, $task['project_name'])];
}

function tool_list_tasks(PDO $pdo, array $config, array $client, array $args): array
{
    $status = arg_str($args, 'status', false, 20);
    if ($status !== null && !in_array($status, mcp_task_statuses(), true)) {
        throw new ToolError('Invalid status: ' . $status . '. Allowed: ' . implode(', ', mcp_task_statuses()));
    }

    $projectId = null;
    $projectValue = arg_str($args, 'project', false, 190);
    if ($projectValue !== null) {
        $project = find_project($pdo, $projectValue);
        if ($project === null) {
            throw new ToolError("Unknown project: {$projectValue}");
        }
        $projectId = (int)$project['id'];
    }
    $newForMe = arg_bool($args, 'new_for_me', false) ?? false;
    $archived = arg_bool($args, 'archived', false) ?? false;

    expire_leases($pdo, $config);

    $sql = 'SELECT t.*, p.name AS project_name FROM tasks t JOIN projects p ON p.id = t.project_id';
    $where = [];
    $params = [];
    // Archived tasks are hidden by default; archived=true lists only the archive.
    $where[] = $archived ? 't.archived_at IS NOT NULL' : 't.archived_at IS NULL';
    if ($status !== null) {
        $where[] = 't.status = ?';
        $params[] = $status;
    }
    if ($projectId !== null) {
        $where[] = 't.project_id = ?';
        $params[] = $projectId;
    }
    if ($where !== []) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY t.id DESC';

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();

    // Lesestand dieses Tokens: neue Nachrichten je Aufgabe und Absender der neuesten.
    $stats = task_message_stats($pdo, $rows, (string)$client['name']);

    $tasks = [];
    foreach ($rows as $row) {
        $tid = (int)$row['id'];
        $stat = $stats[$tid] ?? ['new_messages' => 0, 'last_message_by' => null];
        if ($newForMe && $stat['new_messages'] === 0) {
            continue;
        }
        $item = out_task($row, $row['project_name']);
        $item['new_messages'] = $stat['new_messages'];
        $item['last_message_by'] = $stat['last_message_by'];
        $tasks[] = $item;
    }

    return ['tasks' => $tasks];
}

/**
 * Nachrichtenzahlen je Aufgabe für ein Token.
 *
 * @param list<array> $tasks
 * @return array<int, array{new_messages: int, last_message_by: ?string}> task_id => Werte
 */
function task_message_stats(PDO $pdo, array $tasks, string $tokenName): array
{
    $ids = array_map(static fn(array $t): int => (int)$t['id'], $tasks);
    if ($ids === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare(
        "SELECT m.task_id,
                SUM(CASE WHEN m.id > COALESCE(r.last_message_id, 0) THEN 1 ELSE 0 END) AS new_messages,
                MAX(m.id) AS last_id
         FROM messages m
         LEFT JOIN task_reads r ON r.task_id = m.task_id AND r.token_name = ?
         WHERE m.task_id IN ({$placeholders}) AND m.is_system = 0 AND m.deleted_at IS NULL
         GROUP BY m.task_id"
    );
    $st->execute(array_merge([$tokenName], $ids));

    $stats = [];
    $lastIds = [];
    foreach ($st->fetchAll() as $row) {
        $tid = (int)$row['task_id'];
        $stats[$tid] = ['new_messages' => (int)$row['new_messages'], 'last_message_by' => null];
        $lastIds[$tid] = (int)$row['last_id'];
    }

    if ($lastIds !== []) {
        $placeholders = implode(',', array_fill(0, count($lastIds), '?'));
        $st = $pdo->prepare("SELECT id, task_id, agent FROM messages WHERE is_system = 0 AND deleted_at IS NULL AND id IN ({$placeholders})");
        $st->execute(array_values($lastIds));
        $byId = array_flip($lastIds);
        foreach ($st->fetchAll() as $row) {
            $tid = $byId[(int)$row['id']] ?? null;
            if ($tid !== null) {
                $stats[$tid]['last_message_by'] = (string)$row['agent'];
            }
        }
    }

    return $stats;
}

function tool_get_task(PDO $pdo, array $config, array $client, array $args): array
{
    $taskId = arg_int($args, 'task_id', true);
    $claimId = arg_str($args, 'claim_id', false, 64);

    expire_leases($pdo, $config);

    $task = load_task($pdo, $taskId);
    if ($task === null) {
        throw new ToolError("Unknown task: {$taskId}");
    }

    if ($claimId !== null) {
        if (!in_array($task['status'], ['in_progress', 'waiting'], true) || !task_claim_matches($task, $claimId, (string)$client['name'])) {
            throw invalid_claim_error();
        }
        if ($task['status'] === 'in_progress') {
            extend_lease($pdo, $config, $taskId);
            $task = load_task($pdo, $taskId);
        }
    }

    $st = $pdo->prepare('SELECT id, agent, text, is_question, reply_to, is_system, created_at FROM messages WHERE task_id = ? AND deleted_at IS NULL ORDER BY id ASC');
    $st->execute([$taskId]);
    $rows = $st->fetchAll();

    // Nachrichten, auf die geantwortet wurde (fuer answered).
    $answeredIds = [];
    foreach ($rows as $m) {
        if ($m['reply_to'] !== null) {
            $answeredIds[(int)$m['reply_to']] = true;
        }
    }
    $messages = [];
    foreach ($rows as $m) {
        $messages[] = out_message($m, isset($answeredIds[(int)$m['id']]));
    }

    // Lesestand für dieses Token setzen: alles bis zur neuesten Nachricht gilt als gelesen.
    $lastMessageId = $messages === [] ? 0 : (int)$messages[count($messages) - 1]['id'];
    mark_task_read($pdo, (string)$client['name'], $taskId, $lastMessageId);

    return [
        'task' => out_task($task, $task['project_name'], (string)$client['name']),
        'messages' => $messages,
    ];
}

function tool_claim_task(PDO $pdo, array $config, array $client, array $args): array
{
    $projectId = null;
    $projectValue = arg_str($args, 'project', false, 190);
    if ($projectValue !== null) {
        $project = find_project($pdo, $projectValue);
        if ($project === null) {
            throw new ToolError("Unknown project: {$projectValue}");
        }
        $projectId = (int)$project['id'];
    }

    $maxAttempts = (int)$config['max_attempts'];
    $leaseMinutes = (int)$config['lease_minutes'];

    expire_leases($pdo, $config);

    $pdo->beginTransaction();
    try {
        $sql = "SELECT * FROM tasks WHERE status = 'open' AND attempts < ?";
        $params = [$maxAttempts];
        if ($projectId !== null) {
            $sql .= ' AND project_id = ?';
            $params[] = $projectId;
        }
        $sql .= ' ORDER BY id ASC LIMIT 1 FOR UPDATE SKIP LOCKED';

        $st = $pdo->prepare($sql);
        $st->execute($params);
        $task = $st->fetch();

        if (!$task) {
            $pdo->commit();
            return ['task' => null];
        }

        $claimId = bin2hex(random_bytes(16));
        $pdo->prepare(
            "UPDATE tasks SET status = 'in_progress', claim_id = ?, claim_token = ?, lease_until = DATE_ADD(NOW(), INTERVAL ? MINUTE), attempts = attempts + 1 WHERE id = ?"
        )->execute([$claimId, (string)$client['name'], $leaseMinutes, (int)$task['id']]);
        add_system_message($pdo, (int)$task['id'], resolve_agent_name($pdo, (string)$client['name']), 'übernommen');

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $task = load_task($pdo, (int)$task['id']);
    return ['task' => out_task($task, $task['project_name'], (string)$client['name'])];
}

function tool_add_message(PDO $pdo, array $config, array $client, array $args): array
{
    $taskId = arg_int($args, 'task_id', true);
    $text = arg_text($args, 'text', true, (int)$config['max_text_length']);
    $isQuestion = arg_bool($args, 'is_question', false) ?? false;
    $claimId = arg_str($args, 'claim_id', false, 64);
    $replyTo = arg_int($args, 'reply_to', false);

    if ($isQuestion && $claimId === null) {
        throw new ToolError('Missing parameter: claim_id (required for is_question)');
    }
    if ($replyTo !== null && $replyTo <= 0) {
        throw new ToolError('Parameter reply_to must be a positive message id');
    }

    expire_leases($pdo, $config);

    $task = load_task($pdo, $taskId);
    if ($task === null) {
        throw new ToolError("Unknown task: {$taskId}");
    }

    // With a claim_id the message belongs to the caller's own claim. Without
    // a claim_id a foreign claim stays untouched (no lease change, no status
    // change except answering a waiting task or reopening a closed task).
    if ($claimId !== null) {
        if ($task['status'] !== 'in_progress') {
            throw new ToolError("Task is not in progress (status: {$task['status']})");
        }
        if (!task_claim_matches($task, $claimId, (string)$client['name'])) {
            throw invalid_claim_error();
        }
    }

    // reply_to muss auf eine sichtbare Nachricht derselben Aufgabe zeigen.
    if ($replyTo !== null) {
        $st = $pdo->prepare('SELECT id FROM messages WHERE id = ? AND task_id = ? AND deleted_at IS NULL');
        $st->execute([$replyTo, $taskId]);
        if ($st->fetchColumn() === false) {
            throw new ToolError("Unknown message for task {$taskId}: {$replyTo}");
        }
    }

    // Absender: Anzeigename von der Ansichtsseite, sonst der Token-Name.
    $sender = resolve_agent_name($pdo, (string)$client['name']);

    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO messages (task_id, agent, text, is_question, reply_to) VALUES (?, ?, ?, ?, ?)')
            ->execute([$taskId, $sender, $text, $isQuestion ? 1 : 0, $replyTo]);
        $messageId = (int)$pdo->lastInsertId();

        if ($claimId !== null) {
            if ($isQuestion) {
                // Question: the lease ends, the task waits for an answer.
                // The claim_id stays so the same agent can continue after the answer.
                $pdo->prepare("UPDATE tasks SET status = 'waiting', lease_until = NULL, waiting_since = NOW(), waiting_for = NULL, waiting_by = ? WHERE id = ?")
                    ->execute([(string)$client['name'], $taskId]);
                add_system_message($pdo, $taskId, $sender, 'wartet auf Antwort');
            } else {
                // Every message for the own claim extends the lease.
                extend_lease($pdo, $config, $taskId);
            }
        } elseif (in_array($task['status'], ['done', 'failed', 'cancelled'], true)) {
            // Closed task: the message stays in the thread and the task goes
            // back to open (like a ticket). Attempts start again so the task
            // can be claimed once more.
            $pdo->prepare("UPDATE tasks SET status = 'open', claim_id = NULL, claim_token = NULL, lease_until = NULL, waiting_since = NULL, waiting_for = NULL, waiting_by = NULL, archived_at = NULL, attempts = 0 WHERE id = ?")
                ->execute([$taskId]);
        } elseif ($task['status'] === 'waiting') {
            // Legacy answer path through add_message without claim_id: the task
            // opens again. If all attempts are used nobody can claim it -> failed.
            $maxAttempts = (int)$config['max_attempts'];
            if ((int)$task['attempts'] >= $maxAttempts) {
                $reason = "Question answered, but the task already used all attempts ({$maxAttempts} of {$maxAttempts}). It cannot be claimed again; create a new task instead.";
                $pdo->prepare("UPDATE tasks SET status = 'failed', result = ?, claim_id = NULL, claim_token = NULL, lease_until = NULL, waiting_since = NULL, waiting_for = NULL, waiting_by = NULL WHERE id = ?")
                    ->execute([$reason, $taskId]);
                add_system_message($pdo, $taskId, $sender, 'fehlgeschlagen');
            } else {
                $pdo->prepare("UPDATE tasks SET status = 'open', claim_id = NULL, claim_token = NULL, lease_until = NULL, waiting_since = NULL, waiting_for = NULL, waiting_by = NULL WHERE id = ?")->execute([$taskId]);
                add_system_message($pdo, $taskId, $sender, 'Antwort erhalten');
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $message = $pdo->prepare('SELECT id, agent, text, is_question, reply_to, is_system, created_at FROM messages WHERE id = ?');
    $message->execute([$messageId]);
    $row = $message->fetch();

    $task = load_task($pdo, $taskId);

    return [
        'message' => out_message($row, false),
        'task' => out_task($task, $task['project_name'], (string)$client['name']),
    ];
}

function tool_delete_message(PDO $pdo, array $config, array $client, array $args): array
{
    if (empty($client['can_delete'])) {
        throw new ToolError('delete not permitted for this token');
    }

    $messageId = arg_int($args, 'message_id', true);
    $taskId = arg_int($args, 'task_id', false);
    if ($messageId === null || $messageId <= 0) {
        throw new ToolError('Parameter message_id must be a positive message id');
    }
    if ($taskId !== null && $taskId <= 0) {
        throw new ToolError('Parameter task_id must be a positive task id');
    }

    $st = $pdo->prepare('SELECT id, task_id, agent, is_system, deleted_at FROM messages WHERE id = ?');
    $st->execute([$messageId]);
    $message = $st->fetch();
    if (!$message) {
        throw new ToolError("Unknown message: {$messageId}");
    }
    if ($taskId !== null && (int)$message['task_id'] !== $taskId) {
        throw new ToolError("Message {$messageId} does not belong to task {$taskId}");
    }
    if ($message['deleted_at'] !== null) {
        throw new ToolError("Message {$messageId} is already deleted");
    }
    if (!empty($message['is_system'])) {
        throw new ToolError('System messages cannot be deleted');
    }

    $tokenName = (string)$client['name'];
    $sender = resolve_agent_name($pdo, $tokenName);
    $messageAgent = trim((string)$message['agent']);
    $owns = $messageAgent !== '' && (hash_equals($messageAgent, $sender) || hash_equals($messageAgent, $tokenName));
    if (!$owns) {
        throw new ToolError("You can only delete your own messages (message {$messageId} belongs to another sender)");
    }

    $info = soft_delete_message($pdo, $config, $messageId, $sender, $taskId, (string)$client['name']);

    return [
        'deleted' => true,
        'message_id' => $messageId,
        'task_id' => $info['task_id'],
        'task' => $info['task'],
    ];
}

/**
 * Soft-delete one message, keep the row for traceability, and add a system
 * line to the thread without the deleted text. If the deleted message is the
 * newest open question of a waiting task, the waiting state is cleared: the
 * task returns to in_progress (with a fresh lease) when it has a claim, or to
 * open when it has no claim. If the message text was also the task result,
 * the result is cleared so the deleted wording does not stay visible.
 *
 * @return array{task_id: int, message_id: int, question_removed: bool, task: array}
 */
function soft_delete_message(PDO $pdo, array $config, int $messageId, string $deletedBy, ?int $expectedTaskId = null, ?string $forToken = null): array
{
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT id, task_id, agent, text, is_question, is_system, deleted_at FROM messages WHERE id = ? FOR UPDATE');
        $st->execute([$messageId]);
        $message = $st->fetch();
        if (!$message) {
            throw new ToolError("Unknown message: {$messageId}");
        }
        $taskId = (int)$message['task_id'];
        if ($expectedTaskId !== null && $taskId !== $expectedTaskId) {
            throw new ToolError("Message {$messageId} does not belong to task {$expectedTaskId}");
        }
        if ($message['deleted_at'] !== null) {
            throw new ToolError("Message {$messageId} is already deleted");
        }
        if (!empty($message['is_system'])) {
            throw new ToolError('System messages cannot be deleted');
        }

        $taskSt = $pdo->prepare('SELECT * FROM tasks WHERE id = ? FOR UPDATE');
        $taskSt->execute([$taskId]);
        $task = $taskSt->fetch();
        if (!$task) {
            throw new ToolError("Unknown task: {$taskId}");
        }

        $questionRemoved = false;
        if (!empty($message['is_question'])) {
            $qSt = $pdo->prepare('SELECT id FROM messages WHERE task_id = ? AND is_question = 1 AND is_system = 0 AND deleted_at IS NULL ORDER BY id DESC LIMIT 1');
            $qSt->execute([$taskId]);
            $newestQuestion = $qSt->fetchColumn();
            if ($newestQuestion !== false && (int)$newestQuestion === $messageId) {
                $questionRemoved = true;
            }
        }

        $pdo->prepare('UPDATE messages SET deleted_at = NOW(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL')
            ->execute([$deletedBy, $messageId]);

        if ($task['result'] !== null && trim((string)$task['result']) === trim((string)$message['text'])) {
            $pdo->prepare('UPDATE tasks SET result = NULL WHERE id = ?')->execute([$taskId]);
        }

        if ($questionRemoved && $task['status'] === 'waiting') {
            if ($task['claim_id'] !== null) {
                $pdo->prepare("UPDATE tasks SET status = 'in_progress', waiting_since = NULL, waiting_for = NULL, waiting_by = NULL, lease_until = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id = ? AND status = 'waiting'")
                    ->execute([(int)$config['lease_minutes'], $taskId]);
            } else {
                $pdo->prepare("UPDATE tasks SET status = 'open', waiting_since = NULL, waiting_for = NULL, waiting_by = NULL, lease_until = NULL WHERE id = ? AND status = 'waiting'")
                    ->execute([$taskId]);
            }
        }

        add_system_message($pdo, $taskId, $deletedBy, 'Nachricht gelöscht');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $fresh = load_task($pdo, $taskId);
    return [
        'task_id' => $taskId,
        'message_id' => $messageId,
        'question_removed' => $questionRemoved,
        'task' => out_task($fresh, $fresh['project_name'], $forToken),
    ];
}

function tool_create_attachment(PDO $pdo, array $config, array $client, array $args): array
{
    $taskId = arg_int($args, 'task_id', true);
    if ($taskId === null || $taskId <= 0) {
        throw new ToolError('Parameter task_id must be a positive task id');
    }
    $messageId = arg_int($args, 'message_id', false);
    if ($messageId !== null && $messageId <= 0) {
        throw new ToolError('Parameter message_id must be a positive message id');
    }
    $filename = arg_str($args, 'filename', true, 255);
    $contentB64 = $args['content_base64'] ?? null;
    if (!is_string($contentB64) || trim($contentB64) === '') {
        throw new ToolError('Missing parameter: content_base64');
    }
    $cleanB64 = preg_replace('/\s+/', '', $contentB64);
    $data = base64_decode((string)$cleanB64, true);
    if ($data === false) {
        throw new ToolError('Parameter content_base64 must be valid base64');
    }
    if (strlen($data) > ATTACHMENT_MAX_BYTES) {
        throw new ToolError('File is too large (maximum 10 MB)');
    }

    attachment_check_target($pdo, $taskId, $messageId);
    $tmp = tempnam(sys_get_temp_dir(), 'board_att_');
    if ($tmp === false) {
        throw new ToolError('Temporary file could not be created');
    }
    try {
        if (file_put_contents($tmp, $data) === false) {
            throw new ToolError('Temporary file could not be written');
        }
        $uploadedBy = resolve_agent_name($pdo, (string)$client['name']);
        $row = attachment_store_file($pdo, $taskId, $messageId, $tmp, (string)$filename, $uploadedBy, false);
    } finally {
        if (is_file($tmp)) {
            @unlink($tmp);
        }
    }
    return ['attachment' => out_attachment($row, $config)];
}

function tool_list_attachments(PDO $pdo, array $config, array $client, array $args): array
{
    $taskId = arg_int($args, 'task_id', true);
    if ($taskId === null || $taskId <= 0) {
        throw new ToolError('Parameter task_id must be a positive task id');
    }
    $messageId = arg_int($args, 'message_id', false);
    if ($messageId !== null && $messageId <= 0) {
        throw new ToolError('Parameter message_id must be a positive message id');
    }
    if (load_task($pdo, $taskId) === null) {
        throw new ToolError("Unknown task: {$taskId}");
    }
    $sql = 'SELECT * FROM attachments WHERE task_id = ?';
    $params = [$taskId];
    if ($messageId !== null) {
        $sql .= ' AND message_id = ?';
        $params[] = $messageId;
    }
    $sql .= ' ORDER BY id ASC';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $attachments = [];
    foreach ($st->fetchAll() as $row) {
        $attachments[] = out_attachment($row, $config);
    }
    return ['task_id' => $taskId, 'attachments' => $attachments];
}

function tool_download_attachment(PDO $pdo, array $config, array $client, array $args): array
{
    $attachmentId = arg_int($args, 'attachment_id', false);
    $token = arg_str($args, 'token', false, 64);
    if ($attachmentId === null && ($token === null || $token === '')) {
        throw new ToolError('Missing parameter: attachment_id or token');
    }
    if ($attachmentId !== null && $attachmentId <= 0) {
        throw new ToolError('Parameter attachment_id must be a positive attachment id');
    }
    if ($attachmentId !== null) {
        $row = attachment_find_by_id($pdo, $attachmentId);
    } else {
        $row = attachment_find_by_token($pdo, (string)$token);
    }
    if ($row === null) {
        throw new ToolError($attachmentId !== null ? "Unknown attachment: {$attachmentId}" : 'Unknown attachment token');
    }
    $taskId = arg_int($args, 'task_id', false);
    if ($taskId !== null && $taskId > 0 && (int)$row['task_id'] !== $taskId) {
        throw new ToolError("Attachment {$row['id']} does not belong to task {$taskId}");
    }
    $path = attachment_file_path((string)$row['token']);
    if ($path === '' || !is_file($path)) {
        throw new ToolError("Attachment file is missing for attachment {$row['id']}");
    }
    $data = file_get_contents($path);
    if ($data === false) {
        throw new ToolError("Attachment file could not be read for attachment {$row['id']}");
    }
    return [
        'attachment' => out_attachment($row, $config),
        'encoding' => 'base64',
        'content_base64' => base64_encode($data),
    ];
}

function tool_delete_attachment(PDO $pdo, array $config, array $client, array $args): array
{
    $attachmentId = arg_int($args, 'attachment_id', true);
    if ($attachmentId === null || $attachmentId <= 0) {
        throw new ToolError('Parameter attachment_id must be a positive attachment id');
    }
    $taskId = arg_int($args, 'task_id', false);
    if ($taskId !== null && $taskId <= 0) {
        throw new ToolError('Parameter task_id must be a positive task id');
    }
    return attachment_delete_row($pdo, $config, $client, $attachmentId, $taskId, false);
}

function tool_set_waiting(PDO $pdo, array $config, array $client, array $args): array
{
    $taskId = arg_int($args, 'task_id', true);
    $claimId = arg_str($args, 'claim_id', true, 64);
    $question = arg_text($args, 'question', true, (int)$config['max_text_length']);
    $waitingFor = arg_str($args, 'waiting_for', false, 100);

    expire_leases($pdo, $config);

    $task = load_task($pdo, $taskId);
    if ($task === null) {
        throw new ToolError("Unknown task: {$taskId}");
    }
    if ($task['status'] === 'waiting') {
        throw new ToolError('Task is already waiting for an answer');
    }
    if ($task['status'] !== 'in_progress') {
        throw new ToolError("Task is not in progress (status: {$task['status']})");
    }
    if (!task_claim_matches($task, $claimId, (string)$client['name'])) {
        throw invalid_claim_error();
    }

    $sender = resolve_agent_name($pdo, (string)$client['name']);

    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO messages (task_id, agent, text, is_question, reply_to, is_system) VALUES (?, ?, ?, 1, NULL, 0)')
            ->execute([$taskId, $sender, $question]);
        $messageId = (int)$pdo->lastInsertId();

        // The task waits for an answer. The lease ends, the claim_id stays so
        // the answering agent can hand the task back to the same agent.
        $st = $pdo->prepare("UPDATE tasks SET status = 'waiting', lease_until = NULL, waiting_since = NOW(), waiting_for = ?, waiting_by = ? WHERE id = ? AND status = 'in_progress' AND claim_id = ?");
        $st->execute([$waitingFor === '' ? null : $waitingFor, (string)$client['name'], $taskId, $claimId]);
        if ($st->rowCount() !== 1) {
            throw new ToolError('Task changed in the meantime. Reload and try again.');
        }
        add_system_message($pdo, $taskId, $sender, 'wartet auf Antwort');

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $message = $pdo->prepare('SELECT id, agent, text, is_question, reply_to, is_system, created_at FROM messages WHERE id = ?');
    $message->execute([$messageId]);
    $task = load_task($pdo, $taskId);

    return [
        'message' => out_message($message->fetch(), false),
        'task' => out_task($task, $task['project_name'], (string)$client['name']),
    ];
}

function tool_answer_task(PDO $pdo, array $config, array $client, array $args): array
{
    $taskId = arg_int($args, 'task_id', true);
    $text = arg_text($args, 'text', true, (int)$config['max_text_length']);
    $from = arg_str($args, 'from', false, 100);

    $actingToken = (string)$client['name'];
    $sender = $from !== null && $from !== '' ? $from : resolve_agent_name($pdo, $actingToken);

    return task_answer_waiting($pdo, $config, $taskId, $text, $sender, $actingToken);
}

/**
 * Shared answer logic for the MCP tool answer_task and the overview page.
 *
 * actingToken is the token name of the calling agent, or null for the
 * overview page (admin). The waiting agent itself may not answer its own
 * question.
 *
 * @return array{message: array, task: array}
 */
function task_answer_waiting(PDO $pdo, array $config, int $taskId, string $text, string $sender, ?string $actingToken): array
{
    if (trim($text) === '') {
        throw new ToolError('Parameter text must not be empty');
    }
    if (mcp_strlen($text) > (int)$config['max_text_length']) {
        throw new ToolError('Parameter text is too long (maximum ' . (int)$config['max_text_length'] . ' characters)');
    }
    $sender = trim($sender) === '' ? 'Dev' : trim($sender);
    if (mcp_strlen($sender) > 100) {
        throw new ToolError('Parameter from is too long (maximum 100 characters)');
    }

    $task = load_task($pdo, $taskId);
    if ($task === null) {
        throw new ToolError("Unknown task: {$taskId}");
    }
    if ($task['status'] !== 'waiting') {
        throw new ToolError("Task is not waiting for an answer (status: {$task['status']})");
    }
    $waitingBy = trim((string)($task['waiting_by'] ?? ''));
    if ($actingToken !== null && $waitingBy !== '' && $waitingBy === $actingToken) {
        throw new ToolError('The waiting agent cannot answer its own question');
    }

    $pdo->beginTransaction();
    try {
        // The answer replies to the newest visible question of this task, if there is one.
        $st = $pdo->prepare('SELECT id FROM messages WHERE task_id = ? AND is_question = 1 AND is_system = 0 AND deleted_at IS NULL ORDER BY id DESC LIMIT 1');
        $st->execute([$taskId]);
        $questionId = $st->fetchColumn();
        $replyTo = $questionId !== false ? (int)$questionId : null;

        $pdo->prepare('INSERT INTO messages (task_id, agent, text, is_question, reply_to, is_system) VALUES (?, ?, ?, 0, ?, 0)')
            ->execute([$taskId, $sender, $text, $replyTo]);
        $messageId = (int)$pdo->lastInsertId();
        add_system_message($pdo, $taskId, $sender, 'Antwort erhalten');

        // With a claim_id the same agent continues (in_progress, fresh lease).
        // Old waiting tasks without a claim open again so a worker can claim them.
        if ($task['claim_id'] !== null) {
            $upd = $pdo->prepare("UPDATE tasks SET status = 'in_progress', waiting_since = NULL, waiting_for = NULL, waiting_by = NULL, lease_until = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id = ? AND status = 'waiting'");
            $upd->execute([(int)$config['lease_minutes'], $taskId]);
        } else {
            $upd = $pdo->prepare("UPDATE tasks SET status = 'open', waiting_since = NULL, waiting_for = NULL, waiting_by = NULL, lease_until = NULL WHERE id = ? AND status = 'waiting'");
            $upd->execute([$taskId]);
        }
        if ($upd->rowCount() !== 1) {
            throw new ToolError('Task changed in the meantime. Reload and try again.');
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $message = $pdo->prepare('SELECT id, agent, text, is_question, reply_to, is_system, created_at FROM messages WHERE id = ?');
    $message->execute([$messageId]);
    $task = load_task($pdo, $taskId);

    return [
        'message' => out_message($message->fetch(), false),
        'task' => out_task($task, $task['project_name'], $actingToken),
    ];
}

function tool_finish_task(PDO $pdo, array $config, array $client, array $args): array
{
    $taskId = arg_int($args, 'task_id', true);
    $claimId = arg_str($args, 'claim_id', true, 64);
    $ok = arg_bool($args, 'ok', true);
    $result = arg_text($args, 'result', true, (int)$config['max_text_length']);

    expire_leases($pdo, $config);

    $task = load_task($pdo, $taskId);
    if ($task === null) {
        throw new ToolError("Unknown task: {$taskId}");
    }
    if ($task['status'] === 'waiting') {
        throw new ToolError('Task is waiting for an answer. Wait for the answer before you finish it.');
    }
    if ($task['status'] !== 'in_progress') {
        throw new ToolError("Task is not in progress (status: {$task['status']})");
    }
    if (!task_claim_matches($task, $claimId, (string)$client['name'])) {
        throw invalid_claim_error();
    }

    $status = $ok ? 'done' : 'failed';
    $sender = resolve_agent_name($pdo, (string)$client['name']);

    $pdo->beginTransaction();
    try {
        $finish = $pdo->prepare("UPDATE tasks SET status = ?, result = ?, claim_id = NULL, claim_token = NULL, lease_until = NULL, waiting_since = NULL, waiting_for = NULL, waiting_by = NULL, archived_at = NULL WHERE id = ? AND status = 'in_progress' AND claim_id = ?");
        $finish->execute([$status, $result, $taskId, $claimId]);
        if ($finish->rowCount() !== 1) {
            throw new ToolError('Task changed in the meantime. Reload and try again.');
        }

        // The result is also stored as a normal message in the thread so the
        // answer shows up as a bubble. If the agent just posted the same text
        // with add_message, no second message is added.
        $last = $pdo->prepare('SELECT id, agent, text FROM messages WHERE task_id = ? AND is_system = 0 AND deleted_at IS NULL ORDER BY id DESC LIMIT 1');
        $last->execute([$taskId]);
        $lastMsg = $last->fetch();
        $alreadyPosted = $lastMsg !== false
            && trim((string)$lastMsg['agent']) === $sender
            && trim((string)$lastMsg['text']) === trim($result);
        if (!$alreadyPosted) {
            $replyTo = $lastMsg !== false ? (int)$lastMsg['id'] : null;
            $pdo->prepare('INSERT INTO messages (task_id, agent, text, is_question, reply_to, is_system) VALUES (?, ?, ?, 0, ?, 0)')
                ->execute([$taskId, $sender, $result, $replyTo]);
        }
        add_system_message($pdo, $taskId, $sender, $ok ? 'erledigt' : 'fehlgeschlagen');

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $task = load_task($pdo, $taskId);
    return ['task' => out_task($task, $task['project_name'], (string)$client['name'])];
}

function tool_cancel_task(PDO $pdo, array $config, array $client, array $args): array
{
    $taskId = arg_int($args, 'task_id', true);
    $claimId = arg_str($args, 'claim_id', false, 64);

    expire_leases($pdo, $config);

    $task = load_task($pdo, $taskId);
    if ($task === null) {
        throw new ToolError("Unknown task: {$taskId}");
    }
    if (!in_array($task['status'], ['open', 'in_progress', 'waiting'], true)) {
        throw new ToolError("Cannot cancel a task in status '{$task['status']}'");
    }

    // An in_progress task can only be cancelled by the agent that holds the claim.
    if ($task['status'] === 'in_progress' || $claimId !== null) {
        if ($claimId === null) {
            throw new ToolError('Task is in progress by another agent. Pass the claim_id of your own claim to cancel it. If this is your own claim and you lost the claim_id, call recover_claim with task_id.');
        }
        if (!task_claim_matches($task, $claimId, (string)$client['name'])) {
            throw invalid_claim_error();
        }
    }

    $sender = resolve_agent_name($pdo, (string)$client['name']);

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("UPDATE tasks SET status = 'cancelled', claim_id = NULL, claim_token = NULL, lease_until = NULL, waiting_since = NULL, waiting_for = NULL, waiting_by = NULL WHERE id = ? AND status = ?");
        $st->execute([$taskId, $task['status']]);
        if ($st->rowCount() !== 1) {
            throw new ToolError('Task changed in the meantime. Reload and try again.');
        }
        add_system_message($pdo, $taskId, $sender, 'abgebrochen');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $task = load_task($pdo, $taskId);
    return ['task' => out_task($task, $task['project_name'], (string)$client['name'])];
}

/**
 * Recover the caller's own claim_id after it was lost. Only the token that
 * owns the current claim (claim_token) gets the claim_id back. Every
 * successful recovery writes a system line to the thread as an audit trail.
 */
function tool_recover_claim(PDO $pdo, array $config, array $client, array $args): array
{
    $taskId = arg_int($args, 'task_id', true);
    if ($taskId === null || $taskId <= 0) {
        throw new ToolError('Parameter task_id must be a positive task id');
    }

    expire_leases($pdo, $config);

    $task = load_task($pdo, $taskId);
    if ($task === null) {
        throw new ToolError("Unknown task: {$taskId}");
    }

    $tokenName = (string)$client['name'];
    if (!in_array($task['status'], ['in_progress', 'waiting'], true) || $task['claim_id'] === null) {
        throw new ToolError("Task {$taskId} has no active claim (status: {$task['status']}). Nothing to recover.");
    }

    $owner = trim((string)($task['claim_token'] ?? ''));
    if ($owner === '') {
        throw new ToolError("Task {$taskId} has a claim without a recorded owner (created before claim owner tracking). The claim_id cannot be recovered; use the claim_id you already have or wait for the lease to expire.");
    }
    if (!hash_equals($owner, $tokenName)) {
        throw new ToolError("Task {$taskId} is claimed by another token. Only the token that claimed it can recover the claim_id.");
    }

    $sender = resolve_agent_name($pdo, $tokenName);
    add_system_message($pdo, $taskId, $sender, 'Übernahme wiederhergestellt');

    return ['task' => out_task($task, $task['project_name'], $tokenName)];
}

// ---------------------------------------------------------------------------
// Hilfsfunktionen
// ---------------------------------------------------------------------------

/**
 * Start of today in Europe/Berlin, converted to the database session time.
 */
function berlin_archive_cutoff(PDO $pdo): string
{
    $tz = new DateTimeZone('Europe/Berlin');
    $now = new DateTimeImmutable('now', $tz);
    $midnight = new DateTimeImmutable($now->format('Y-m-d') . ' 00:00:00', $tz);
    $dbOffset = (int)$pdo->query('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())')->fetchColumn();
    return gmdate('Y-m-d H:i:s', $midnight->getTimestamp() + $dbOffset);
}

/**
 * Daily archive run. Moves done tasks that were finished before today
 * (Europe/Berlin) into the archive by setting archived_at. Done tasks from
 * today stay visible. Runs on every board request and is idempotent: once a
 * task is archived there is nothing left to update. Returns the number of
 * tasks archived in this run. Before the migration the column is missing;
 * then the run does nothing.
 */
function archive_done_tasks(PDO $pdo): int
{
    try {
        $cutoff = berlin_archive_cutoff($pdo);
        // Keep updated_at: it is the completion time and the archive groups by it.
        $st = $pdo->prepare(
            "UPDATE tasks SET archived_at = NOW(), updated_at = updated_at WHERE status = 'done' AND archived_at IS NULL AND updated_at < ?"
        );
        $st->execute([$cutoff]);
        return $st->rowCount();
    } catch (PDOException $e) {
        return 0;
    }
}

function expire_leases(PDO $pdo, array $config): void
{
    $maxAttempts = (int)$config['max_attempts'];

    // Lease expired and all attempts used -> failed.
    $pdo->prepare(
        "UPDATE tasks SET status = 'failed', result = COALESCE(result, 'Lease expired. Maximum attempts reached.'), claim_id = NULL, claim_token = NULL, lease_until = NULL
         WHERE status = 'in_progress' AND lease_until IS NOT NULL AND lease_until < NOW() AND attempts >= ?"
    )->execute([$maxAttempts]);

    // Lease expired -> back to open.
    $pdo->prepare(
        "UPDATE tasks SET status = 'open', claim_id = NULL, claim_token = NULL, lease_until = NULL
         WHERE status = 'in_progress' AND lease_until IS NOT NULL AND lease_until < NOW()"
    )->execute();
}

/**
 * Add a status line to the thread. agent is the trigger (agent name or Dev).
 */
function add_system_message(PDO $pdo, int $taskId, string $actor, string $event): void
{
    $pdo->prepare('INSERT INTO messages (task_id, agent, text, is_question, reply_to, is_system) VALUES (?, ?, ?, 0, NULL, 1)')
        ->execute([$taskId, $actor, $event]);
}

function extend_lease(PDO $pdo, array $config, int $taskId): void
{
    $pdo->prepare("UPDATE tasks SET lease_until = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id = ? AND status = 'in_progress'")
        ->execute([(int)$config['lease_minutes'], $taskId]);
}

/**
 * Anzeigename eines Tokens, falls auf der Ansichtsseite einer gesetzt ist,
 * sonst der Token-Name. Alte Nachrichten werden nicht umgeschrieben.
 */
function resolve_agent_name(PDO $pdo, string $tokenName): string
{
    try {
        $st = $pdo->prepare('SELECT display_name FROM agent_names WHERE token_name = ?');
        $st->execute([$tokenName]);
        $name = trim((string)($st->fetchColumn() ?: ''));
    } catch (PDOException $e) {
        // Tabelle fehlt (alte Installation) -> Token-Name verwenden.
        return $tokenName;
    }
    return $name !== '' ? $name : $tokenName;
}

function mark_task_read(PDO $pdo, string $tokenName, int $taskId, int $lastMessageId): void
{
    $pdo->prepare(
        'INSERT INTO task_reads (token_name, task_id, last_message_id) VALUES (?, ?, ?)'
        . ' ON DUPLICATE KEY UPDATE last_message_id = GREATEST(last_message_id, VALUES(last_message_id))'
    )->execute([$tokenName, $taskId, $lastMessageId]);
}

function load_task(PDO $pdo, int $taskId): ?array
{
    $st = $pdo->prepare('SELECT t.*, p.name AS project_name FROM tasks t JOIN projects p ON p.id = t.project_id WHERE t.id = ?');
    $st->execute([$taskId]);
    $row = $st->fetch();
    return $row ?: null;
}

function find_project_by_id(PDO $pdo, int $projectId): ?array
{
    $st = $pdo->prepare('SELECT * FROM projects WHERE id = ?');
    $st->execute([$projectId]);
    $row = $st->fetch();
    return $row ?: null;
}

/** Projekt per Name oder ID finden. */
function find_project(PDO $pdo, string $value): ?array
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    if (ctype_digit($value)) {
        $project = find_project_by_id($pdo, (int)$value);
        if ($project !== null) {
            return $project;
        }
    }
    $st = $pdo->prepare('SELECT * FROM projects WHERE name = ?');
    $st->execute([$value]);
    $row = $st->fetch();
    return $row ?: null;
}

function out_project(array $p): array
{
    return [
        'id' => (int)$p['id'],
        'name' => $p['name'],
        'description' => $p['description'],
        'created_at' => $p['created_at'],
    ];
}

function out_message(array $m, bool $answered = false): array
{
    return [
        'id' => (int)$m['id'],
        'agent' => $m['agent'],
        'text' => $m['text'],
        'is_question' => !empty($m['is_question']),
        'is_system' => !empty($m['is_system'] ?? false),
        'reply_to' => $m['reply_to'] === null ? null : (int)$m['reply_to'],
        'answered' => $answered,
        'created_at' => $m['created_at'],
    ];
}

/**
 * True when claim_token records the caller as the owner of the current claim.
 * Legacy claims without claim_token stay unowned (no token gets them back).
 */
function task_claim_visible(array $t, string $tokenName): bool
{
    if (($t['claim_id'] ?? null) === null) {
        return false;
    }
    $owner = trim((string)($t['claim_token'] ?? ''));
    return $owner !== '' && hash_equals($owner, $tokenName);
}

/**
 * True when the claim_id matches and, if the owner is recorded, the caller is
 * that owner. Legacy claims without claim_token only check the claim_id.
 */
function task_claim_matches(array $t, ?string $claimId, string $tokenName): bool
{
    if ($claimId === null || ($t['claim_id'] ?? null) === null || !hash_equals((string)$t['claim_id'], $claimId)) {
        return false;
    }
    $owner = trim((string)($t['claim_token'] ?? ''));
    return $owner === '' || hash_equals($owner, $tokenName);
}

function invalid_claim_error(): ToolError
{
    return new ToolError('Invalid claim_id for this task. If you lost the claim_id of your own claim, call recover_claim with task_id.');
}

/**
 * Output of a task. claim_id is only included when a caller token is given,
 * and it is filled only when that token owns the current claim.
 */
function out_task(array $t, ?string $projectName, ?string $forToken = null): array
{
    $out = [
        'id' => (int)$t['id'],
        'project_id' => (int)$t['project_id'],
        'project' => $projectName,
        'request_key' => $t['request_key'],
        'title' => $t['title'],
        'body' => $t['body'],
        'status' => $t['status'],
        'result' => $t['result'],
        'lease_until' => $t['lease_until'],
        'waiting_since' => $t['waiting_since'] ?? null,
        'waiting_for' => $t['waiting_for'] ?? null,
        'attempts' => (int)$t['attempts'],
        'archived_at' => $t['archived_at'] ?? null,
        'created_at' => $t['created_at'],
        'updated_at' => $t['updated_at'],
    ];
    if ($forToken !== null) {
        $out['claim_id'] = task_claim_visible($t, $forToken) ? $t['claim_id'] : null;
    }
    return $out;
}

const ATTACHMENT_MAX_BYTES = 10485760;
const ATTACHMENT_DIR_NAME = 'attachments';
const ATTACHMENT_HTACCESS = <<<'HT'
Options -Indexes
<IfModule mod_authz_core.c>
Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
Order allow,deny
Deny from all
</IfModule>
RemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar .pht
<FilesMatch "\.(?i:php|phtml|php[0-9]|phar|pht)$">
Require all denied
</FilesMatch>
HT;

function attachment_dir(): string
{
    return __DIR__ . '/' . ATTACHMENT_DIR_NAME;
}

function attachment_ensure_storage(): void
{
    $dir = attachment_dir();
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new ToolError('Attachment storage directory is not available');
        }
    }
    $htaccess = $dir . '/.htaccess';
    if (!is_file($htaccess)) {
        @file_put_contents($htaccess, ATTACHMENT_HTACCESS);
    }
}

function attachment_file_path(string $token): string
{
    if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        return '';
    }
    return attachment_dir() . '/' . $token . '.bin';
}

function attachment_safe_filename(string $name): string
{
    $name = str_replace(["\0", "\r", "\n", '\\'], ['', '', '', '/'], $name);
    $name = basename($name);
    $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '';
    $name = preg_replace('/[^\p{L}\p{N}._ ()\-]+/u', '_', $name) ?? '';
    $name = trim($name, " .\t");
    if ($name === '' || $name === '.' || $name === '..') {
        $name = 'datei';
    }
    $ext = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
    if (strlen($name) > 180) {
        $base = (string)pathinfo($name, PATHINFO_FILENAME);
        $base = function_exists('mb_substr') ? mb_substr($base, 0, 140, 'UTF-8') : substr($base, 0, 140);
        $name = rtrim($base, " ._") . ($ext !== '' ? '.' . $ext : '');
    }
    return $name;
}

/**
 * Allowed upload types: extension => stored MIME type and the MIME types that
 * finfo may report for this kind of file. HTML, SVG and other active content
 * are never rendered inline: download.php always serves them as an attachment
 * with nosniff and the sandbox CSP.
 *
 * @return array<string, array{mime: string, detect: list<string>}>
 */
function attachment_allowed_types(): array
{
    $ooxml = ['application/zip'];
    return [
        'png'  => ['mime' => 'image/png', 'detect' => ['image/png']],
        'jpg'  => ['mime' => 'image/jpeg', 'detect' => ['image/jpeg']],
        'jpeg' => ['mime' => 'image/jpeg', 'detect' => ['image/jpeg']],
        'gif'  => ['mime' => 'image/gif', 'detect' => ['image/gif']],
        'webp' => ['mime' => 'image/webp', 'detect' => ['image/webp']],
        'svg'  => ['mime' => 'image/svg+xml', 'detect' => ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain']],
        'pdf'  => ['mime' => 'application/pdf', 'detect' => ['application/pdf']],
        'txt'  => ['mime' => 'text/plain', 'detect' => ['text/plain']],
        'md'   => ['mime' => 'text/markdown', 'detect' => ['text/markdown', 'text/plain', 'text/x-markdown']],
        'csv'  => ['mime' => 'text/csv', 'detect' => ['text/csv', 'application/csv', 'application/vnd.ms-excel', 'text/x-csv', 'text/plain']],
        'html' => ['mime' => 'text/html', 'detect' => ['text/html', 'application/xhtml+xml']],
        'htm'  => ['mime' => 'text/html', 'detect' => ['text/html', 'application/xhtml+xml']],
        'css'  => ['mime' => 'text/css', 'detect' => ['text/css', 'text/plain']],
        'js'   => ['mime' => 'text/javascript', 'detect' => ['text/javascript', 'application/javascript', 'application/x-javascript', 'text/plain']],
        'json' => ['mime' => 'application/json', 'detect' => ['application/json', 'text/json', 'text/plain']],
        'xml'  => ['mime' => 'application/xml', 'detect' => ['application/xml', 'text/xml']],
        'yml'  => ['mime' => 'text/yaml', 'detect' => ['text/yaml', 'application/yaml', 'text/plain', 'application/octet-stream']],
        'yaml' => ['mime' => 'text/yaml', 'detect' => ['text/yaml', 'application/yaml', 'text/plain', 'application/octet-stream']],
        'docx' => ['mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'detect' => array_merge(['application/vnd.openxmlformats-officedocument.wordprocessingml.document'], $ooxml)],
        'xlsx' => ['mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'detect' => array_merge(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], $ooxml)],
        'pptx' => ['mime' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'detect' => array_merge(['application/vnd.openxmlformats-officedocument.presentationml.presentation'], $ooxml)],
        'mp4'  => ['mime' => 'video/mp4', 'detect' => ['video/mp4', 'application/mp4']],
        'webm' => ['mime' => 'video/webm', 'detect' => ['video/webm', 'audio/webm']],
        'mp3'  => ['mime' => 'audio/mpeg', 'detect' => ['audio/mpeg', 'audio/mp3', 'application/octet-stream']],
        'zip'  => ['mime' => 'application/zip', 'detect' => ['application/zip', 'application/x-zip-compressed']],
    ];
}

/** Comma-separated allowed extensions for messages and tool output. */
function attachment_allowed_list(): string
{
    return implode(', ', array_keys(attachment_allowed_types()));
}

/** Value for the file picker accept attribute. */
function attachment_accept_list(): string
{
    return implode(',', array_map(static fn(string $ext): string => '.' . $ext, array_keys(attachment_allowed_types())));
}

/** Only raster images are shown inline with preview=1. SVG and HTML never are. */
function attachment_is_previewable_mime(string $mime): bool
{
    return in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true);
}

/**
 * @return array{filename: string, ext: string, mime: string, size: int}
 */
function attachment_validate_file(string $path, string $originalName, int $size): array
{
    if ($size > ATTACHMENT_MAX_BYTES) {
        throw new ToolError('File is too large (maximum 10 MB)');
    }
    $safeName = attachment_safe_filename($originalName);
    $ext = strtolower((string)pathinfo($safeName, PATHINFO_EXTENSION));
    $allowed = attachment_allowed_types();
    if ($ext === '' || !isset($allowed[$ext])) {
        throw new ToolError('File type not allowed. Allowed: ' . attachment_allowed_list());
    }
    $detected = '';
    if (class_exists('finfo')) {
        try {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $raw = $finfo->file($path);
            if (is_string($raw)) {
                $detected = strtolower(trim((string)explode(';', $raw)[0]));
            }
        } catch (Throwable $e) {
            $detected = '';
        }
    }
    $textExt = in_array($ext, ['txt', 'md', 'csv'], true);
    if ($detected !== '') {
        $matches = in_array($detected, $allowed[$ext]['detect'], true)
            || ($textExt && (str_starts_with($detected, 'text/') || $detected === 'application/octet-stream'));
        if (!$matches) {
            throw new ToolError('File content does not match its type');
        }
    }
    if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
        $info = @getimagesize($path);
        if ($info === false || empty($info['mime']) || strtolower((string)$info['mime']) !== $allowed[$ext]['mime']) {
            throw new ToolError('Invalid image file');
        }
    }
    return ['filename' => $safeName, 'ext' => $ext, 'mime' => $allowed[$ext]['mime'], 'size' => $size];
}

function attachment_check_target(PDO $pdo, int $taskId, ?int $messageId): void
{
    if (load_task($pdo, $taskId) === null) {
        throw new ToolError("Unknown task: {$taskId}");
    }
    if ($messageId !== null) {
        $st = $pdo->prepare('SELECT id FROM messages WHERE id = ? AND task_id = ? AND deleted_at IS NULL');
        $st->execute([$messageId, $taskId]);
        if ($st->fetchColumn() === false) {
            throw new ToolError("Unknown message for task {$taskId}: {$messageId}");
        }
    }
}

function attachment_store_file(PDO $pdo, int $taskId, ?int $messageId, string $tmpPath, string $originalName, string $uploadedBy, bool $isUploaded): array
{
    clearstatcache(true, $tmpPath);
    $size = is_file($tmpPath) ? (int)filesize($tmpPath) : -1;
    if ($size < 0) {
        throw new ToolError('File is missing');
    }
    $valid = attachment_validate_file($tmpPath, $originalName, $size);
    attachment_ensure_storage();
    $token = bin2hex(random_bytes(32));
    $path = attachment_file_path($token);
    if ($path === '') {
        throw new ToolError('Attachment token could not be created');
    }
    $moved = $isUploaded ? @move_uploaded_file($tmpPath, $path) : @copy($tmpPath, $path);
    if (!$moved) {
        throw new ToolError('File could not be stored');
    }
    @chmod($path, 0644);
    try {
        $pdo->prepare('INSERT INTO attachments (task_id, message_id, filename, token, mime_type, size_bytes, uploaded_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$taskId, $messageId, $valid['filename'], $token, $valid['mime'], $valid['size'], $uploadedBy]);
        $row = attachment_find_by_id($pdo, (int)$pdo->lastInsertId());
    } catch (Throwable $e) {
        @unlink($path);
        if ($e instanceof PDOException && $e->getCode() === '42S02') {
            throw new ToolError('Attachments are not set up yet (migration missing)');
        }
        throw $e;
    }
    if ($row === null) {
        @unlink($path);
        throw new ToolError('Attachment could not be saved');
    }
    return $row;
}

function attachment_find_by_id(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM attachments WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ?: null;
}

function attachment_find_by_token(PDO $pdo, string $token): ?array
{
    if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM attachments WHERE token = ?');
    $st->execute([$token]);
    $row = $st->fetch();
    return $row ?: null;
}

/** @return list<array> */
function attachments_for_task(PDO $pdo, int $taskId): array
{
    $st = $pdo->prepare('SELECT * FROM attachments WHERE task_id = ? ORDER BY id ASC');
    $st->execute([$taskId]);
    return $st->fetchAll();
}

/**
 * @param list<int> $taskIds
 * @return array<int, list<array>> task_id => rows
 */
function attachments_for_tasks(PDO $pdo, array $taskIds): array
{
    $taskIds = array_values(array_unique(array_filter(array_map('intval', $taskIds), static fn(int $id): bool => $id > 0)));
    if ($taskIds === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($taskIds), '?'));
    try {
        $st = $pdo->prepare("SELECT * FROM attachments WHERE task_id IN ({$placeholders}) ORDER BY id ASC");
        $st->execute($taskIds);
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(int)$row['task_id']][] = $row;
    }
    return $out;
}

function attachment_download_url(array $config, string $token, bool $preview = false): string
{
    $base = trim((string)($config['public_url'] ?? ''));
    if ($base !== '') {
        $url = rtrim($base, '/') . '/download.php?token=' . rawurlencode($token);
    } else {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        $dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
        $dir = ($dir === '/' || $dir === '.' || $dir === '') ? '' : rtrim($dir, '/') . '/';
        $url = $host !== ''
            ? $scheme . '://' . $host . $dir . 'download.php?token=' . rawurlencode($token)
            : 'download.php?token=' . rawurlencode($token);
    }
    if ($preview) {
        $url .= '&preview=1';
    }
    return $url;
}

function out_attachment(array $a, array $config): array
{
    $url = attachment_download_url($config, (string)$a['token']);
    $isImage = attachment_is_previewable_mime((string)$a['mime_type']);
    return [
        'id' => (int)$a['id'],
        'task_id' => (int)$a['task_id'],
        'message_id' => $a['message_id'] === null ? null : (int)$a['message_id'],
        'filename' => (string)$a['filename'],
        'mime_type' => (string)$a['mime_type'],
        'size_bytes' => (int)$a['size_bytes'],
        'uploaded_by' => (string)$a['uploaded_by'],
        'created_at' => (string)$a['created_at'],
        'download_url' => $url,
        'preview_url' => $isImage ? attachment_download_url($config, (string)$a['token'], true) : null,
    ];
}

/**
 * Delete one attachment: database row and file. For MCP the token needs the
 * can_delete flag and must be the uploader; the overview page (admin) may
 * delete any attachment after login.
 *
 * @return array{deleted: bool, attachment_id: int, task_id: int, message_id: ?int}
 */
function attachment_delete_row(PDO $pdo, array $config, ?array $client, int $attachmentId, ?int $taskId = null, bool $admin = false): array
{
    if (!$admin) {
        if ($client === null || empty($client['can_delete'])) {
            throw new ToolError('delete not permitted for this token');
        }
    }
    $row = attachment_find_by_id($pdo, $attachmentId);
    if ($row === null) {
        throw new ToolError("Unknown attachment: {$attachmentId}");
    }
    if ($taskId !== null && (int)$row['task_id'] !== $taskId) {
        throw new ToolError("Attachment {$attachmentId} does not belong to task {$taskId}");
    }
    if (!$admin) {
        $tokenName = (string)($client['name'] ?? '');
        $sender = resolve_agent_name($pdo, $tokenName);
        $owner = trim((string)$row['uploaded_by']);
        $owns = $owner !== '' && (hash_equals($owner, $sender) || hash_equals($owner, $tokenName));
        if (!$owns) {
            throw new ToolError("You can only delete your own attachments (attachment {$attachmentId} belongs to another uploader)");
        }
    }
    $path = attachment_file_path((string)$row['token']);
    if ($path !== '' && is_file($path) && !@unlink($path)) {
        throw new ToolError("Attachment file could not be deleted for attachment {$attachmentId}");
    }
    $pdo->prepare('DELETE FROM attachments WHERE id = ?')->execute([$attachmentId]);
    return [
        'deleted' => true,
        'attachment_id' => $attachmentId,
        'task_id' => (int)$row['task_id'],
        'message_id' => $row['message_id'] === null ? null : (int)$row['message_id'],
    ];
}

function mcp_strlen(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function arg_str(array $args, string $key, bool $required, ?int $maxLength = null): ?string
{
    if (!array_key_exists($key, $args) || $args[$key] === null) {
        if ($required) {
            throw new ToolError("Missing parameter: {$key}");
        }
        return null;
    }
    if (!is_string($args[$key])) {
        throw new ToolError("Parameter {$key} must be a string");
    }
    $value = trim($args[$key]);
    if ($required && $value === '') {
        throw new ToolError("Parameter {$key} must not be empty");
    }
    if ($maxLength !== null && mcp_strlen($value) > $maxLength) {
        throw new ToolError("Parameter {$key} is too long (maximum {$maxLength} characters)");
    }
    return $value;
}

function arg_text(array $args, string $key, bool $required, ?int $maxLength = null): ?string
{
    if (!array_key_exists($key, $args) || $args[$key] === null) {
        if ($required) {
            throw new ToolError("Missing parameter: {$key}");
        }
        return null;
    }
    if (!is_string($args[$key])) {
        throw new ToolError("Parameter {$key} must be a string");
    }
    $value = $args[$key];
    if ($required && trim($value) === '') {
        throw new ToolError("Parameter {$key} must not be empty");
    }
    if ($maxLength !== null && mcp_strlen($value) > $maxLength) {
        throw new ToolError("Parameter {$key} is too long (maximum {$maxLength} characters)");
    }
    return $value;
}

function arg_int(array $args, string $key, bool $required): ?int
{
    if (!array_key_exists($key, $args) || $args[$key] === null) {
        if ($required) {
            throw new ToolError("Missing parameter: {$key}");
        }
        return null;
    }
    $value = $args[$key];
    if (is_int($value)) {
        return $value;
    }
    if (is_string($value) && ctype_digit(trim($value))) {
        return (int)trim($value);
    }
    throw new ToolError("Parameter {$key} must be an integer");
}

function arg_bool(array $args, string $key, bool $required): ?bool
{
    if (!array_key_exists($key, $args) || $args[$key] === null) {
        if ($required) {
            throw new ToolError("Missing parameter: {$key}");
        }
        return null;
    }
    if (!is_bool($args[$key])) {
        throw new ToolError("Parameter {$key} must be true or false");
    }
    return $args[$key];
}
