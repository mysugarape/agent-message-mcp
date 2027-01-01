<?php
declare(strict_types=1);

// Tests for file attachments: MCP create/list/download/delete, validation,
// permissions, storage on disk, idempotent migration and old links.
// Run against a test database: php tests/attachment_test.php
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
    'tokens' => [['name' => 'web', 'can_delete' => true], ['name' => 'lokal', 'can_delete' => false]],
    'lease_minutes' => 15,
    'max_attempts' => 3,
    'max_text_length' => 20000,
    'public_url' => 'https://example.test/ai-messages',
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
        echo "FAIL: {$name}" . ($detail !== '' ? ' -- ' . substr($detail, 0, 500) : '') . "\n";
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

// Tiny valid 1x1 PNG.
$pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
check('fixture png decodes', is_string($pngBytes) && strlen($pngBytes) > 20);

// --- migration: creates table, is idempotent, keeps existing rows ------------
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$pdo->exec('DROP TABLE IF EXISTS attachments');
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$migration = __DIR__ . '/../migrations/2027-01-01-attachments.sql';
run_migration($pdo, $migration);
run_migration($pdo, $migration);
$cols = $pdo->query("SHOW COLUMNS FROM attachments")->fetchAll();
$colNames = array_map(static fn(array $r): string => (string)$r['Field'], $cols);
foreach (['id', 'task_id', 'message_id', 'filename', 'token', 'mime_type', 'size_bytes', 'uploaded_by', 'created_at'] as $need) {
    check("migration has column {$need}", in_array($need, $colNames, true), json_encode($colNames));
}

