<?php
declare(strict_types=1);

// Tests for finish_task: the result is also stored as a message in the thread.
// Run against a test database: php tests/finish_task_test.php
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
function thread(PDO $pdo, int $taskId): array
{
    $st = $pdo->prepare('SELECT id, agent, text, is_question, reply_to, is_system FROM messages WHERE task_id = ? AND is_system = 0 ORDER BY id ASC');
    $st->execute([$taskId]);
    return $st->fetchAll();
}

function task_row(PDO $pdo, int $taskId): array
{
    $st = $pdo->prepare('SELECT * FROM tasks WHERE id = ?');
    $st->execute([$taskId]);
    return $st->fetch();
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

// --- finish_task without add_message ----------------------------------------
$task = tool('create_task', ['project' => 'website', 'title' => 'Ohne Nachricht', 'body' => 'Bitte prüfen.', 'request_key' => 'ft-1']);
$tid = (int)$task['data']['task']['id'];
$question = tool('add_message', ['task_id' => $tid, 'text' => 'Bitte prüfen und melden.'], 'web');
$prevId = (int)$question['data']['message']['id'];
$claim = tool('claim_task', ['project' => 'website'], 'lokal');
$claimId = (string)$claim['data']['task']['claim_id'];
$finish = tool('finish_task', [
    'task_id' => $tid,
    'claim_id' => $claimId,
    'ok' => true,
    'result' => 'Alles geprüft, nichts zu tun.',
], 'lokal');
check('finish_task ok=true succeeds', $finish['ok'] && $finish['data']['task']['status'] === 'done', $finish['text']);

$row = task_row($pdo, $tid);
check('task result kept', $row['status'] === 'done' && $row['result'] === 'Alles geprüft, nichts zu tun.');
$msgs = thread($pdo, $tid);
check('result adds one message', count($msgs) === 2);
$last = $msgs[count($msgs) - 1] ?? null;
check('finish message sender is display name', $last !== null && $last['agent'] === 'Buddy');
check('finish message text is result', $last !== null && $last['text'] === 'Alles geprüft, nichts zu tun.');
check('finish message reply_to is previous message', $last !== null && (int)$last['reply_to'] === $prevId && (int)$last['is_question'] === 0);
$got = tool('get_task', ['task_id' => $tid], 'web');
$apiMsgs = array_values(array_filter($got['data']['messages'] ?? [], static fn(array $m): bool => empty($m['is_system'])));
$apiLast = $apiMsgs[count($apiMsgs) - 1] ?? null;
check('get_task returns finish message', $apiLast !== null && $apiLast['agent'] === 'Buddy' && $apiLast['text'] === 'Alles geprüft, nichts zu tun.' && $apiLast['reply_to'] === $prevId);
$apiAll = $got['data']['messages'] ?? [];
$apiSys = array_values(array_filter($apiAll, static fn(array $m): bool => !empty($m['is_system'])));
check('get_task returns status lines', count($apiSys) === 2 && $apiSys[0]['text'] === 'übernommen' && $apiSys[1]['text'] === 'erledigt');

// --- finish_task without any previous message, ok=false ----------------------
$task = tool('create_task', ['project' => 'website', 'title' => 'Ohne Vorgeschichte', 'body' => 'Bitte prüfen.', 'request_key' => 'ft-2']);
$tid2 = (int)$task['data']['task']['id'];
$claim = tool('claim_task', ['project' => 'website'], 'lokal');
$finish = tool('finish_task', [
    'task_id' => $tid2,
    'claim_id' => (string)$claim['data']['task']['claim_id'],
    'ok' => false,
    'result' => 'Ging schief: Datei fehlt.',
], 'lokal');
check('finish_task ok=false succeeds', $finish['ok'] && $finish['data']['task']['status'] === 'failed', $finish['text']);
$row = task_row($pdo, $tid2);
$msgs = thread($pdo, $tid2);
$last = $msgs[count($msgs) - 1] ?? null;
check('failed result adds one message without reply_to', count($msgs) === 1 && $last !== null && $last['reply_to'] === null && $last['agent'] === 'Buddy' && $last['text'] === 'Ging schief: Datei fehlt.');
check('failed result kept in tasks.result', $row['status'] === 'failed' && $row['result'] === 'Ging schief: Datei fehlt.');

// --- add_message + finish_task with the same text ----------------------------
$task = tool('create_task', ['project' => 'website', 'title' => 'Gleicher Text', 'body' => 'Bitte prüfen.', 'request_key' => 'ft-3']);
$tid3 = (int)$task['data']['task']['id'];
$claim = tool('claim_task', ['project' => 'website'], 'lokal');
$claimId = (string)$claim['data']['task']['claim_id'];
$answerText = 'Fertig, alles grün.';
$posted = tool('add_message', ['task_id' => $tid3, 'text' => $answerText, 'claim_id' => $claimId], 'lokal');
check('add_message with claim succeeds', $posted['ok']);
$finish = tool('finish_task', ['task_id' => $tid3, 'claim_id' => $claimId, 'ok' => true, 'result' => $answerText], 'lokal');
check('finish_task after add_message succeeds', $finish['ok'] && $finish['data']['task']['status'] === 'done', $finish['text']);
$msgs = thread($pdo, $tid3);
check('same text appears exactly once', count($msgs) === 1 && $msgs[0]['text'] === $answerText && $msgs[0]['reply_to'] === null);
check('tasks.result still set', task_row($pdo, $tid3)['result'] === $answerText);

// Same case with a previous message: the add_message reply target must stay.
$task = tool('create_task', ['project' => 'website', 'title' => 'Gleicher Text mit Bezug', 'body' => 'Bitte prüfen.', 'request_key' => 'ft-4']);
$tid4 = (int)$task['data']['task']['id'];
$first = tool('add_message', ['task_id' => $tid4, 'text' => 'Erste Nachricht.'], 'web');
$firstId = (int)$first['data']['message']['id'];
$claim = tool('claim_task', ['project' => 'website'], 'lokal');
$claimId = (string)$claim['data']['task']['claim_id'];
$posted = tool('add_message', ['task_id' => $tid4, 'text' => 'Erledigt mit Bezug.', 'reply_to' => $firstId, 'claim_id' => $claimId], 'lokal');
$finish = tool('finish_task', ['task_id' => $tid4, 'claim_id' => $claimId, 'ok' => true, 'result' => 'Erledigt mit Bezug.'], 'lokal');
check('finish_task with matching earlier message succeeds', $finish['ok']);
$msgs = thread($pdo, $tid4);
check('matching earlier message is not duplicated', count($msgs) === 2 && $msgs[1]['text'] === 'Erledigt mit Bezug.' && (int)$msgs[1]['reply_to'] === $firstId);

// --- add_message + finish_task with different text ---------------------------
$task = tool('create_task', ['project' => 'website', 'title' => 'Anderer Text', 'body' => 'Bitte prüfen.', 'request_key' => 'ft-5']);
$tid5 = (int)$task['data']['task']['id'];
$claim = tool('claim_task', ['project' => 'website'], 'lokal');
$claimId = (string)$claim['data']['task']['claim_id'];
$posted = tool('add_message', ['task_id' => $tid5, 'text' => 'Kurzfassung.'], 'lokal');
$postedId = (int)$posted['data']['message']['id'];
$finish = tool('finish_task', ['task_id' => $tid5, 'claim_id' => $claimId, 'ok' => true, 'result' => 'Ausführliches Ergebnis.'], 'lokal');
$msgs = thread($pdo, $tid5);
$last = $msgs[count($msgs) - 1] ?? null;
check('different result text is added as message', $finish['ok'] && count($msgs) === 2 && $last !== null && $last['text'] === 'Ausführliches Ergebnis.' && (int)$last['reply_to'] === $postedId, json_encode($msgs));

// --- rejected finish_task writes no message ----------------------------------
$task = tool('create_task', ['project' => 'website', 'title' => 'Falscher Claim', 'body' => 'Bitte prüfen.', 'request_key' => 'ft-6']);
$tid6 = (int)$task['data']['task']['id'];
$claim = tool('claim_task', ['project' => 'website'], 'lokal');
$claimId = (string)$claim['data']['task']['claim_id'];
$bad = tool('finish_task', ['task_id' => $tid6, 'claim_id' => 'falsch', 'ok' => true, 'result' => 'Darf nicht ankommen.'], 'lokal');
check('finish_task with wrong claim_id is rejected', !$bad['ok']);
check('rejected finish_task adds no message', thread($pdo, $tid6) === []);
check('rejected finish_task leaves task in progress', task_row($pdo, $tid6)['status'] === 'in_progress' && task_row($pdo, $tid6)['result'] === null);
$good = tool('finish_task', ['task_id' => $tid6, 'claim_id' => $claimId, 'ok' => true, 'result' => 'Einmal.'], 'lokal');
$again = tool('finish_task', ['task_id' => $tid6, 'claim_id' => $claimId, 'ok' => true, 'result' => 'Nochmal.'], 'lokal');
check('second finish_task is rejected', $good['ok'] && !$again['ok']);
check('second finish_task adds no message', count(thread($pdo, $tid6)) === 1 && task_row($pdo, $tid6)['result'] === 'Einmal.');

echo "finish_task tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
