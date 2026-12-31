<?php
declare(strict_types=1);

// Tests for deleting single messages: MCP delete_message, soft delete,
// hiding in get_task and list_tasks, foreign message rejection, deleting a
// question and an answer, and the idempotent migration.
// Run against a test database: php tests/delete_message_test.php
// Env: BOARD_TEST_DB_HOST, BOARD_TEST_DB_PORT, BOARD_TEST_DB_NAME,
//      BOARD_TEST_DB_USER, BOARD_TEST_DB_PASS.

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/../tools.php';

$config = [
    'db' => [
        'host' => getenv('BOARD_TEST_DB_HOST') ?: '127.0.0.1',
        'port' => (int)(getenv('BOARD_TEST_DB_PORT') ?: 3307),
        'name' => getenv('BOARD_TEST_DB_NAME') ?: 'agent_board',
        'user' => getenv('BOARD_TEST_DB_USER') ?: 'agent_board',
        'pass' => getenv('BOARD_TEST_DB_PASS') ?: 'test-pass',
        'charset' => 'utf8mb4',
    ],
    'tokens' => [['name' => 'web', 'can_delete' => true], ['name' => 'lokal']],
    'lease_minutes' => 15,
    'max_attempts' => 3,
    'max_text_length' => 20000,
];

$pdo = db($config);
$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
    } else {
        $failed++;
        echo "FAIL: {$name}" . ($detail !== '' ? ' -- ' . substr($detail, 0, 400) : '') . "\n";
    }
}

/** @return array{ok: bool, data: mixed, text: string} */
function tool(string $name, array $args, string $client = 'web'): array
{
    global $config;
    $res = mcp_call_tool($config, ['name' => $client], $name, $args);
    return [
        'ok' => !$res['isError'],
        'data' => json_decode($res['text'], true),
        'text' => $res['text'],
    ];
}

function task_row(PDO $pdo, int $taskId): array
{
    $st = $pdo->prepare('SELECT * FROM tasks WHERE id = ?');
    $st->execute([$taskId]);
    return $st->fetch();
}

function message_row(PDO $pdo, int $messageId): array
{
    $st = $pdo->prepare('SELECT * FROM messages WHERE id = ?');
    $st->execute([$messageId]);
    return $st->fetch();
}

function task_item(array $list, int $taskId): ?array
{
    foreach (($list['tasks'] ?? []) as $task) {
        if ((int)$task['id'] === $taskId) {
            return $task;
        }
    }
    return null;
}

function message_ids(array $get): array
{
    $ids = [];
    foreach (($get['messages'] ?? []) as $msg) {
        $ids[] = (int)$msg['id'];
    }
    return $ids;
}

function run_migration(PDO $pdo, string $file): void
{
    $sql = (string)file_get_contents($file);
    $lines = preg_split('/\R/', $sql) ?: [];
    $clean = '';
    foreach ($lines as $line) {
        if (str_starts_with(ltrim($line), '--')) {
            continue;
        }
        $clean .= $line . "\n";
    }
    foreach (explode(';', $clean) as $stmt) {
        $stmt = trim($stmt);
        if ($stmt !== '') {
            $pdo->exec($stmt);
        }
    }
}

