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
$filteredIds = array_map(static fn(array $a): int => (int)($a['id'] ?? 0), $filtered['data']['attachments'] ?? []);
check('list_attachments filters by message_id', $filtered['ok'] && count($filteredIds) === 2 && in_array($msgAttId, $filteredIds, true) && in_array((int)($csvAtt['id'] ?? 0), $filteredIds, true), $filtered['text']);
$wrongMsg = tool('create_attachment', ['task_id' => $tid, 'message_id' => 999999, 'filename' => 'x.txt', 'content_base64' => base64_encode('x')], 'web');
check('attachment to unknown message is rejected', !$wrongMsg['ok'] && str_contains($wrongMsg['text'], 'Unknown message'), $wrongMsg['text']);

// --- more regular file types -----------------------------------------------
function make_minimal_ooxml(): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'ooxml_');
    @unlink($tmp);
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE) === true) {
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>');
            $zip->close();
            $bytes = (string)file_get_contents($tmp);
            @unlink($tmp);
            return $bytes;
        }
    }
    return "PK\x05\x06" . str_repeat("\x00", 18);
}
$ooxmlZip = make_minimal_ooxml();
$allowedSamples = [
    'seite.html' => ["<!DOCTYPE html>\n<html><head><title>T</title></head><body><h1>Hallo</h1></body></html>\n", 'text/html'],
    'seite.htm' => ["<html><body><p>Hallo</p></body></html>\n", 'text/html'],
    'stil.css' => ["body { color: #fff; margin: 0; }\n.box { display: grid; gap: 8px; }\n", 'text/css'],
    'app.js' => ["function hello(name) {\n  return 'Hallo ' + name;\n}\nconsole.log(hello('Test'));\n", 'text/javascript'],
    'daten.json' => ["{\"name\":\"test\",\"items\":[1,2,3],\"ok\":true}\n", 'application/json'],
    'feed.xml' => ["<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<root><item id=\"1\">Test</item></root>\n", 'application/xml'],
    'grafik.svg' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="#c8f560"/></svg>', 'image/svg+xml'],
    'config.yml' => ["name: test\nitems:\n  - one\n  - two\n", 'text/yaml'],
    'config.yaml' => ["name: test\nitems:\n  - one\n  - two\n", 'text/yaml'],
    'bericht.docx' => [$ooxmlZip, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    'tabelle.xlsx' => [$ooxmlZip, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
    'folien.pptx' => [$ooxmlZip, 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
    'clip.mp4' => ["\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\x00", 64), 'video/mp4'],
    'clip.webm' => ["\x1a\x45\xdf\xa3\x9f\x42\x86\x81\x01\x42\xf7\x81\x01\x42\xf2\x81\x04\x42\xf3\x81\x08\x42\x82\x84webm\x42\x87\x81\x02\x42\x85\x81\x02" . str_repeat("\x00", 64), 'video/webm'],
    'ton.mp3' => ["ID3\x03\x00\x00\x00\x00\x00\x00" . str_repeat("\x00", 48) . "\xff\xfb\x90\x64" . str_repeat("\x00", 100), 'audio/mpeg'],
];
foreach ($allowedSamples as $sampleName => [$sampleBytes, $expectedMime]) {
    $res = tool('create_attachment', ['task_id' => $tid, 'filename' => $sampleName, 'content_base64' => base64_encode($sampleBytes)], 'web');
    $att = $res['data']['attachment'] ?? [];
    check("upload accepted for {$sampleName}", $res['ok'] && ($att['mime_type'] ?? '') === $expectedMime && (int)($att['size_bytes'] ?? -1) === strlen($sampleBytes), $res['text']);
    check("{$sampleName} has no inline preview url", array_key_exists('preview_url', $att) && $att['preview_url'] === null, json_encode($att));
    if ($res['ok'] && isset($att['id'])) {
        $dl = tool('download_attachment', ['attachment_id' => (int)$att['id']], 'lokal');
        check("download returns exact bytes for {$sampleName}", $dl['ok'] && base64_decode((string)($dl['data']['content_base64'] ?? ''), true) === $sampleBytes, $dl['text']);
        tool('delete_attachment', ['attachment_id' => (int)$att['id']], 'web');
    }
}

// --- validation and security -------------------------------------------------
$php = tool('create_attachment', ['task_id' => $tid, 'filename' => 'shell.php', 'content_base64' => base64_encode('<?php echo 1;')], 'web');
check('php upload is rejected', !$php['ok'] && str_contains($php['text'], 'type not allowed'), $php['text']);
foreach (['setup.exe' => 'MZ\x90\x00binary', 'install.sh' => "#!/bin/sh\necho hi\n", 'script.bat' => "@echo off\r\necho hi\r\n", 'mod.phtml' => '<?php echo 1;'] as $badName => $badBytes) {
    $bad = tool('create_attachment', ['task_id' => $tid, 'filename' => $badName, 'content_base64' => base64_encode($badBytes)], 'web');
    check("executable upload {$badName} is rejected", !$bad['ok'] && str_contains($bad['text'], 'type not allowed'), $bad['text']);
}
check('rejection message lists the full allowed whitelist', str_contains($php['text'], 'Allowed: png, jpg, jpeg, gif, webp, svg, pdf, txt, md, csv, html, htm, css, js, json, xml, yml, yaml, docx, xlsx, pptx, mp4, webm, mp3, zip'), $php['text']);
$fakeHtml = tool('create_attachment', ['task_id' => $tid, 'filename' => 'fake.html', 'content_base64' => base64_encode('<?php echo 1;')], 'web');
check('php content named html is rejected', !$fakeHtml['ok'] && str_contains($fakeHtml['text'], 'does not match'), $fakeHtml['text']);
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
