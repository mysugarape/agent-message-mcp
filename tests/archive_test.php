<?php
declare(strict_types=1);

// Tests for the daily archive of done tasks: daily run, Europe/Berlin day
// boundary, list_tasks archived filter, get_task on archived tasks, reopen,
// and the idempotent migration.
// Run against a test database: php tests/archive_test.php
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

function task_row(PDO $pdo, int $taskId): array
{
    $st = $pdo->prepare('SELECT * FROM tasks WHERE id = ?');
    $st->execute([$taskId]);
    return $st->fetch();
}

function done_task(PDO $pdo, string $key, string $title): int
{
    $created = tool('create_task', ['project' => 'website', 'title' => $title, 'body' => 'Auftrag ' . $title, 'request_key' => $key]);
    $tid = (int)$created['data']['task']['id'];
    $claim = tool('claim_task', ['project' => 'website'], 'lokal');
    check("claim {$key}", $claim['ok'] && (int)$claim['data']['task']['id'] === $tid, $claim['text']);
    $claimId = (string)$claim['data']['task']['claim_id'];
    $finish = tool('finish_task', ['task_id' => $tid, 'claim_id' => $claimId, 'ok' => true, 'result' => 'Ergebnis ' . $title], 'lokal');
    check("finish {$key}", $finish['ok'] && $finish['data']['task']['status'] === 'done', $finish['text']);
    return $tid;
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
tool('create_project', ['name' => 'website']);

// --- daily run: only done tasks from before today (Europe/Berlin) -----------
$cutoff = berlin_archive_cutoff($pdo);
$cutoffTs = strtotime($cutoff);
$sessionOffset = (int)$pdo->query('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())')->fetchColumn();

// Create all done tasks first (each tool call runs the daily archive).
$tidToday = done_task($pdo, 'ar-today', 'Heute erledigt');
$tidOld = done_task($pdo, 'ar-old', 'Gestern erledigt');
$tidEdge = done_task($pdo, 'ar-edge', 'Grenze erledigt');
$tidCancelled = done_task($pdo, 'ar-cancel', 'Storniert');
$tidFailed = done_task($pdo, 'ar-failed', 'Fehlgeschlagen');

// Now move the completion times into the past.
$oldTime = date('Y-m-d H:i:s', $cutoffTs - 60);
$pdo->exec("UPDATE tasks SET updated_at = '{$oldTime}' WHERE id = {$tidOld}");
$pdo->exec("UPDATE tasks SET updated_at = '{$cutoff}' WHERE id = {$tidEdge}");
$pdo->exec("UPDATE tasks SET status = 'cancelled', updated_at = '{$oldTime}' WHERE id = {$tidCancelled}");
$pdo->exec("UPDATE tasks SET status = 'failed', updated_at = '{$oldTime}' WHERE id = {$tidFailed}");

// Sanity: Berlin cutoff really is midnight in Europe/Berlin.
$tz = new DateTimeZone('Europe/Berlin');
$cutoffBerlin = (new DateTimeImmutable($cutoff))->modify('+' . $sessionOffset . ' seconds')->setTimezone(new DateTimeZone('UTC'));
$nowBerlin = new DateTimeImmutable('now', $tz);
$cutoffAsUtc = gmdate('Y-m-d H:i:s', $cutoffTs - $sessionOffset);
$midnightUtc = (new DateTimeImmutable($nowBerlin->format('Y-m-d') . ' 00:00:00', $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
check('cutoff is Berlin midnight in DB time', $cutoffAsUtc === $midnightUtc, $cutoffAsUtc . ' vs ' . $midnightUtc);

// A single MCP call triggers the daily run before the tool runs.
$default = tool('list_tasks', ['project' => 'website'], 'web');
$defaultIds = array_map(static fn(array $t): int => (int)$t['id'], $default['data']['tasks']);
check('MCP call triggers daily archive', $default['ok'] && task_row($pdo, $tidOld)['archived_at'] !== null && task_row($pdo, $tidOld)['updated_at'] === $oldTime, (string)json_encode(task_row($pdo, $tidOld)));
check('list_tasks hides archived by default', !in_array($tidOld, $defaultIds, true) && in_array($tidToday, $defaultIds, true) && in_array($tidEdge, $defaultIds, true), json_encode($defaultIds));
check('archived task keeps status done and result', task_row($pdo, $tidOld)['status'] === 'done' && task_row($pdo, $tidOld)['result'] === 'Ergebnis Gestern erledigt');
check('today done stays visible', task_row($pdo, $tidToday)['archived_at'] === null);
check('Berlin midnight done stays visible', task_row($pdo, $tidEdge)['archived_at'] === null);
check('cancelled is not archived', task_row($pdo, $tidCancelled)['archived_at'] === null);
check('failed is not archived', task_row($pdo, $tidFailed)['archived_at'] === null);
check('archived thread and messages are kept', (int)$pdo->query("SELECT COUNT(*) FROM messages WHERE task_id = {$tidOld}")->fetchColumn() >= 2);
$systemLines = (int)$pdo->query("SELECT COUNT(*) FROM messages WHERE task_id = {$tidOld} AND is_system = 1")->fetchColumn();
check('archived task keeps system lines', $systemLines >= 2, (string)$systemLines);

$secondRun = archive_done_tasks($pdo);
check('daily run is idempotent', $secondRun === 0 && task_row($pdo, $tidOld)['archived_at'] !== null);

// --- MCP list_tasks: archived hidden by default, filter archived ------------
$archivedOnly = tool('list_tasks', ['archived' => true], 'web');
$archivedIds = array_map(static fn(array $t): int => (int)$t['id'], $archivedOnly['data']['tasks']);
check('list_tasks archived=true lists only archive', $archivedOnly['ok'] && $archivedIds === [$tidOld] && $archivedOnly['data']['tasks'][0]['archived_at'] !== null, json_encode($archivedIds));
$activeOnly = tool('list_tasks', ['archived' => false], 'web');
$activeIds = array_map(static fn(array $t): int => (int)$t['id'], $activeOnly['data']['tasks']);
check('list_tasks archived=false lists active only', $activeOnly['ok'] && !in_array($tidOld, $activeIds, true) && in_array($tidToday, $activeIds, true));
$statusDone = tool('list_tasks', ['status' => 'done'], 'web');
$doneIds = array_map(static fn(array $t): int => (int)$t['id'], $statusDone['data']['tasks']);
check('list_tasks status=done hides archived', $statusDone['ok'] && in_array($tidToday, $doneIds, true) && !in_array($tidOld, $doneIds, true));
$archivedDone = tool('list_tasks', ['archived' => true, 'status' => 'done'], 'web');
check('list_tasks archived=true status=done', $archivedDone['ok'] && count($archivedDone['data']['tasks']) === 1 && (int)$archivedDone['data']['tasks'][0]['id'] === $tidOld);
$badArchived = tool('list_tasks', ['archived' => 'ja'], 'web');
check('list_tasks archived must be boolean', !$badArchived['ok']);

// --- MCP get_task: archived task is still readable in full -------------------
$get = tool('get_task', ['task_id' => $tidOld], 'web');
$texts = array_map(static fn(array $m): string => (string)$m['text'], $get['data']['messages'] ?? []);
check('get_task reads archived task', $get['ok'] && (int)$get['data']['task']['id'] === $tidOld, $get['text']);
check('get_task archived has result and archived_at', $get['data']['task']['status'] === 'done' && $get['data']['task']['result'] === 'Ergebnis Gestern erledigt' && $get['data']['task']['archived_at'] !== null);
check('get_task archived has full messages', in_array('Ergebnis Gestern erledigt', $texts, true) && in_array('übernommen', $texts, true) && in_array('erledigt', $texts, true) && count($texts) >= 3 && $get['data']['task']['body'] === 'Auftrag Gestern erledigt', json_encode($texts));

// --- reopen an archived task through add_message -----------------------------
$reopen = tool('add_message', ['task_id' => $tidOld, 'text' => 'Bitte noch einmal ansehen.'], 'web');
check('message reopens archived task', $reopen['ok'] && $reopen['data']['task']['status'] === 'open' && $reopen['data']['task']['archived_at'] === null, $reopen['text']);
$afterReopen = tool('list_tasks', ['project' => 'website'], 'web');
$reopenIds = array_map(static fn(array $t): int => (int)$t['id'], $afterReopen['data']['tasks']);
check('reopened task is active again', in_array($tidOld, $reopenIds, true));

// --- migration is idempotent and keeps data ----------------------------------
$migration = __DIR__ . '/../migrations/2026-12-29-task-archive.sql';
$hasColumn = static function (PDO $pdo, string $type): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.{$type} WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks' AND " . ($type === 'COLUMNS' ? "COLUMN_NAME = 'archived_at'" : "INDEX_NAME = 'idx_tasks_archived'"));
    $st->execute();
    return (int)$st->fetchColumn() > 0;
};
$pdo->exec('ALTER TABLE tasks DROP INDEX idx_tasks_archived, DROP COLUMN archived_at');
check('old schema has no archive column', !$hasColumn($pdo, 'COLUMNS') && !$hasColumn($pdo, 'STATISTICS'));
$beforeCount = (int)$pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn();
$beforeMessages = (int)$pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn();
run_migration($pdo, $migration);
run_migration($pdo, $migration);
check('migration adds column and index', $hasColumn($pdo, 'COLUMNS') && $hasColumn($pdo, 'STATISTICS'));
check('migration keeps tasks and messages', (int)$pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn() === $beforeCount && (int)$pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn() === $beforeMessages);
check('migration keeps results', (string)$pdo->query("SELECT result FROM tasks WHERE id = {$tidOld}")->fetchColumn() === 'Ergebnis Gestern erledigt');
$runAfterMigration = archive_done_tasks($pdo);
check('daily run works after migration', $runAfterMigration === 0, (string)$runAfterMigration);

echo "Archive tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