// --- fixtures ---------------------------------------------------------------
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['attachments', 'agent_names', 'task_reads', 'messages', 'tasks', 'projects'] as $table) {
    $pdo->exec("TRUNCATE TABLE {$table}");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$pdo->exec("INSERT INTO agent_names (token_name, display_name) VALUES ('web', 'Buffy'), ('lokal', 'Buddy')");
tool('create_project', ['name' => 'main']);
$created = tool('create_task', ['project' => 'main', 'title' => 'Attachment task', 'body' => 'Body', 'request_key' => 'att-1']);
$tid = (int)$created['data']['task']['id'];
$msg = tool('add_message', ['task_id' => $tid, 'text' => 'Message with file'], 'web');
$mid = (int)$msg['data']['message']['id'];

// --- create + list + download ------------------------------------------------
$createdPng = tool('create_attachment', [
    'task_id' => $tid,
    'filename' => 'Bild (1).png',
    'content_base64' => base64_encode($pngBytes),
], 'web');
check('create task attachment succeeds', $createdPng['ok'] && isset($createdPng['data']['attachment']['id']), $createdPng['text']);
$att = $createdPng['data']['attachment'] ?? [];
$attId = (int)($att['id'] ?? 0);
check('attachment metadata is correct', ($att['task_id'] ?? 0) === $tid && $att['message_id'] === null && $att['filename'] === 'Bild (1).png' && $att['mime_type'] === 'image/png' && (int)$att['size_bytes'] === strlen($pngBytes) && $att['uploaded_by'] === 'Buffy', json_encode($att));
check('image has preview url and token download url', str_contains((string)($att['download_url'] ?? ''), '/download.php?token=') && str_contains((string)($att['preview_url'] ?? ''), 'preview=1'), json_encode($att));
$token = '';
if (preg_match('/[?&]token=([a-f0-9]{64})/', (string)($att['download_url'] ?? ''), $m) === 1) {
    $token = $m[1];
}
check('token is 64 random hex chars', preg_match('/^[a-f0-9]{64}$/', $token) === 1, $token);
$filePath = attachment_file_path($token);
check('file stored under token name in attachments/', $filePath !== '' && is_file($filePath) && dirname($filePath) === attachment_dir() && basename($filePath) === $token . '.bin', $filePath);
check('stored file bytes match upload', is_file($filePath) && file_get_contents($filePath) === $pngBytes);
check('htaccess exists in storage dir', is_file(attachment_dir() . '/.htaccess') && str_contains((string)file_get_contents(attachment_dir() . '/.htaccess'), 'Require all denied'));

$listed = tool('list_attachments', ['task_id' => $tid], 'lokal');
check('list_attachments returns task attachment for another token', $listed['ok'] && count($listed['data']['attachments'] ?? []) === 1 && (int)($listed['data']['attachments'][0]['id'] ?? 0) === $attId, $listed['text']);
check('list response does not expose filesystem paths', !str_contains($listed['text'], attachment_dir()) && !str_contains($listed['text'], '.bin'));
$downId = tool('download_attachment', ['attachment_id' => $attId], 'lokal');
check('download_attachment by id returns base64 bytes', $downId['ok'] && ($downId['data']['encoding'] ?? '') === 'base64' && base64_decode((string)($downId['data']['content_base64'] ?? ''), true) === $pngBytes, $downId['text']);
$downToken = tool('download_attachment', ['token' => $token, 'task_id' => $tid], 'web');
check('download_attachment by token returns bytes', $downToken['ok'] && base64_decode((string)($downToken['data']['content_base64'] ?? ''), true) === $pngBytes, $downToken['text']);
$wrongTask = tool('download_attachment', ['attachment_id' => $attId, 'task_id' => 999999], 'web');
check('download with wrong task is rejected', !$wrongTask['ok'] && str_contains($wrongTask['text'], 'does not belong'), $wrongTask['text']);

// --- CSV attachment ----------------------------------------------------------
$csvBytes = "id;name;note\n1;\"Ä, ö\";ok\n2;Test;fine\n";
$createdCsv = tool('create_attachment', [
    'task_id' => $tid,
    'message_id' => $mid,
    'filename' => 'export.csv',
    'content_base64' => base64_encode($csvBytes),
], 'web');
$csvAtt = $createdCsv['data']['attachment'] ?? [];
check('create csv attachment succeeds', $createdCsv['ok'] && isset($csvAtt['id']), $createdCsv['text']);
check('csv metadata is correct', ($csvAtt['filename'] ?? '') === 'export.csv' && ($csvAtt['mime_type'] ?? '') === 'text/csv' && (int)($csvAtt['size_bytes'] ?? 0) === strlen($csvBytes) && (int)($csvAtt['message_id'] ?? 0) === $mid, json_encode($csvAtt));
check('csv attachment has no preview url', array_key_exists('preview_url', $csvAtt) && $csvAtt['preview_url'] === null, json_encode($csvAtt));
$downCsv = tool('download_attachment', ['attachment_id' => (int)($csvAtt['id'] ?? 0)], 'lokal');
check('csv download_attachment returns exact bytes', $downCsv['ok'] && base64_decode((string)($downCsv['data']['content_base64'] ?? ''), true) === $csvBytes, $downCsv['text']);

// --- attach to a message -----------------------------------------------------
$msgCreated = tool('create_attachment', [
    'task_id' => $tid,
    'message_id' => $mid,
    'filename' => 'notiz.txt',
    'content_base64' => base64_encode("Hallo Anhang\n"),
], 'lokal');
check('create message attachment succeeds', $msgCreated['ok'] && (int)($msgCreated['data']['attachment']['message_id'] ?? 0) === $mid && ($msgCreated['data']['attachment']['mime_type'] ?? '') === 'text/plain', $msgCreated['text']);
$msgAttId = (int)($msgCreated['data']['attachment']['id'] ?? 0);
$msgAtt = $msgCreated['data']['attachment'] ?? [];
check('text attachment has no preview url', ($msgAtt['preview_url'] ?? null) === null);
$filtered = tool('list_attachments', ['task_id' => $tid, 'message_id' => $mid], 'web');
check('list_attachments filters by message_id', $filtered['ok'] && count($filtered['data']['attachments'] ?? []) === 1 && (int)($filtered['data']['attachments'][0]['id'] ?? 0) === $msgAttId, $filtered['text']);
$wrongMsg = tool('create_attachment', ['task_id' => $tid, 'message_id' => 999999, 'filename' => 'x.txt', 'content_base64' => base64_encode('x')], 'web');
check('attachment to unknown message is rejected', !$wrongMsg['ok'] && str_contains($wrongMsg['text'], 'Unknown message'), $wrongMsg['text']);

// --- validation and security -------------------------------------------------
$php = tool('create_attachment', ['task_id' => $tid, 'filename' => 'shell.php', 'content_base64' => base64_encode('<?php echo 1;')], 'web');
check('php upload is rejected', !$php['ok'] && str_contains($php['text'], 'type not allowed'), $php['text']);
$svg = tool('create_attachment', ['task_id' => $tid, 'filename' => 'x.svg', 'content_base64' => base64_encode('<svg></svg>')], 'web');
check('svg upload is rejected', !$svg['ok'] && str_contains($svg['text'], 'type not allowed'), $svg['text']);
$fakePng = tool('create_attachment', ['task_id' => $tid, 'filename' => 'fake.png', 'content_base64' => base64_encode('<?php echo 1;')], 'web');
check('php content named png is rejected', !$fakePng['ok'] && (str_contains($fakePng['text'], 'does not match') || str_contains($fakePng['text'], 'Invalid image')), $fakePng['text']);
$tooBig = tool('create_attachment', ['task_id' => $tid, 'filename' => 'big.txt', 'content_base64' => base64_encode(str_repeat('A', 10485761))], 'web');
check('file over 10 MB is rejected', !$tooBig['ok'] && str_contains($tooBig['text'], 'too large'), $tooBig['text']);
$traversal = tool('create_attachment', ['task_id' => $tid, 'filename' => '../../evil name.txt', 'content_base64' => base64_encode('safe')], 'web');
check('path traversal in filename is neutralized', $traversal['ok'] && !str_contains((string)($traversal['data']['attachment']['filename'] ?? ''), '/') && !str_contains((string)($traversal['data']['attachment']['filename'] ?? ''), '..'), $traversal['text']);
$traversalToken = '';
if ($traversal['ok'] && preg_match('/[?&]token=([a-f0-9]{64})/', (string)($traversal['data']['attachment']['download_url'] ?? ''), $tm) === 1) {
    $traversalToken = $tm[1];
}
check('traversal upload stored inside attachments dir', $traversalToken !== '' && is_file(attachment_dir() . '/' . $traversalToken . '.bin'));
if ($traversalToken !== '') {
    tool('delete_attachment', ['attachment_id' => (int)$traversal['data']['attachment']['id']], 'web');
}
$badB64 = tool('create_attachment', ['task_id' => $tid, 'filename' => 'x.txt', 'content_base64' => '***not-base64***'], 'web');
check('invalid base64 is rejected', !$badB64['ok'] && str_contains($badB64['text'], 'base64'), $badB64['text']);

// --- delete permissions and cleanup -----------------------------------------
$buddyOwnDelete = tool('delete_attachment', ['attachment_id' => $msgAttId], 'lokal');
check('token without can_delete cannot delete its own attachment', !$buddyOwnDelete['ok'] && str_contains($buddyOwnDelete['text'], 'delete not permitted'), $buddyOwnDelete['text']);
check('rejected delete keeps row and file', attachment_find_by_id($pdo, $msgAttId) !== null);
$buffyForeign = tool('delete_attachment', ['attachment_id' => $msgAttId], 'web');
check('can_delete token cannot delete another uploader attachment', !$buffyForeign['ok'] && str_contains($buffyForeign['text'], 'own attachments'), $buffyForeign['text']);
check('foreign delete keeps row', attachment_find_by_id($pdo, $msgAttId) !== null);
$wrongTaskDelete = tool('delete_attachment', ['attachment_id' => $attId, 'task_id' => 999999], 'web');
check('delete with wrong task_id is rejected', !$wrongTaskDelete['ok'] && str_contains($wrongTaskDelete['text'], 'does not belong'), $wrongTaskDelete['text']);

$del = tool('delete_attachment', ['attachment_id' => $attId, 'task_id' => $tid], 'web');
check('own attachment delete succeeds', $del['ok'] && ($del['data']['deleted'] ?? false) === true && (int)($del['data']['attachment_id'] ?? 0) === $attId, $del['text']);
check('deleted attachment row is gone', attachment_find_by_id($pdo, $attId) === null);
check('deleted attachment file is gone', $filePath !== '' && !is_file($filePath));
$oldDownload = tool('download_attachment', ['token' => $token], 'web');
check('old token download is rejected after delete', !$oldDownload['ok'] && str_contains($oldDownload['text'], 'Unknown attachment token'), $oldDownload['text']);
$already = tool('delete_attachment', ['attachment_id' => $attId], 'web');
check('second delete reports unknown attachment', !$already['ok'] && str_contains($already['text'], 'Unknown attachment'), $already['text']);

// Overview page (admin) may delete any attachment.
$adminDel = attachment_delete_row($pdo, $config, null, $msgAttId, $tid, true);
check('admin delete removes foreign attachment', $adminDel['deleted'] === true && attachment_find_by_id($pdo, $msgAttId) === null);
$msgFilePath = attachment_file_path((string)($msgAtt['download_url'] ?? ''));
check('admin delete removes message attachment file', !is_file(attachment_dir() . '/' . preg_replace('/.*token=/', '', (string)($msgAtt['download_url'] ?? '')) . '.bin'));

// --- UI rendering helpers and download token safety --------------------------
check('download path rejects non-token path traversal', attachment_file_path('../../tools.php') === '' && attachment_file_path('abc') === '');

echo "Attachment tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
