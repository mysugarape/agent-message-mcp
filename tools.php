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
        'set_waiting',
        'answer_task',
        'finish_task',
        'cancel_task',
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
            'set_waiting'    => tool_set_waiting($pdo, $config, $client, $args),
            'answer_task'    => tool_answer_task($pdo, $config, $client, $args),
            'finish_task'    => tool_finish_task($pdo, $config, $client, $args),
            'cancel_task'    => tool_cancel_task($pdo, $config, $client, $args),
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
        if (!in_array($task['status'], ['in_progress', 'waiting'], true) || $task['claim_id'] === null || !hash_equals((string)$task['claim_id'], $claimId)) {
            throw new ToolError('Invalid claim_id for this task');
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
        'task' => out_task($task, $task['project_name'], true),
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
            "UPDATE tasks SET status = 'in_progress', claim_id = ?, lease_until = DATE_ADD(NOW(), INTERVAL ? MINUTE), attempts = attempts + 1 WHERE id = ?"
        )->execute([$claimId, $leaseMinutes, (int)$task['id']]);
        add_system_message($pdo, (int)$task['id'], resolve_agent_name($pdo, (string)$client['name']), 'übernommen');

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $task = load_task($pdo, (int)$task['id']);
    return ['task' => out_task($task, $task['project_name'], true)];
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
        if ($task['claim_id'] === null || !hash_equals((string)$task['claim_id'], $claimId)) {
            throw new ToolError('Invalid claim_id for this task');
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
            $pdo->prepare("UPDATE tasks SET status = 'open', claim_id = NULL, lease_until = NULL, waiting_since = NULL, waiting_for = NULL, waiting_by = NULL, archived_at = NULL, attempts = 0 WHERE id = ?")
                ->execute([$taskId]);
        } elseif ($task['status'] === 'waiting') {
            // Legacy answer path through add_message without claim_id: the task
            // opens again. If all attempts are used nobody can claim it -> failed.
            $maxAttempts = (int)$config['max_attempts'];
            if ((int)$task['attempts'] >= $maxAttempts) {
                $reason = "Question answered, but the task already used all attempts ({$maxAttempts} of {$maxAttempts}). It cannot be claimed again; create a new task instead.";
                $pdo->prepare("UPDATE tasks SET status = 'failed', result = ?, claim_id = NULL, lease_until = NULL, waiting_since = NULL, waiting_for = NULL, waiting_by = NULL WHERE id = ?")
                    ->execute([$reason, $taskId]);
                add_system_message($pdo, $taskId, $sender, 'fehlgeschlagen');
            } else {
                $pdo->prepare("UPDATE tasks SET status = 'open', claim_id = NULL, lease_until = NULL, waiting_since = NULL, waiting_for = NULL, waiting_by = NULL WHERE id = ?")->execute([$taskId]);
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
        'task' => out_task($task, $task['project_name'], true),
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

    $info = soft_delete_message($pdo, $config, $messageId, $sender, $taskId);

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
function soft_delete_message(PDO $pdo, array $config, int $messageId, string $deletedBy, ?int $expectedTaskId = null): array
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
        'task' => out_task($fresh, $fresh['project_name'], true),
    ];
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
    if ($task['claim_id'] === null || !hash_equals((string)$task['claim_id'], $claimId)) {
        throw new ToolError('Invalid claim_id for this task');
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
        'task' => out_task($task, $task['project_name'], true),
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
        'task' => out_task($task, $task['project_name'], true),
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
    if ($task['claim_id'] === null || !hash_equals((string)$task['claim_id'], $claimId)) {
        throw new ToolError('Invalid claim_id for this task');
    }

    $status = $ok ? 'done' : 'failed';
    $sender = resolve_agent_name($pdo, (string)$client['name']);

    $pdo->beginTransaction();
    try {
        $finish = $pdo->prepare("UPDATE tasks SET status = ?, result = ?, claim_id = NULL, lease_until = NULL, waiting_since = NULL, waiting_for = NULL, waiting_by = NULL, archived_at = NULL WHERE id = ? AND status = 'in_progress' AND claim_id = ?");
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
    return ['task' => out_task($task, $task['project_name'], true)];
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
            throw new ToolError('Task is in progress by another agent. Pass the claim_id of your own claim to cancel it.');
        }
        if ($task['claim_id'] === null || !hash_equals((string)$task['claim_id'], $claimId)) {
            throw new ToolError('Invalid claim_id for this task');
        }
    }

    $sender = resolve_agent_name($pdo, (string)$client['name']);

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("UPDATE tasks SET status = 'cancelled', claim_id = NULL, lease_until = NULL, waiting_since = NULL, waiting_for = NULL, waiting_by = NULL WHERE id = ? AND status = ?");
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
    return ['task' => out_task($task, $task['project_name'], true)];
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
        "UPDATE tasks SET status = 'failed', result = COALESCE(result, 'Lease expired. Maximum attempts reached.'), claim_id = NULL, lease_until = NULL
         WHERE status = 'in_progress' AND lease_until IS NOT NULL AND lease_until < NOW() AND attempts >= ?"
    )->execute([$maxAttempts]);

    // Lease expired -> back to open.
    $pdo->prepare(
        "UPDATE tasks SET status = 'open', claim_id = NULL, lease_until = NULL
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

function out_task(array $t, ?string $projectName, bool $withClaim = false): array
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
    if ($withClaim) {
        $out['claim_id'] = $t['claim_id'];
    }
    return $out;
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
