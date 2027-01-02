<?php
declare(strict_types=1);

// Tests for the status model: claim (in_progress), set_waiting, answer_task,
// finish_task from waiting, cancel, lease expiry and rights.
// Run against a test database: php tests/status_test.php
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
    'tokens' => [],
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

/** @return list<array<string, mixed>> */
function thread(PDO $pdo, int $taskId, bool $system = false): array
{
    $st = $pdo->prepare('SELECT id, agent, text, is_question, reply_to, is_system FROM messages WHERE task_id = ? AND is_system = ? ORDER BY id ASC');
    $st->execute([$taskId, $system ? 1 : 0]);
    return $st->fetchAll();
}

function task_row(PDO $pdo, int $taskId): array
{
    $st = $pdo->prepare('SELECT * FROM tasks WHERE id = ?');
    $st->execute([$taskId]);
    return $st->fetch();
}

function new_task(PDO $pdo, string $key, string $title = 'Status Test'): int
{
    global $config;
    $task = tool('create_task', ['project' => 'website', 'title' => $title, 'body' => 'Bitte alles fertig machen.', 'request_key' => $key]);
    return (int)$task['data']['task']['id'];
}

// --- fixtures ---------------------------------------------------------------
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['agent_names', 'task_reads', 'messages', 'tasks', 'projects'] as $table) {
    $pdo->exec("TRUNCATE TABLE {$table}");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

$pdo->exec("INSERT INTO agent_names (token_name, display_name) VALUES ('web', 'Buffy'), ('lokal', 'Buddy')");
$project = tool('create_project', ['name' => 'website']);
check('create project', $project['ok']);

// --- tool list --------------------------------------------------------------
$names = mcp_tool_names();
check('tool list has 17 tools', count($names) === 17, json_encode($names));
check('tool list has delete_message, set_waiting, answer_task and recover_claim', in_array('delete_message', $names, true) && in_array('set_waiting', $names, true) && in_array('answer_task', $names, true) && in_array('recover_claim', $names, true));
check('tool list has attachment tools', in_array('create_attachment', $names, true) && in_array('list_attachments', $names, true) && in_array('download_attachment', $names, true) && in_array('delete_attachment', $names, true));
check('status list has new values', mcp_task_statuses() === ['open', 'in_progress', 'waiting', 'done', 'failed', 'cancelled'], json_encode(mcp_task_statuses()));

// --- create -> open, claim -> in_progress -----------------------------------
$tid = new_task($pdo, 'st-1', 'Wartet auf Antwort');
check('new task is open', task_row($pdo, $tid)['status'] === 'open');
$claim = tool('claim_task', ['project' => 'website'], 'lokal');
$claimId = (string)$claim['data']['task']['claim_id'];
check('claim sets in_progress', $claim['data']['task']['status'] === 'in_progress' && $claimId !== '', $claim['text']);
$sys = thread($pdo, $tid, true);
check('claim writes system line', count($sys) === 1 && $sys[0]['text'] === 'übernommen' && $sys[0]['agent'] === 'Buddy');

// --- set_waiting ------------------------------------------------------------
$wrongClaim = tool('set_waiting', ['task_id' => $tid, 'claim_id' => 'falsch', 'question' => 'Darf nicht.'], 'lokal');
check('set_waiting rejects wrong claim', !$wrongClaim['ok'] && task_row($pdo, $tid)['status'] === 'in_progress');
$wrongStatus = tool('set_waiting', ['task_id' => $tid, 'claim_id' => $claimId, 'question' => ''], 'lokal');
check('set_waiting rejects empty question', !$wrongStatus['ok']);
$wait = tool('set_waiting', ['task_id' => $tid, 'claim_id' => $claimId, 'question' => 'Soll ich die Domain auch umstellen?', 'waiting_for' => 'Dev'], 'lokal');
check('set_waiting succeeds', $wait['ok'] && $wait['data']['task']['status'] === 'waiting', $wait['text']);
$row = task_row($pdo, $tid);
check('waiting columns set', $row['status'] === 'waiting' && $row['waiting_since'] !== null && $row['waiting_for'] === 'Dev' && $row['waiting_by'] === 'lokal' && $row['claim_id'] === $claimId && $row['lease_until'] === null);
$msgs = thread($pdo, $tid);
$qMsg = $msgs[count($msgs) - 1] ?? null;
check('question is in the thread', $qMsg !== null && $qMsg['is_question'] == 1 && $qMsg['agent'] === 'Buddy' && $qMsg['text'] === 'Soll ich die Domain auch umstellen?');
$sys = thread($pdo, $tid, true);
check('waiting writes system line', count($sys) === 2 && $sys[1]['text'] === 'wartet auf Antwort' && $sys[1]['agent'] === 'Buddy');
$again = tool('set_waiting', ['task_id' => $tid, 'claim_id' => $claimId, 'question' => 'Noch einmal?'], 'lokal');
check('set_waiting rejected while already waiting', !$again['ok']);

// --- finish_task from waiting is rejected -----------------------------------
$msgsBefore = count(thread($pdo, $tid));
$sysBefore = count(thread($pdo, $tid, true));
$finishWaiting = tool('finish_task', ['task_id' => $tid, 'claim_id' => $claimId, 'ok' => true, 'result' => 'Heimlich fertig.'], 'lokal');
check('finish_task from waiting is rejected', !$finishWaiting['ok'] && str_contains($finishWaiting['text'], 'waiting for an answer'), $finishWaiting['text']);
check('rejected finish leaves waiting state', task_row($pdo, $tid)['status'] === 'waiting' && task_row($pdo, $tid)['result'] === null);
check('rejected finish writes no messages', count(thread($pdo, $tid)) === $msgsBefore && count(thread($pdo, $tid, true)) === $sysBefore);

// --- answer_task rights -----------------------------------------------------
$selfAnswer = tool('answer_task', ['task_id' => $tid, 'text' => 'Ich antworte mir selbst.'], 'lokal');
check('waiting agent cannot answer itself', !$selfAnswer['ok'] && str_contains($selfAnswer['text'], 'waiting agent cannot answer'), $selfAnswer['text']);
check('self answer changes nothing', task_row($pdo, $tid)['status'] === 'waiting' && count(thread($pdo, $tid)) === $msgsBefore);
$spoof = tool('answer_task', ['task_id' => $tid, 'text' => 'Ich bin Dev.', 'from' => 'Dev'], 'lokal');
check('waiting agent cannot answer even with from', !$spoof['ok'] && task_row($pdo, $tid)['status'] === 'waiting');

// --- answer_task from the other token returns to in_progress ----------------
$answer = tool('answer_task', ['task_id' => $tid, 'text' => 'Ja, bitte auch die Domain umstellen.'], 'web');
check('answer_task succeeds for other token', $answer['ok'] && $answer['data']['task']['status'] === 'in_progress', $answer['text']);
$row = task_row($pdo, $tid);
check('answer clears waiting columns', $row['status'] === 'in_progress' && $row['waiting_since'] === null && $row['waiting_for'] === null && $row['waiting_by'] === null);
check('answer keeps claim_id and renews lease', $row['claim_id'] === $claimId && $row['lease_until'] !== null && $row['lease_until'] > date('Y-m-d H:i:s'), (string)$row['lease_until']);
$msgs = thread($pdo, $tid);
$ansMsg = $msgs[count($msgs) - 1] ?? null;
$qId = $qMsg !== null ? (int)$qMsg['id'] : 0;
check('answer is in the thread as reply to the question', $ansMsg !== null && $ansMsg['agent'] === 'Buffy' && $ansMsg['reply_to'] !== null && (int)$ansMsg['reply_to'] === $qId && $ansMsg['is_question'] == 0);
$sys = thread($pdo, $tid, true);
check('answer writes system line', count($sys) === 3 && $sys[2]['text'] === 'Antwort erhalten' && $sys[2]['agent'] === 'Buffy');
$answerAgain = tool('answer_task', ['task_id' => $tid, 'text' => 'Noch eine Antwort.'], 'web');
check('answer_task rejected when not waiting', !$answerAgain['ok'] && str_contains($answerAgain['text'], 'not waiting'));

// --- finish_task works again after the answer -------------------------------
$finish = tool('finish_task', ['task_id' => $tid, 'claim_id' => $claimId, 'ok' => true, 'result' => 'Domain und alles andere umgestellt.'], 'lokal');
check('finish_task succeeds after answer', $finish['ok'] && $finish['data']['task']['status'] === 'done', $finish['text']);
$sys = thread($pdo, $tid, true);
check('finish writes done system line', count($sys) === 4 && $sys[3]['text'] === 'erledigt' && $sys[3]['agent'] === 'Buddy');
$msgs = thread($pdo, $tid);
$last = $msgs[count($msgs) - 1] ?? null;
check('finish result message replies to last normal message', $last !== null && $last['text'] === 'Domain und alles andere umgestellt.' && $ansMsg !== null && (int)$last['reply_to'] === (int)$ansMsg['id']);

// --- answer_task with from "Dev" as admin sender ----------------------------
$tidDev = new_task($pdo, 'st-2', 'Wartet auf Dev');
$claim = tool('claim_task', ['project' => 'website'], 'web');
$claimId2 = (string)$claim['data']['task']['claim_id'];
$wait = tool('set_waiting', ['task_id' => $tidDev, 'claim_id' => $claimId2, 'question' => 'Welche Farbe?', 'waiting_for' => 'Dev'], 'web');
check('web token can set waiting', $wait['ok'] && task_row($pdo, $tidDev)['status'] === 'waiting');
$devAnswer = tool('answer_task', ['task_id' => $tidDev, 'text' => 'Blau, bitte.', 'from' => 'Dev'], 'lokal');
check('answer_task with from Dev succeeds', $devAnswer['ok'], $devAnswer['text']);
$msgs = thread($pdo, $tidDev);
$lastMsg = $msgs[count($msgs) - 1] ?? null;
check('sender from is stored', $lastMsg !== null && $lastMsg['agent'] === 'Dev' && $lastMsg['text'] === 'Blau, bitte.');
$row = task_row($pdo, $tidDev);
check('answered task is in_progress with same claim', $row['status'] === 'in_progress' && $row['claim_id'] === $claimId2 && $row['lease_until'] !== null);

// --- legacy add_message is_question -> waiting, add_message answer -> open --
$tidLegacy = new_task($pdo, 'st-3', 'Alte Rueckfrage');
$claim = tool('claim_task', ['project' => 'website'], 'lokal');
$claimId3 = (string)$claim['data']['task']['claim_id'];
$legacyQ = tool('add_message', ['task_id' => $tidLegacy, 'text' => 'Alte Frage?', 'is_question' => true, 'claim_id' => $claimId3], 'lokal');
check('add_message is_question sets waiting', $legacyQ['ok'] && task_row($pdo, $tidLegacy)['status'] === 'waiting' && task_row($pdo, $tidLegacy)['waiting_since'] !== null && task_row($pdo, $tidLegacy)['waiting_by'] === 'lokal');
$legacyAnswer = tool('add_message', ['task_id' => $tidLegacy, 'text' => 'Alte Antwort.'], 'web');
check('add_message answer on waiting opens task', $legacyAnswer['ok'] && task_row($pdo, $tidLegacy)['status'] === 'open' && task_row($pdo, $tidLegacy)['waiting_by'] === null && task_row($pdo, $tidLegacy)['waiting_since'] === null);
$sys = thread($pdo, $tidLegacy, true);
$sysTexts = array_column($sys, 'text');
check('legacy answer writes system line', in_array('Antwort erhalten', $sysTexts, true) && in_array('wartet auf Antwort', $sysTexts, true), json_encode($sysTexts));

// --- cancel_task from waiting and in_progress -------------------------------
$tidCancel = new_task($pdo, 'st-4', 'Storno wartend');
$claim = tool('claim_task', ['project' => 'website'], 'lokal');
$claimId4 = (string)$claim['data']['task']['claim_id'];
tool('set_waiting', ['task_id' => $tidCancel, 'claim_id' => $claimId4, 'question' => 'Offen?'], 'lokal');
$cancel = tool('cancel_task', ['task_id' => $tidCancel], 'web');
check('cancel waiting task without claim succeeds', $cancel['ok'] && task_row($pdo, $tidCancel)['status'] === 'cancelled' && task_row($pdo, $tidCancel)['waiting_for'] === null);
$sys = thread($pdo, $tidCancel, true);
$lastSys = $sys[count($sys) - 1] ?? null;
check('cancel writes system line', $lastSys !== null && $lastSys['text'] === 'abgebrochen' && $lastSys['agent'] === 'Buffy');

$tidCancel2 = new_task($pdo, 'st-5', 'Storno laufend');
$claim = tool('claim_task', ['project' => 'website'], 'lokal');
$claimId5 = (string)$claim['data']['task']['claim_id'];
$noClaim = tool('cancel_task', ['task_id' => $tidCancel2], 'web');
check('cancel in_progress without claim is rejected', !$noClaim['ok'] && task_row($pdo, $tidCancel2)['status'] === 'in_progress');
$withClaim = tool('cancel_task', ['task_id' => $tidCancel2, 'claim_id' => $claimId5], 'lokal');
check('cancel in_progress with own claim succeeds', $withClaim['ok'] && task_row($pdo, $tidCancel2)['status'] === 'cancelled');

// --- lease expiry -----------------------------------------------------------
$tidExpire = new_task($pdo, 'st-6', 'Sperre abgelaufen');
$claim = tool('claim_task', ['project' => 'website'], 'lokal');
$claimId6 = (string)$claim['data']['task']['claim_id'];
$pdo->prepare("UPDATE tasks SET lease_until = '2020-01-01 00:00:00' WHERE id = ?")->execute([$tidExpire]);
// Read-only list call expires the lease and puts the task back to open.
$list = tool('list_tasks', ['project' => 'website'], 'web');
check('expired lease returns task to open', $list['ok'] && task_row($pdo, $tidExpire)['status'] === 'open' && task_row($pdo, $tidExpire)['claim_id'] === null);
tool('cancel_task', ['task_id' => $tidExpire], 'web');

$tidFailed = new_task($pdo, 'st-7', 'Versuche aufgebraucht');
$claim = tool('claim_task', ['project' => 'website'], 'lokal');
$pdo->prepare("UPDATE tasks SET lease_until = '2020-01-01 00:00:00', attempts = 3 WHERE id = ?")->execute([$tidFailed]);
$list = tool('list_tasks', ['project' => 'website'], 'web');
check('expired lease with all attempts becomes failed', $list['ok'] && task_row($pdo, $tidFailed)['status'] === 'failed' && task_row($pdo, $tidFailed)['result'] !== null);

// --- finish_task from open without claim is rejected ------------------------
$tidOpen = new_task($pdo, 'st-8', 'Offen');
$notClaimed = tool('finish_task', ['task_id' => $tidOpen, 'claim_id' => 'egal', 'ok' => true, 'result' => 'Nicht übernommen.'], 'lokal');
check('finish_task on open task is rejected', !$notClaimed['ok'] && task_row($pdo, $tidOpen)['status'] === 'open' && task_row($pdo, $tidOpen)['result'] === null);

// --- set_waiting on open task is rejected -----------------------------------
$waitOpen = tool('set_waiting', ['task_id' => $tidOpen, 'claim_id' => 'egal', 'question' => 'Frage?'], 'lokal');
check('set_waiting on open task is rejected', !$waitOpen['ok'] && task_row($pdo, $tidOpen)['status'] === 'open');

// --- filter list_tasks by new status ----------------------------------------
$listWaiting = tool('list_tasks', ['status' => 'waiting'], 'web');
check('list_tasks accepts status waiting', $listWaiting['ok'], $listWaiting['text']);
$oldStatus = tool('list_tasks', ['status' => 'claimed'], 'web');
check('list_tasks rejects old status claimed', !$oldStatus['ok']);

echo "status tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
