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
        'finish_task',
        'cancel_task',
    ];
}

function mcp_task_statuses(): array
{
    return ['open', 'claimed', 'question', 'done', 'failed', 'cancelled'];
}

// ---------------------------------------------------------------------------
// Einstieg für tools/call
// ---------------------------------------------------------------------------

/**
 * @return array{isError: bool, text: string}
 */
function mcp_call_tool(array $config, array $client, string $name, array $args): array
{
    try {
        $pdo = db($config);
        $data = match ($name) {
            'create_project' => tool_create_project($pdo, $config, $client, $args),
            'list_projects'  => tool_list_projects($pdo),
            'create_task'    => tool_create_task($pdo, $config, $client, $args),
            'list_tasks'     => tool_list_tasks($pdo, $config, $client, $args),
            'get_task'       => tool_get_task($pdo, $config, $client, $args),
            'claim_task'     => tool_claim_task($pdo, $config, $client, $args),
            'add_message'    => tool_add_message($pdo, $config, $client, $args),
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

    expire_leases($pdo, $config);

    $sql = 'SELECT t.*, p.name AS project_name FROM tasks t JOIN projects p ON p.id = t.project_id';
    $where = [];
    $params = [];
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
         WHERE m.task_id IN ({$placeholders})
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
        $st = $pdo->prepare("SELECT id, task_id, agent FROM messages WHERE id IN ({$placeholders})");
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
        if ($task['status'] !== 'claimed' || $task['claim_id'] === null || !hash_equals((string)$task['claim_id'], $claimId)) {
            throw new ToolError('Invalid claim_id for this task');
        }
        extend_lease($pdo, $config, $taskId);
        $task = load_task($pdo, $taskId);
    }

    $st = $pdo->prepare('SELECT id, agent, text, is_question, reply_to, created_at FROM messages WHERE task_id = ? ORDER BY id ASC');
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
            "UPDATE tasks SET status = 'claimed', claim_id = ?, lease_until = DATE_ADD(NOW(), INTERVAL ? MINUTE), attempts = attempts + 1 WHERE id = ?"
        )->execute([$claimId, $leaseMinutes, (int)$task['id']]);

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

    // Mit claim_id gilt die Nachricht der eigenen Uebernahme. Ohne claim_id
    // bleibt eine fremde Uebernahme unberuehrt (keine Sperre, kein Statuswechsel
    // ausser der Antwort auf eine Rueckfrage oder der Wiedereroeffnung).
    if ($claimId !== null) {
        if ($task['status'] !== 'claimed') {
            throw new ToolError("Task is not claimed (status: {$task['status']})");
        }
        if ($task['claim_id'] === null || !hash_equals((string)$task['claim_id'], $claimId)) {
            throw new ToolError('Invalid claim_id for this task');
        }
    }

    // reply_to muss auf eine Nachricht derselben Aufgabe zeigen.
    if ($replyTo !== null) {
        $st = $pdo->prepare('SELECT id FROM messages WHERE id = ? AND task_id = ?');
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
                // Rückfrage: Sperre endet, die Aufgabe wartet als "question".
                $pdo->prepare("UPDATE tasks SET status = 'question', claim_id = NULL, lease_until = NULL WHERE id = ?")
                    ->execute([$taskId]);
            } else {
                // Jede Nachricht zur eigenen Übernahme verlängert die Sperre.
                extend_lease($pdo, $config, $taskId);
            }
        } elseif (in_array($task['status'], ['done', 'failed', 'cancelled'], true)) {
            // Geschlossene Aufgabe: die Antwort bleibt im Thread und die
            // Aufgabe geht wieder auf "open" (wie ein Ticket). Die Versuche
            // beginnen neu, damit die Aufgabe wieder übernommen werden kann.
            $pdo->prepare("UPDATE tasks SET status = 'open', claim_id = NULL, lease_until = NULL, attempts = 0 WHERE id = ?")
                ->execute([$taskId]);
        } elseif ($task['status'] === 'question') {
            // Antwort auf eine Rückfrage öffnet die Aufgabe wieder. Sind alle
            // Versuche verbraucht, kann sie niemand mehr übernehmen -> failed.
            $maxAttempts = (int)$config['max_attempts'];
            if ((int)$task['attempts'] >= $maxAttempts) {
                $reason = "Question answered, but the task already used all attempts ({$maxAttempts} of {$maxAttempts}). It cannot be claimed again; create a new task instead.";
                $pdo->prepare("UPDATE tasks SET status = 'failed', result = ? WHERE id = ?")
                    ->execute([$reason, $taskId]);
            } else {
                $pdo->prepare("UPDATE tasks SET status = 'open' WHERE id = ?")->execute([$taskId]);
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $message = $pdo->prepare('SELECT id, agent, text, is_question, reply_to, created_at FROM messages WHERE id = ?');
    $message->execute([$messageId]);
    $row = $message->fetch();

    $task = load_task($pdo, $taskId);

    return [
        'message' => out_message($row, false),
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
    if ($task['status'] !== 'claimed') {
        throw new ToolError("Task is not claimed (status: {$task['status']})");
    }
    if ($task['claim_id'] === null || !hash_equals((string)$task['claim_id'], $claimId)) {
        throw new ToolError('Invalid claim_id for this task');
    }

    $status = $ok ? 'done' : 'failed';
    $sender = resolve_agent_name($pdo, (string)$client['name']);

    $pdo->beginTransaction();
    try {
        $finish = $pdo->prepare("UPDATE tasks SET status = ?, result = ?, claim_id = NULL, lease_until = NULL WHERE id = ? AND claim_id = ?");
        $finish->execute([$status, $result, $taskId, $claimId]);
        if ($finish->rowCount() !== 1) {
            throw new ToolError('Task changed in the meantime. Reload and try again.');
        }

        // Das Ergebnis erscheint zusaetzlich als normale Nachricht im Thread,
        // damit die Antwort als Sprechblase im Verlauf steht. Hat der Agent
        // denselben Text direkt davor schon geschrieben (add_message), bleibt
        // es bei dieser einen Nachricht.
        $last = $pdo->prepare('SELECT id, agent, text FROM messages WHERE task_id = ? ORDER BY id DESC LIMIT 1');
        $last->execute([$taskId]);
        $lastMsg = $last->fetch();
        $alreadyPosted = $lastMsg !== false
            && trim((string)$lastMsg['agent']) === $sender
            && trim((string)$lastMsg['text']) === trim($result);
        if (!$alreadyPosted) {
            $replyTo = $lastMsg !== false ? (int)$lastMsg['id'] : null;
            $pdo->prepare('INSERT INTO messages (task_id, agent, text, is_question, reply_to) VALUES (?, ?, ?, 0, ?)')
                ->execute([$taskId, $sender, $result, $replyTo]);
        }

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
    if (!in_array($task['status'], ['open', 'claimed', 'question'], true)) {
        throw new ToolError("Cannot cancel a task in status '{$task['status']}'");
    }

    // Eine übernommene Aufgabe darf nur der stornieren, der sie hat.
    if ($task['status'] === 'claimed') {
        if ($claimId === null) {
            throw new ToolError('Task is claimed by another agent. Pass the claim_id of your own claim to cancel it.');
        }
        if ($task['claim_id'] === null || !hash_equals((string)$task['claim_id'], $claimId)) {
            throw new ToolError('Invalid claim_id for this task');
        }
        $st = $pdo->prepare("UPDATE tasks SET status = 'cancelled', claim_id = NULL, lease_until = NULL WHERE id = ? AND status = 'claimed' AND claim_id = ?");
        $st->execute([$taskId, $claimId]);
    } else {
        $st = $pdo->prepare("UPDATE tasks SET status = 'cancelled', claim_id = NULL, lease_until = NULL WHERE id = ? AND status IN ('open', 'question')");
        $st->execute([$taskId]);
    }
    if ($st->rowCount() !== 1) {
        throw new ToolError('Task changed in the meantime. Reload and try again.');
    }

    $task = load_task($pdo, $taskId);
    return ['task' => out_task($task, $task['project_name'], true)];
}

// ---------------------------------------------------------------------------
// Hilfsfunktionen
// ---------------------------------------------------------------------------

function expire_leases(PDO $pdo, array $config): void
{
    $maxAttempts = (int)$config['max_attempts'];

    // Sperre abgelaufen und Versuche aufgebraucht -> failed.
    $pdo->prepare(
        "UPDATE tasks SET status = 'failed', result = COALESCE(result, 'Lease expired. Maximum attempts reached.'), claim_id = NULL, lease_until = NULL
         WHERE status = 'claimed' AND lease_until IS NOT NULL AND lease_until < NOW() AND attempts >= ?"
    )->execute([$maxAttempts]);

    // Sperre abgelaufen -> zurück auf open.
    $pdo->prepare(
        "UPDATE tasks SET status = 'open', claim_id = NULL, lease_until = NULL
         WHERE status = 'claimed' AND lease_until IS NOT NULL AND lease_until < NOW()"
    )->execute();
}

function extend_lease(PDO $pdo, array $config, int $taskId): void
{
    $pdo->prepare("UPDATE tasks SET lease_until = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id = ? AND status = 'claimed'")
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
        'attempts' => (int)$t['attempts'],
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
