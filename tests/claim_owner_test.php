<?php
declare(strict_types=1);

// Tests for claim ownership: claim_id is only returned to the token that owns
// the current claim, foreign tokens cannot finish, cancel, question or extend a
// foreign claim even with the claim_id, and recover_claim returns a lost own
// claim with an audit system line.
// Run against a test database: php tests/claim_owner_test.php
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
    'tokens' => [
        ['name' => 'web', 'hash' => '', 'can_delete' => true],
        ['name' => 'lokal', 'hash' => '', 'can_delete' => true],
    ],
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

/** @return list<array<string, mixed>> */
function system_messages(PDO $pdo, int $taskId): array
{
    $st = $pdo->prepare('SELECT id, agent, text FROM messages WHERE task_id = ? AND is_system = 1 ORDER BY id ASC');
    $st->execute([$taskId]);
    return $st->fetchAll();
}

function normal_message_count(PDO $pdo, int $taskId): int
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE task_id = ? AND is_system = 0 AND deleted_at IS NULL');
    $st->execute([$taskId]);
    return (int)$st->fetchColumn();
}

function new_task(string $key, string $title = 'Claim Owner Test'): int
{
    $task = tool('create_task', ['project' => 'website', 'title' => $title, 'body' => 'Bitte erledigen.', 'request_key' => $key]);
    return (int)$task['data']['task']['id'];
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
foreach (['attachments', 'agent_names', 'task_reads', 'messages', 'tasks', 'projects'] as $table) {
    $pdo->exec("TRUNCATE TABLE {$table}");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$pdo->exec("INSERT INTO agent_names (token_name, display_name) VALUES ('web', 'Buffy'), ('lokal', 'Buddy')");
tool('create_project', ['name' => 'website']);

$names = mcp_tool_names();
check('tool list has recover_claim', in_array('recover_claim', $names, true));

// --- claim_task records the owner -------------------------------------------
$tid = new_task('co-1');
$created = tool('get_task', ['task_id' => $tid], 'web');
check('unclaimed task has no claim_id for any token', $created['ok'] && ($created['data']['task']['claim_id'] ?? null) === null);
$claim = tool('claim_task', ['project' => 'website'], 'lokal');
$claimId = (string)$claim['data']['task']['claim_id'];
check('claim_task returns claim_id to the owner', $claim['ok'] && $claimId !== '' && (int)$claim['data']['task']['id'] === $tid, $claim['text']);
check('claim_task records claim_token', task_row($pdo, $tid)['claim_token'] === 'lokal', json_encode(task_row($pdo, $tid)));

// --- foreign token does not see claim_id ------------------------------------
$foreignGet = tool('get_task', ['task_id' => $tid], 'web');
check('foreign get_task succeeds', $foreignGet['ok'], $foreignGet['text']);
check('foreign get_task hides claim_id', array_key_exists('claim_id', $foreignGet['data']['task']) && $foreignGet['data']['task']['claim_id'] === null, $foreignGet['text']);
check('foreign get_task text does not contain claim_id', !str_contains($foreignGet['text'], $claimId));
$ownerGet = tool('get_task', ['task_id' => $tid], 'lokal');
check('owner get_task returns own claim_id', $ownerGet['ok'] && $ownerGet['data']['task']['claim_id'] === $claimId, $ownerGet['text']);

// list_tasks has no claim_id at all, not even for the owner.
$list = tool('list_tasks', ['project' => 'website'], 'lokal');
$listItem = null;
foreach (($list['data']['tasks'] ?? []) as $item) {
    if ((int)$item['id'] === $tid) {
        $listItem = $item;
    }
}
check('list_tasks has no claim_id for owner', $list['ok'] && $listItem !== null && !array_key_exists('claim_id', $listItem) && !str_contains($list['text'], $claimId), $list['text']);

// --- foreign add_message without claim works, response stays silent ---------
$foreignMsg = tool('add_message', ['task_id' => $tid, 'text' => 'Fremde Nachricht ohne Anspruch.'], 'web');
check('foreign add_message without claim works', $foreignMsg['ok'] && task_row($pdo, $tid)['status'] === 'in_progress', $foreignMsg['text']);
check('foreign add_message hides claim_id', ($foreignMsg['data']['task']['claim_id'] ?? null) === null && !str_contains($foreignMsg['text'], $claimId), $foreignMsg['text']);
$foreignMsgId = (int)$foreignMsg['data']['message']['id'];

// --- foreign token with the stolen claim_id cannot act ----------------------
$before = normal_message_count($pdo, $tid);
$foreignWithClaim = tool('add_message', ['task_id' => $tid, 'text' => 'Darf nicht.', 'claim_id' => $claimId], 'web');
check('foreign add_message with owner claim_id is rejected', !$foreignWithClaim['ok'] && normal_message_count($pdo, $tid) === $before, $foreignWithClaim['text']);
check('rejection mentions recover_claim', str_contains($foreignWithClaim['text'], 'recover_claim'));
$foreignWait = tool('set_waiting', ['task_id' => $tid, 'claim_id' => $claimId, 'question' => 'Darf nicht fragen.'], 'web');
check('foreign set_waiting with owner claim_id is rejected', !$foreignWait['ok'] && task_row($pdo, $tid)['status'] === 'in_progress', $foreignWait['text']);
$foreignFinish = tool('finish_task', ['task_id' => $tid, 'claim_id' => $claimId, 'ok' => true, 'result' => 'Fremd erledigt.'], 'web');
check('foreign finish_task with owner claim_id is rejected', !$foreignFinish['ok'] && task_row($pdo, $tid)['status'] === 'in_progress' && task_row($pdo, $tid)['result'] === null, $foreignFinish['text']);
$foreignCancel = tool('cancel_task', ['task_id' => $tid, 'claim_id' => $claimId], 'web');
check('foreign cancel_task with owner claim_id is rejected', !$foreignCancel['ok'] && task_row($pdo, $tid)['status'] === 'in_progress', $foreignCancel['text']);
$foreignExtend = tool('get_task', ['task_id' => $tid, 'claim_id' => $claimId], 'web');
check('foreign get_task with owner claim_id is rejected', !$foreignExtend['ok'] && str_contains($foreignExtend['text'], 'Invalid claim_id'), $foreignExtend['text']);
check('foreign attempts did not change the claim', task_row($pdo, $tid)['claim_id'] === $claimId && task_row($pdo, $tid)['claim_token'] === 'lokal');

// --- delete_message response hides claim_id too -----------------------------
$deleted = tool('delete_message', ['message_id' => $foreignMsgId, 'task_id' => $tid], 'web');
check('delete_message works for own message', $deleted['ok'], $deleted['text']);
check('delete_message hides foreign claim_id', ($deleted['data']['task']['claim_id'] ?? null) === null && !str_contains($deleted['text'], $claimId), $deleted['text']);

// --- owner can still do everything ------------------------------------------
$ownerMsg = tool('add_message', ['task_id' => $tid, 'text' => 'Eigene Nachricht.', 'claim_id' => $claimId], 'lokal');
check('owner add_message with claim works', $ownerMsg['ok'] && $ownerMsg['data']['task']['claim_id'] === $claimId, $ownerMsg['text']);
$ownerWait = tool('set_waiting', ['task_id' => $tid, 'claim_id' => $claimId, 'question' => 'Welche Farbe?', 'waiting_for' => 'Dev'], 'lokal');
check('owner set_waiting works', $ownerWait['ok'] && task_row($pdo, $tid)['status'] === 'waiting' && $ownerWait['data']['task']['claim_id'] === $claimId, $ownerWait['text']);

// --- answer_task is allowed for the other token but hides claim_id ----------
$answer = tool('answer_task', ['task_id' => $tid, 'text' => 'Blau, bitte.'], 'web');
check('foreign answer_task works', $answer['ok'] && task_row($pdo, $tid)['status'] === 'in_progress', $answer['text']);
check('answer_task hides claim_id from answering token', ($answer['data']['task']['claim_id'] ?? null) === null && !str_contains($answer['text'], $claimId), $answer['text']);
check('answer_task keeps owner and claim', task_row($pdo, $tid)['claim_id'] === $claimId && task_row($pdo, $tid)['claim_token'] === 'lokal');
$answerWithClaim = tool('get_task', ['task_id' => $tid, 'claim_id' => $claimId], 'lokal');
check('owner still sees own claim_id after answer', $answerWithClaim['ok'] && $answerWithClaim['data']['task']['claim_id'] === $claimId, $answerWithClaim['text']);

$ownerCancel = tool('cancel_task', ['task_id' => $tid, 'claim_id' => $claimId], 'lokal');
check('owner cancel_task with claim works', $ownerCancel['ok'] && task_row($pdo, $tid)['status'] === 'cancelled' && task_row($pdo, $tid)['claim_token'] === null, $ownerCancel['text']);

// Owner finish task (fresh task).
$tidFinish = new_task('co-2');
$claim2 = tool('claim_task', ['project' => 'website'], 'lokal');
$claimIdFinish = (string)$claim2['data']['task']['claim_id'];
$foreignFinish2 = tool('finish_task', ['task_id' => $tidFinish, 'claim_id' => $claimIdFinish, 'ok' => true, 'result' => 'Fremd.'], 'web');
check('foreign finish_task rejected on fresh claim', !$foreignFinish2['ok'] && task_row($pdo, $tidFinish)['status'] === 'in_progress');
$finish = tool('finish_task', ['task_id' => $tidFinish, 'claim_id' => $claimIdFinish, 'ok' => true, 'result' => 'Fertig.'], 'lokal');
check('owner finish_task works', $finish['ok'] && task_row($pdo, $tidFinish)['status'] === 'done' && task_row($pdo, $tidFinish)['claim_token'] === null, $finish['text']);

// --- recover_claim ----------------------------------------------------------
$tidRecover = new_task('co-3');
$claim3 = tool('claim_task', ['project' => 'website'], 'lokal');
$claimId3 = (string)$claim3['data']['task']['claim_id'];
$auditBefore = count(system_messages($pdo, $tidRecover));

$foreignRecover = tool('recover_claim', ['task_id' => $tidRecover], 'web');
check('foreign recover_claim is rejected', !$foreignRecover['ok'] && str_contains($foreignRecover['text'], 'another token'), $foreignRecover['text']);
check('foreign recover_claim leaks no claim_id', !str_contains($foreignRecover['text'], $claimId3));
check('foreign recover_claim writes no audit line', count(system_messages($pdo, $tidRecover)) === $auditBefore);

$ownerRecover = tool('recover_claim', ['task_id' => $tidRecover], 'lokal');
check('owner recover_claim returns own claim_id', $ownerRecover['ok'] && $ownerRecover['data']['task']['claim_id'] === $claimId3, $ownerRecover['text']);
$audit = system_messages($pdo, $tidRecover);
$lastAudit = $audit[count($audit) - 1] ?? null;
check('recover_claim writes audit system line', count($audit) === $auditBefore + 1 && $lastAudit !== null && $lastAudit['text'] === 'Übernahme wiederhergestellt' && $lastAudit['agent'] === 'Buddy', json_encode($audit));

$ownerWait3 = tool('set_waiting', ['task_id' => $tidRecover, 'claim_id' => $claimId3, 'question' => 'Warten?'], 'lokal');
check('owner can continue with recovered claim_id', $ownerWait3['ok'] && task_row($pdo, $tidRecover)['status'] === 'waiting', $ownerWait3['text']);
$foreignRecoverWaiting = tool('recover_claim', ['task_id' => $tidRecover], 'web');
check('foreign recover_claim on waiting task is rejected', !$foreignRecoverWaiting['ok'] && !str_contains($foreignRecoverWaiting['text'], $claimId3));
$ownerRecoverWaiting = tool('recover_claim', ['task_id' => $tidRecover], 'lokal');
check('owner recover_claim works while waiting', $ownerRecoverWaiting['ok'] && $ownerRecoverWaiting['data']['task']['claim_id'] === $claimId3 && $ownerRecoverWaiting['data']['task']['status'] === 'waiting', $ownerRecoverWaiting['text']);

$answerWaiting = tool('answer_task', ['task_id' => $tidRecover, 'text' => 'Ja.'], 'web');
check('answer_task on waiting task hides claim_id', $answerWaiting['ok'] && ($answerWaiting['data']['task']['claim_id'] ?? null) === null && !str_contains($answerWaiting['text'], $claimId3), $answerWaiting['text']);
$finishRecovered = tool('finish_task', ['task_id' => $tidRecover, 'claim_id' => $claimId3, 'ok' => true, 'result' => 'Erledigt.'], 'lokal');
check('finish_task works after recovery', $finishRecovered['ok'] && task_row($pdo, $tidRecover)['status'] === 'done', $finishRecovered['text']);

// No active claim -> nothing to recover.
$tidOpen = new_task('co-4');
$recoverOpen = tool('recover_claim', ['task_id' => $tidOpen], 'lokal');
check('recover_claim on open task is rejected', !$recoverOpen['ok'] && str_contains($recoverOpen['text'], 'no active claim'), $recoverOpen['text']);
$recoverDone = tool('recover_claim', ['task_id' => $tidRecover], 'lokal');
check('recover_claim on done task is rejected', !$recoverDone['ok'] && str_contains($recoverDone['text'], 'no active claim'), $recoverDone['text']);
tool('cancel_task', ['task_id' => $tidOpen], 'lokal');

// Expired lease -> claim is gone, recovery is rejected.
$tidExpire = new_task('co-5');
$claimExpire = tool('claim_task', ['project' => 'website'], 'lokal');
check('claim_task picks the new task (co-5)', $claimExpire['ok'] && (int)$claimExpire['data']['task']['id'] === $tidExpire, $claimExpire['text']);
$claimIdExpire = (string)$claimExpire['data']['task']['claim_id'];
$pdo->prepare("UPDATE tasks SET lease_until = '2020-01-01 00:00:00' WHERE id = ?")->execute([$tidExpire]);
$recoverExpired = tool('recover_claim', ['task_id' => $tidExpire], 'lokal');
check('recover_claim after lease expiry is rejected', !$recoverExpired['ok'] && task_row($pdo, $tidExpire)['status'] === 'open' && task_row($pdo, $tidExpire)['claim_id'] === null, $recoverExpired['text']);
check('expired recover leaks no claim_id', !str_contains($recoverExpired['text'], $claimIdExpire));
tool('cancel_task', ['task_id' => $tidExpire], 'lokal');

// --- legacy claim without claim_token ---------------------------------------
$tidLegacy = new_task('co-6');
$claimLegacy = tool('claim_task', ['project' => 'website'], 'lokal');
check('claim_task picks the new task (co-6)', $claimLegacy['ok'] && (int)$claimLegacy['data']['task']['id'] === $tidLegacy, $claimLegacy['text']);
$claimIdLegacy = (string)$claimLegacy['data']['task']['claim_id'];
$pdo->prepare('UPDATE tasks SET claim_token = NULL WHERE id = ?')->execute([$tidLegacy]);
$legacyGetForeign = tool('get_task', ['task_id' => $tidLegacy], 'web');
check('legacy claim_id is hidden from foreign tokens', ($legacyGetForeign['data']['task']['claim_id'] ?? null) === null && !str_contains($legacyGetForeign['text'], $claimIdLegacy), $legacyGetForeign['text']);
$legacyGetOwner = tool('get_task', ['task_id' => $tidLegacy, 'claim_id' => $claimIdLegacy], 'lokal');
check('legacy claim still works with existing claim_id', $legacyGetOwner['ok'] && ($legacyGetOwner['data']['task']['claim_id'] ?? null) === null, $legacyGetOwner['text']);
$legacyRecover = tool('recover_claim', ['task_id' => $tidLegacy], 'lokal');
check('recover_claim rejects legacy claim without owner', !$legacyRecover['ok'] && str_contains($legacyRecover['text'], 'without a recorded owner') && !str_contains($legacyRecover['text'], $claimIdLegacy), $legacyRecover['text']);
$legacyFinish = tool('finish_task', ['task_id' => $tidLegacy, 'claim_id' => $claimIdLegacy, 'ok' => true, 'result' => 'Legacy fertig.'], 'lokal');
check('legacy claim can still be finished with its claim_id', $legacyFinish['ok'] && task_row($pdo, $tidLegacy)['status'] === 'done', $legacyFinish['text']);

// --- migration is idempotent and backfills waiting_by -----------------------
$tidWait = new_task('co-7');
$claimWait = tool('claim_task', ['project' => 'website'], 'lokal');
check('claim_task picks the new task (co-7)', $claimWait['ok'] && (int)$claimWait['data']['task']['id'] === $tidWait, $claimWait['text']);
$claimIdWait = (string)$claimWait['data']['task']['claim_id'];
tool('set_waiting', ['task_id' => $tidWait, 'claim_id' => $claimIdWait, 'question' => 'Migration?', 'waiting_for' => 'Dev'], 'lokal');
$pdo->prepare('UPDATE tasks SET claim_token = NULL WHERE id = ?')->execute([$tidWait]);
$taskCountBefore = (int)$pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn();
$pdo->exec('ALTER TABLE tasks DROP COLUMN claim_token');
$migration = __DIR__ . '/../migrations/2027-01-02-task-claim-owner.sql';
run_migration($pdo, $migration);
$colCount = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks' AND COLUMN_NAME = 'claim_token'")->fetchColumn();
check('migration adds claim_token', $colCount === 1);
check('migration backfills waiting claim from waiting_by', task_row($pdo, $tidWait)['claim_token'] === 'lokal', json_encode(task_row($pdo, $tidWait)));
check('migration keeps all tasks', (int)$pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn() === $taskCountBefore);
run_migration($pdo, $migration);
$colCount2 = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks' AND COLUMN_NAME = 'claim_token'")->fetchColumn();
check('migration can run twice', $colCount2 === 1 && task_row($pdo, $tidWait)['claim_token'] === 'lokal');

echo "claim owner tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