// --- fixtures ---------------------------------------------------------------
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['agent_names', 'task_reads', 'messages', 'tasks', 'projects'] as $table) {
    $pdo->exec("TRUNCATE TABLE {$table}");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$pdo->exec("INSERT INTO agent_names (token_name, display_name) VALUES ('web', 'Buffy'), ('lokal', 'Buddy')");
tool('create_project', ['name' => 'main']);

// --- delete own message, hide it from get_task and list_tasks ----------------
$created = tool('create_task', ['project' => 'main', 'title' => 'Order thread', 'body' => 'Body', 'request_key' => 'del-own-1']);
$tid = (int)$created['data']['task']['id'];
$own = tool('add_message', ['task_id' => $tid, 'text' => 'SECRET-ORDER-ONE'], 'web');
$mid = (int)$own['data']['message']['id'];
// Give the message a distinct old timestamp so a leak is easy to see.
$pdo->exec("UPDATE messages SET created_at = '2020-01-02 03:04:05' WHERE id = {$mid}");

$before = tool('get_task', ['task_id' => $tid], 'web');
check('deleted message is visible before delete', str_contains($before['text'], 'SECRET-ORDER-ONE') && in_array($mid, message_ids($before['data']), true));
$beforeList = tool('list_tasks', ['project' => 'main'], 'lokal');
$beforeItem = task_item($beforeList['data'], $tid);
check('new_messages counts message before delete', $beforeItem !== null && (int)$beforeItem['new_messages'] === 1 && $beforeItem['last_message_by'] === 'Buffy', (string)json_encode($beforeItem));

$del = tool('delete_message', ['message_id' => $mid], 'web');
check('own message delete succeeds', $del['ok'] && ($del['data']['deleted'] ?? false) === true && (int)($del['data']['message_id'] ?? 0) === $mid && (int)($del['data']['task_id'] ?? 0) === $tid, $del['text']);
$row = message_row($pdo, $mid);
check('soft delete sets deleted_at and deleted_by and keeps row', $row['deleted_at'] !== null && $row['deleted_by'] === 'Buffy' && $row['text'] === 'SECRET-ORDER-ONE', json_encode($row));

$after = tool('get_task', ['task_id' => $tid], 'lokal');
check('get_task hides deleted message', $after['ok'] && !in_array($mid, message_ids($after['data']), true) && !str_contains($after['text'], 'SECRET-ORDER-ONE'), $after['text']);
check('get_task hides deleted timestamp', !str_contains($after['text'], '2020-01-02 03:04:05'));
$sys = null;
foreach ($after['data']['messages'] as $m) {
    if (!empty($m['is_system']) && $m['text'] === 'Nachricht gelöscht') {
        $sys = $m;
    }
}
check('deletion writes system line without text', $sys !== null && $sys['agent'] === 'Buffy' && $sys['text'] === 'Nachricht gelöscht');

$afterList = tool('list_tasks', ['project' => 'main'], 'lokal');
$afterItem = task_item($afterList['data'], $tid);
check('deleted message not counted in new_messages', $afterList['ok'] && $afterItem !== null && (int)$afterItem['new_messages'] === 0 && $afterItem['last_message_by'] === null, (string)json_encode($afterItem));
check('list_tasks raw response hides deleted wording', !str_contains($afterList['text'], 'SECRET-ORDER-ONE'));
$newForMe = tool('list_tasks', ['project' => 'main', 'new_for_me' => true], 'lokal');
check('new_for_me skips thread with only deleted message', task_item($newForMe['data'], $tid) === null, $newForMe['text']);

$visible = tool('add_message', ['task_id' => $tid, 'text' => 'VISIBLE-AFTER-DELETE'], 'lokal');
$visibleId = (int)$visible['data']['message']['id'];
$listWeb = tool('list_tasks', ['project' => 'main'], 'web');
$itemWeb = task_item($listWeb['data'], $tid);
check('last sender ignores deleted message', $itemWeb !== null && $itemWeb['last_message_by'] === 'Buddy' && (int)$itemWeb['new_messages'] >= 1, (string)json_encode($itemWeb));
check('list_tasks still hides deleted wording with newer message', !str_contains($listWeb['text'], 'SECRET-ORDER-ONE'));

// --- token permission flag: Buddy has no delete right -----------------------
$buddyMsg = tool('add_message', ['task_id' => $tid, 'text' => 'BUDDY-OWN-NO-DELETE'], 'lokal');
$buddyMsgId = (int)$buddyMsg['data']['message']['id'];
$buddyDelete = tool('delete_message', ['message_id' => $buddyMsgId], 'lokal');
check('token without can_delete is rejected even for own message', !$buddyDelete['ok'] && str_contains($buddyDelete['text'], 'delete not permitted for this token'), $buddyDelete['text']);
check('rejected token delete keeps message', message_row($pdo, $buddyMsgId)['deleted_at'] === null && str_contains(tool('get_task', ['task_id' => $tid], 'web')['text'], 'BUDDY-OWN-NO-DELETE'));
$buddyForeign = tool('delete_message', ['message_id' => $mid], 'lokal');
check('token without can_delete gets permission error for foreign message too', !$buddyForeign['ok'] && str_contains($buddyForeign['text'], 'delete not permitted for this token'), $buddyForeign['text']);

// --- foreign messages, wrong task, system lines, invalid input --------------
$protected = tool('add_message', ['task_id' => $tid, 'text' => 'BUDDY-PROTECTED'], 'lokal');
$protectedId = (int)$protected['data']['message']['id'];
$foreign = tool('delete_message', ['message_id' => $protectedId], 'web');
check('foreign message delete is rejected', !$foreign['ok'] && str_contains($foreign['text'], 'own messages'), $foreign['text']);
check('foreign rejection keeps message', message_row($pdo, $protectedId)['deleted_at'] === null && str_contains(tool('get_task', ['task_id' => $tid], 'web')['text'], 'BUDDY-PROTECTED'));

$other = tool('create_task', ['project' => 'main', 'title' => 'Other task', 'body' => 'Body', 'request_key' => 'del-own-2']);
$otherTid = (int)$other['data']['task']['id'];
$wrongTask = tool('delete_message', ['task_id' => $otherTid, 'message_id' => $protectedId], 'web');
check('wrong task_id is rejected', !$wrongTask['ok'] && str_contains($wrongTask['text'], 'does not belong to task'), $wrongTask['text']);
check('wrong task rejection keeps message', message_row($pdo, $protectedId)['deleted_at'] === null);
$ownTaskMsg = tool('add_message', ['task_id' => $tid, 'text' => 'OWN-WITH-TASK'], 'web');
$ownTaskMsgId = (int)$ownTaskMsg['data']['message']['id'];
$withTask = tool('delete_message', ['task_id' => $tid, 'message_id' => $ownTaskMsgId], 'web');
check('task_id plus message_id deletes own message', $withTask['ok'] && message_row($pdo, $ownTaskMsgId)['deleted_at'] !== null, $withTask['text']);
check('foreign message stayed undeleted', message_row($pdo, $protectedId)['deleted_at'] === null);

$already = tool('delete_message', ['message_id' => $mid], 'web');
check('already deleted message is rejected clearly', !$already['ok'] && str_contains($already['text'], 'already deleted'), $already['text']);
$unknown = tool('delete_message', ['message_id' => 999999], 'web');
check('unknown message is rejected clearly', !$unknown['ok'] && str_contains($unknown['text'], 'Unknown message'), $unknown['text']);
$missing = tool('delete_message', [], 'web');
check('missing message_id is rejected', !$missing['ok'] && str_contains($missing['text'], 'message_id'), $missing['text']);

$systemLine = $pdo->query("SELECT id FROM messages WHERE task_id = {$tid} AND is_system = 1 ORDER BY id DESC LIMIT 1")->fetchColumn();
$sysDel = tool('delete_message', ['message_id' => (int)$systemLine], 'web');
check('system message delete is rejected', !$sysDel['ok'] && str_contains($sysDel['text'], 'System messages'), $sysDel['text']);
check('system message stays visible', message_row($pdo, (int)$systemLine)['deleted_at'] === null);

// --- delete a question on a waiting task ------------------------------------
tool('create_project', ['name' => 'qproj']);
$qt = tool('create_task', ['project' => 'qproj', 'title' => 'Question task', 'body' => 'Body', 'request_key' => 'del-q-1']);
$qtid = (int)$qt['data']['task']['id'];
$qc = tool('claim_task', ['project' => 'qproj'], 'web');
$claimId = (string)$qc['data']['task']['claim_id'];
$q = tool('set_waiting', ['task_id' => $qtid, 'claim_id' => $claimId, 'question' => 'SECRET-QUESTION', 'waiting_for' => 'Dev'], 'web');
$qid = (int)$q['data']['message']['id'];
$waitingList = tool('list_tasks', ['project' => 'qproj', 'status' => 'waiting'], 'web');
check('question puts task in waiting', task_row($pdo, $qtid)['status'] === 'waiting' && task_item($waitingList['data'], $qtid) !== null);

$qDel = tool('delete_message', ['message_id' => $qid], 'web');
check('own question delete succeeds', $qDel['ok'] && ($qDel['data']['deleted'] ?? false) === true, $qDel['text']);
$qtRow = task_row($pdo, $qtid);
check('deleting waiting question clears waiting state', $qtRow['status'] === 'in_progress' && $qtRow['claim_id'] === $claimId && $qtRow['waiting_since'] === null && $qtRow['waiting_for'] === null && $qtRow['waiting_by'] === null && $qtRow['lease_until'] > date('Y-m-d H:i:s'), json_encode($qtRow));
$qGet = tool('get_task', ['task_id' => $qtid], 'web');
check('deleted question is gone from thread', !in_array($qid, message_ids($qGet['data']), true) && !str_contains($qGet['text'], 'SECRET-QUESTION'), $qGet['text']);
$waitingAfter = tool('list_tasks', ['project' => 'qproj', 'status' => 'waiting'], 'web');
check('task is no longer listed as waiting', task_item($waitingAfter['data'], $qtid) === null, $waitingAfter['text']);
$qFinish = tool('finish_task', ['task_id' => $qtid, 'claim_id' => $claimId, 'ok' => true, 'result' => 'Finished after question delete'], 'web');
check('same claim can finish after question delete', $qFinish['ok'] && $qFinish['data']['task']['status'] === 'done', $qFinish['text']);

// A waiting task without a claim returns to open when its question is deleted.
tool('create_project', ['name' => 'qproj2']);
$q2t = tool('create_task', ['project' => 'qproj2', 'title' => 'Question no claim', 'body' => 'Body', 'request_key' => 'del-q-2']);
$q2tid = (int)$q2t['data']['task']['id'];
$q2c = tool('claim_task', ['project' => 'qproj2'], 'web');
$q2 = tool('set_waiting', ['task_id' => $q2tid, 'claim_id' => (string)$q2c['data']['task']['claim_id'], 'question' => 'Question without claim later'], 'web');
$q2id = (int)$q2['data']['message']['id'];
$pdo->exec("UPDATE tasks SET claim_id = NULL WHERE id = {$q2tid}");
$q2Del = tool('delete_message', ['message_id' => $q2id], 'web');
$q2Row = task_row($pdo, $q2tid);
check('deleting question without claim returns task to open', $q2Del['ok'] && $q2Row['status'] === 'open' && $q2Row['waiting_since'] === null && $q2Row['waiting_for'] === null && $q2Row['waiting_by'] === null && $q2Row['lease_until'] === null, json_encode($q2Row));

// --- delete an answer (reply_to) --------------------------------------------
tool('create_project', ['name' => 'aproj']);
$at = tool('create_task', ['project' => 'aproj', 'title' => 'Answer task', 'body' => 'Body', 'request_key' => 'del-a-1']);
$atid = (int)$at['data']['task']['id'];
$ac = tool('claim_task', ['project' => 'aproj'], 'lokal');
$aClaim = (string)$ac['data']['task']['claim_id'];
$aq = tool('set_waiting', ['task_id' => $atid, 'claim_id' => $aClaim, 'question' => 'Question for answer', 'waiting_for' => 'Buffy'], 'lokal');
$aqid = (int)$aq['data']['message']['id'];
$ans = tool('answer_task', ['task_id' => $atid, 'text' => 'SECRET-ANSWER'], 'web');
$ansId = (int)$ans['data']['message']['id'];
$getAns = tool('get_task', ['task_id' => $atid], 'lokal');
$questionBefore = null;
foreach ($getAns['data']['messages'] as $m) {
    if ((int)$m['id'] === $aqid) {
        $questionBefore = $m;
    }
}
check('answer refers to question and marks it answered', $ans['ok'] && (int)$ans['data']['message']['reply_to'] === $aqid && $questionBefore !== null && $questionBefore['answered'] === true, json_encode($questionBefore));

$ansDel = tool('delete_message', ['task_id' => $atid, 'message_id' => $ansId], 'web');
check('own answer delete succeeds', $ansDel['ok'] && ($ansDel['data']['deleted'] ?? false) === true, $ansDel['text']);
$atRow = task_row($pdo, $atid);
check('deleting answer keeps task status and claim', $atRow['status'] === 'in_progress' && $atRow['claim_id'] === $aClaim, json_encode($atRow));
$afterAns = tool('get_task', ['task_id' => $atid], 'lokal');
$questionAfter = null;
foreach ($afterAns['data']['messages'] as $m) {
    if ((int)$m['id'] === $aqid) {
        $questionAfter = $m;
    }
}
check('deleted answer is gone and question is unanswered again', !in_array($ansId, message_ids($afterAns['data']), true) && !str_contains($afterAns['text'], 'SECRET-ANSWER') && $questionAfter !== null && $questionAfter['answered'] === false, $afterAns['text']);
$replyDeleted = tool('add_message', ['task_id' => $atid, 'text' => 'Reply to deleted', 'reply_to' => $ansId], 'web');
check('reply_to a deleted message is rejected', !$replyDeleted['ok'] && str_contains($replyDeleted['text'], 'Unknown message'), $replyDeleted['text']);
$newAns = tool('add_message', ['task_id' => $atid, 'text' => 'New answer', 'reply_to' => $aqid], 'web');
check('question can still be answered after answer delete', $newAns['ok'] && $newAns['data']['message']['reply_to'] === $aqid, $newAns['text']);
$finishAns = tool('finish_task', ['task_id' => $atid, 'claim_id' => $aClaim, 'ok' => true, 'result' => 'Done after answer delete'], 'lokal');
check('task finishes after answer delete and new answer', $finishAns['ok'] && $finishAns['data']['task']['status'] === 'done', $finishAns['text']);

// --- deleting the result message removes the result wording -----------------
tool('create_project', ['name' => 'rproj']);
$rt = tool('create_task', ['project' => 'rproj', 'title' => 'Result task', 'body' => 'Body', 'request_key' => 'del-r-1']);
$rtid = (int)$rt['data']['task']['id'];
$rc = tool('claim_task', ['project' => 'rproj'], 'web');
$rClaim = (string)$rc['data']['task']['claim_id'];
$rf = tool('finish_task', ['task_id' => $rtid, 'claim_id' => $rClaim, 'ok' => true, 'result' => 'SECRET-RESULT'], 'web');
$rMsgId = (int)$pdo->query("SELECT id FROM messages WHERE task_id = {$rtid} AND is_system = 0 ORDER BY id DESC LIMIT 1")->fetchColumn();
$rDel = tool('delete_message', ['message_id' => $rMsgId], 'web');
$rGet = tool('get_task', ['task_id' => $rtid], 'web');
check('deleting result message clears task result and hides wording', $rDel['ok'] && task_row($pdo, $rtid)['status'] === 'done' && task_row($pdo, $rtid)['result'] === null && !str_contains($rGet['text'], 'SECRET-RESULT'), $rGet['text']);

// --- migration is idempotent and keeps data ----------------------------------
$migration = __DIR__ . '/../migrations/2026-12-31-message-delete.sql';
$hasColumn = static function (PDO $pdo, string $column): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages' AND COLUMN_NAME = ?");
    $st->execute([$column]);
    return (int)$st->fetchColumn() > 0;
};
$pdo->exec('ALTER TABLE messages DROP COLUMN deleted_at, DROP COLUMN deleted_by');
check('old schema has no delete columns', !$hasColumn($pdo, 'deleted_at') && !$hasColumn($pdo, 'deleted_by'));
$beforeMessages = (int)$pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn();
run_migration($pdo, $migration);
run_migration($pdo, $migration);
check('migration adds delete columns', $hasColumn($pdo, 'deleted_at') && $hasColumn($pdo, 'deleted_by'));
check('migration keeps messages and text', (int)$pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn() === $beforeMessages && (string)$pdo->query("SELECT text FROM messages WHERE id = {$mid}")->fetchColumn() === 'SECRET-ORDER-ONE');

echo "Delete message tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
