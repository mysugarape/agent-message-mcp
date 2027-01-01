<?php
declare(strict_types=1);

// HTTP/UI tests for attachments in uebersicht.php and download.php.
// Run against a running local PHP server:
//   php tests/attachment_ui_test.php
// Env: BOARD_TEST_DB_*, BOARD_TEST_URL, BOARD_TEST_VIEW_PASSWORD.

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
];
$pdo = db($config);
$base = getenv('BOARD_TEST_URL') ?: 'http://127.0.0.1:8099/uebersicht.php';
$viewPassword = getenv('BOARD_TEST_VIEW_PASSWORD') ?: 'geheim123';
$baseDir = rtrim(str_replace('uebersicht.php', '', $base), '/');
$downloadBase = $baseDir . '/download.php';
$jar = sys_get_temp_dir() . '/board-test-cookies-attach.txt';
$jarAnon = sys_get_temp_dir() . '/board-test-cookies-attach-anon.txt';
@unlink($jar);
@unlink($jarAnon);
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

function req(string $method, string $url, array|string|null $post = null, string $cookieJar = ''): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($cookieJar !== '') {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieJar);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieJar);
    }
    if ($post !== null) {
        if (is_array($post)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);
        }
    }
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $headers = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    curl_close($ch);
    return ['status' => $status, 'headers' => $headers, 'body' => $body];
}

function csrf(string $html): string
{
    return preg_match('/name="csrf" value="([a-f0-9]+)"/', $html, $m) === 1 ? $m[1] : '';
}

function article(string $html, int $taskId): string
{
    if (preg_match('/<article class="thread panel" id="task-' . $taskId . '" .*?<\/article>/s', $html, $m) === 1) {
        return $m[0];
    }
    return '';
}

// --- fixtures ---------------------------------------------------------------
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['attachments', 'agent_names', 'task_reads', 'messages', 'tasks', 'projects'] as $table) {
    $pdo->exec("TRUNCATE TABLE {$table}");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$pdo->exec("INSERT INTO agent_names (token_name, display_name) VALUES ('web', 'Buffy'), ('lokal', 'Buddy')");
$now = date('Y-m-d H:i:s');
$pdo->exec("INSERT INTO projects (name, description) VALUES ('ui', 'UI test')");
$pid = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO tasks (project_id, request_key, title, body, status, created_at, updated_at) VALUES ({$pid}, 'att-ui-1', 'Auftrag mit Anhang', 'Body', 'open', '{$now}', '{$now}')");
$tid = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO messages (task_id, agent, text, created_at) VALUES ({$tid}, 'Buffy', 'Nachricht mit Anhang', '{$now}')");
$mid = (int)$pdo->lastInsertId();

$pngBytes = (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
$tmpPng = tempnam(sys_get_temp_dir(), 'ui_png_');
file_put_contents($tmpPng, $pngBytes);

// --- login ------------------------------------------------------------------
$get = req('GET', $base, null, $jar);
check('login page returns 200', $get['status'] === 200 && str_contains($get['body'], 'Anmeldung'), (string)$get['status']);
$pageCsrf = csrf($get['body']);
$login = req('POST', $base, ['action' => 'login', 'csrf' => $pageCsrf, 'password' => $viewPassword], $jar);
check('login redirects', $login['status'] === 303, (string)$login['status']);
$page = req('GET', $base . '?open=' . $tid, null, $jar);
check('overview returns 200 after login', $page['status'] === 200);
$csrf = csrf($page['body']);
check('overview has csrf', $csrf !== '');
$thread = article($page['body'], $tid);
check('thread shows upload forms for task and message', str_contains($thread, 'value="upload_attachment"') && str_contains($thread, 'enctype="multipart/form-data"') && str_contains($thread, 'name="attachment"') && str_contains($thread, 'accept=".' . implode(',.', array_keys(attachment_allowed_types())) . '"'), 'task=' . substr($thread, 0, 300));
check('upload form has task and message target', str_contains($thread, 'name="message_id" value="' . $mid . '"') && substr_count($thread, 'value="upload_attachment"') >= 2);

// --- unauthenticated upload/delete are rejected ------------------------------
$anonGet = req('GET', $base, null, $jarAnon);
$anonCsrf = csrf($anonGet['body']);
$anon = req('POST', $base, ['action' => 'upload_attachment', 'csrf' => $anonCsrf, 'task_id' => $tid], $jarAnon);
check('upload without login is rejected (403)', $anon['status'] === 403, (string)$anon['status']);
$anonDel = req('POST', $base, ['action' => 'delete_attachment', 'csrf' => $anonCsrf, 'task_id' => $tid, 'attachment_id' => 1, 'confirm' => '1'], $jarAnon);
check('delete without login is rejected (403)', $anonDel['status'] === 403, (string)$anonDel['status']);
$badCsrf = req('POST', $base, ['action' => 'upload_attachment', 'csrf' => 'wrong', 'task_id' => $tid]);
check('upload with wrong csrf is rejected (400)', $badCsrf['status'] === 400, (string)$badCsrf['status']);

// --- upload image to the task through the form -------------------------------
$upload = req('POST', $base, [
    'action' => 'upload_attachment',
    'csrf' => $csrf,
    'task_id' => $tid,
    'attachment' => new CURLFile($tmpPng, 'image/png', 'bild.png'),
], $jar);
check('task image upload redirects', $upload['status'] === 303 && preg_match('/[?&]attached=\d+/', $upload['headers']) === 1, $upload['status'] . ' ' . $upload['headers'] . ' ' . $upload['body']);
$row = $pdo->query("SELECT * FROM attachments WHERE task_id = {$tid} ORDER BY id DESC LIMIT 1")->fetch();
check('task image saved in DB', $row && $row['message_id'] === null && $row['filename'] === 'bild.png' && $row['uploaded_by'] === 'Dev' && (int)$row['size_bytes'] === strlen($pngBytes), json_encode($row));
$attId = (int)($row['id'] ?? 0);
$token = (string)($row['token'] ?? '');
$filePath = attachment_file_path($token);
clearstatcache(true, $filePath);
check('task image file exists', $filePath !== '' && is_file($filePath));

$page2 = req('GET', $base . '?attached=' . $attId . '&open=' . $tid, null, $jar);
$thread2 = article($page2['body'], $tid);
check('upload success note is shown', str_contains($page2['body'], 'Anhang hochgeladen.'));
check('thread shows attachment name and download button', str_contains($thread2, 'bild.png') && str_contains($thread2, 'Herunterladen') && str_contains($thread2, 'download.php?token=' . $token));
check('attachment card shows type, size, date and uploader', str_contains($thread2, 'class="attachment-type">Bild<') && str_contains($thread2, 'class="attachment-meta"') && preg_match('/\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}/', $thread2) === 1 && str_contains($thread2, 'von Dev'), 'thread=' . substr($thread2, 0, 1200));
check('image attachment has open and download actions', str_contains($thread2, '>Öffnen</a>') && str_contains($thread2, 'download.php?token=' . $token . '&amp;preview=1" target="_blank" rel="noopener">Öffnen</a>'));
check('thread shows image preview', str_contains($thread2, '<img class="attachment-thumb" src="download.php?token=' . $token . '&amp;preview=1"') && str_contains($thread2, 'alt="Vorschau: bild.png"'), 'thread=' . substr($thread2, 0, 1000));
check('thread shows delete button with confirm', str_contains($thread2, 'value="delete_attachment"') && str_contains($thread2, 'value="' . $attId . '"') && str_contains($thread2, 'Anhang wirklich löschen?'));

// --- download + preview ------------------------------------------------------
$download = req('GET', $downloadBase . '?token=' . $token);
check('download returns 200 with image bytes', $download['status'] === 200 && $download['body'] === $pngBytes, (string)$download['status']);
check('download has attachment disposition and image mime', stripos($download['headers'], 'Content-Type: image/png') !== false && stripos($download['headers'], 'Content-Disposition: attachment;') !== false, $download['headers']);
$preview = req('GET', $downloadBase . '?token=' . $token . '&preview=1');
check('preview returns inline image', $preview['status'] === 200 && $preview['body'] === $pngBytes && stripos($preview['headers'], 'Content-Disposition: inline;') !== false, $preview['headers']);
$badToken = req('GET', $downloadBase . '?token=' . str_repeat('a', 64));
check('unknown token returns 404', $badToken['status'] === 404, (string)$badToken['status']);
$invalidToken = req('GET', $downloadBase . '?token=../config.php');
check('invalid token returns 404', $invalidToken['status'] === 404, (string)$invalidToken['status']);

// --- upload text file to a message through the form --------------------------
$tmpTxt = tempnam(sys_get_temp_dir(), 'ui_txt_');
file_put_contents($tmpTxt, "Notiz am Auftrag\n");
$uploadMsg = req('POST', $base, [
    'action' => 'upload_attachment',
    'csrf' => $csrf,
    'task_id' => $tid,
    'message_id' => $mid,
    'attachment' => new CURLFile($tmpTxt, 'text/plain', 'notiz.txt'),
], $jar);
check('message file upload redirects', $uploadMsg['status'] === 303, $uploadMsg['status'] . ' ' . $uploadMsg['body']);
$msgRow = $pdo->query("SELECT * FROM attachments WHERE task_id = {$tid} AND message_id = {$mid} ORDER BY id DESC LIMIT 1")->fetch();
check('message attachment saved in DB', $msgRow && $msgRow['filename'] === 'notiz.txt' && (int)$msgRow['message_id'] === $mid && $msgRow['uploaded_by'] === 'Dev', json_encode($msgRow));
$msgAttId = (int)($msgRow['id'] ?? 0);
$page3 = req('GET', $base . '?open=' . $tid, null, $jar);
$thread3 = article($page3['body'], $tid);
check('message attachment is visible in thread with download button', str_contains($thread3, 'notiz.txt') && str_contains($thread3, 'value="' . $msgAttId . '"') && str_contains($thread3, 'Herunterladen'));

// --- upload CSV through the form ---------------------------------------------
$csvBytes = "id;name;note\n1;\"Ä, ö\";ok\n2;Test;fine\n";
$tmpCsv = tempnam(sys_get_temp_dir(), 'ui_csv_');
file_put_contents($tmpCsv, $csvBytes);
$uploadCsv = req('POST', $base, [
    'action' => 'upload_attachment',
    'csrf' => $csrf,
    'task_id' => $tid,
    'attachment' => new CURLFile($tmpCsv, 'application/vnd.ms-excel', 'export.csv'),
], $jar);
check('csv upload with browser MIME redirects', $uploadCsv['status'] === 303 && preg_match('/[?&]attached=\d+/', $uploadCsv['headers']) === 1, $uploadCsv['status'] . ' ' . $uploadCsv['headers'] . ' ' . $uploadCsv['body']);
$csvRow = $pdo->query("SELECT * FROM attachments WHERE task_id = {$tid} AND filename = 'export.csv' ORDER BY id DESC LIMIT 1")->fetch();
check('csv saved in DB with text/csv', $csvRow && $csvRow['mime_type'] === 'text/csv' && $csvRow['uploaded_by'] === 'Dev' && (int)$csvRow['size_bytes'] === strlen($csvBytes), json_encode($csvRow));
$csvToken = (string)($csvRow['token'] ?? '');
$csvFilePath = attachment_file_path($csvToken);
check('csv file stored byte-exact', $csvFilePath !== '' && is_file($csvFilePath) && file_get_contents($csvFilePath) === $csvBytes, $csvFilePath);
$pageCsv = req('GET', $base . '?open=' . $tid, null, $jar);
$threadCsv = article($pageCsv['body'], $tid);
check('thread lists csv as file with name and download button', str_contains($threadCsv, 'export.csv') && str_contains($threadCsv, 'Herunterladen') && str_contains($threadCsv, 'download.php?token=' . $csvToken));
check('csv is not shown as image preview', !str_contains($threadCsv, '<img class="attachment-thumb" src="download.php?token=' . $csvToken . '&amp;preview=1"'));
$csvDownload = req('GET', $downloadBase . '?token=' . $csvToken);
check('csv download returns exact bytes', $csvDownload['status'] === 200 && $csvDownload['body'] === $csvBytes, (string)$csvDownload['status']);
check('csv download has text/csv and attachment disposition', stripos($csvDownload['headers'], 'Content-Type: text/csv; charset=utf-8') !== false && stripos($csvDownload['headers'], 'Content-Disposition: attachment;') !== false && stripos($csvDownload['headers'], 'X-Content-Type-Options: nosniff') !== false, $csvDownload['headers']);
$csvPreview = req('GET', $downloadBase . '?token=' . $csvToken . '&preview=1');
check('csv stays an attachment even with preview=1', $csvPreview['status'] === 200 && $csvPreview['body'] === $csvBytes && stripos($csvPreview['headers'], 'Content-Disposition: attachment;') !== false, $csvPreview['headers']);

// --- upload HTML and SVG as download-only files ------------------------------
$htmlBytes = "<!DOCTYPE html>\n<html><head><title>Test</title></head><body><h1>Hallo</h1><script>alert(1)</script></body></html>\n";
$tmpHtml = tempnam(sys_get_temp_dir(), 'ui_html_');
file_put_contents($tmpHtml, $htmlBytes);
$uploadHtml = req('POST', $base, [
    'action' => 'upload_attachment',
    'csrf' => $csrf,
    'task_id' => $tid,
    'attachment' => new CURLFile($tmpHtml, 'text/html', 'seite.html'),
], $jar);
check('html upload redirects', $uploadHtml['status'] === 303 && preg_match('/[?&]attached=\d+/', $uploadHtml['headers']) === 1, $uploadHtml['status'] . ' ' . $uploadHtml['headers'] . ' ' . $uploadHtml['body']);
$htmlRow = $pdo->query("SELECT * FROM attachments WHERE task_id = {$tid} AND filename = 'seite.html' ORDER BY id DESC LIMIT 1")->fetch();
check('html saved in DB with text/html', $htmlRow && $htmlRow['mime_type'] === 'text/html' && (int)$htmlRow['size_bytes'] === strlen($htmlBytes), json_encode($htmlRow));
$htmlToken = (string)($htmlRow['token'] ?? '');
$htmlFilePath = attachment_file_path($htmlToken);
check('html file stored byte-exact', $htmlFilePath !== '' && is_file($htmlFilePath) && file_get_contents($htmlFilePath) === $htmlBytes);
$pageHtml = req('GET', $base . '?open=' . $tid, null, $jar);
$threadHtml = article($pageHtml['body'], $tid);
check('thread lists html with code icon and type label, no preview image', str_contains($threadHtml, 'seite.html') && str_contains($threadHtml, 'attachment-icon kind-code') && str_contains($threadHtml, 'class="attachment-type">HTML<') && !str_contains($threadHtml, 'attachment-thumb" src="download.php?token=' . $htmlToken));
$htmlDownload = req('GET', $downloadBase . '?token=' . $htmlToken);
check('html download is attachment with sandbox CSP and nosniff', $htmlDownload['status'] === 200 && $htmlDownload['body'] === $htmlBytes && stripos($htmlDownload['headers'], 'Content-Type: text/html; charset=utf-8') !== false && stripos($htmlDownload['headers'], 'Content-Disposition: attachment;') !== false && stripos($htmlDownload['headers'], 'X-Content-Type-Options: nosniff') !== false && stripos($htmlDownload['headers'], "Content-Security-Policy: default-src 'none'; sandbox") !== false, $htmlDownload['headers']);
$htmlPreview = req('GET', $downloadBase . '?token=' . $htmlToken . '&preview=1');
check('html stays an attachment even with preview=1', $htmlPreview['status'] === 200 && stripos($htmlPreview['headers'], 'Content-Disposition: attachment;') !== false, $htmlPreview['headers']);

$svgBytes = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><script>alert(1)</script><rect width="10" height="10" fill="#c8f560"/></svg>';
$tmpSvg = tempnam(sys_get_temp_dir(), 'ui_svg_');
file_put_contents($tmpSvg, $svgBytes);
$uploadSvg = req('POST', $base, [
    'action' => 'upload_attachment',
    'csrf' => $csrf,
    'task_id' => $tid,
    'attachment' => new CURLFile($tmpSvg, 'image/svg+xml', 'grafik.svg'),
], $jar);
check('svg upload redirects', $uploadSvg['status'] === 303 && preg_match('/[?&]attached=\d+/', $uploadSvg['headers']) === 1, $uploadSvg['status'] . ' ' . $uploadSvg['headers']);
$svgRow = $pdo->query("SELECT * FROM attachments WHERE task_id = {$tid} AND filename = 'grafik.svg' ORDER BY id DESC LIMIT 1")->fetch();
check('svg saved in DB with image/svg+xml', $svgRow && $svgRow['mime_type'] === 'image/svg+xml', json_encode($svgRow));
$svgToken = (string)($svgRow['token'] ?? '');
$svgFilePath = attachment_file_path($svgToken);
check('svg file stored byte-exact', $svgFilePath !== '' && is_file($svgFilePath) && file_get_contents($svgFilePath) === $svgBytes);
$pageSvg = req('GET', $base . '?open=' . $tid, null, $jar);
$threadSvg = article($pageSvg['body'], $tid);
check('svg has file icon entry and no inline image preview', str_contains($threadSvg, 'grafik.svg') && str_contains($threadSvg, 'class="attachment-type">SVG<') && !str_contains($threadSvg, '<img class="attachment-thumb" src="download.php?token=' . $svgToken . '&amp;preview=1"'));
$svgDownload = req('GET', $downloadBase . '?token=' . $svgToken);
check('svg download is attachment with sandbox CSP and nosniff', $svgDownload['status'] === 200 && $svgDownload['body'] === $svgBytes && stripos($svgDownload['headers'], 'Content-Type: image/svg+xml') !== false && stripos($svgDownload['headers'], 'Content-Disposition: attachment;') !== false && stripos($svgDownload['headers'], 'X-Content-Type-Options: nosniff') !== false && stripos($svgDownload['headers'], "Content-Security-Policy: default-src 'none'; sandbox") !== false, $svgDownload['headers']);
$svgPreview = req('GET', $downloadBase . '?token=' . $svgToken . '&preview=1');
check('svg stays an attachment even with preview=1', $svgPreview['status'] === 200 && stripos($svgPreview['headers'], 'Content-Disposition: attachment;') !== false, $svgPreview['headers']);

// --- invalid type through the form -------------------------------------------
$tmpPhp = tempnam(sys_get_temp_dir(), 'ui_php_');
file_put_contents($tmpPhp, '<?php echo "bad";');
$uploadPhp = req('POST', $base, [
    'action' => 'upload_attachment',
    'csrf' => $csrf,
    'task_id' => $tid,
    'attachment' => new CURLFile($tmpPhp, 'application/x-php', 'evil.php'),
], $jar);
check('php upload form is rejected (400)', $uploadPhp['status'] === 400 && str_contains($uploadPhp['body'], 'Dateityp nicht erlaubt'), $uploadPhp['status'] . ' ' . substr($uploadPhp['body'], 0, 300));
check('rejected type error lists the clear allowed types', str_contains($uploadPhp['body'], 'Dateityp nicht erlaubt. Erlaubt: ' . attachment_allowed_list() . '.'), substr($uploadPhp['body'], 0, 600));
check('rejected php upload creates no row or file', (int)$pdo->query("SELECT COUNT(*) FROM attachments WHERE filename LIKE '%evil%'")->fetchColumn() === 0);
$tmpExe = tempnam(sys_get_temp_dir(), 'ui_exe_');
file_put_contents($tmpExe, "MZ\x90\x00binary");
$uploadExe = req('POST', $base, [
    'action' => 'upload_attachment',
    'csrf' => $csrf,
    'task_id' => $tid,
    'attachment' => new CURLFile($tmpExe, 'application/octet-stream', 'setup.exe'),
], $jar);
check('exe upload form is rejected with clear message (400)', $uploadExe['status'] === 400 && str_contains($uploadExe['body'], 'Dateityp nicht erlaubt. Erlaubt: ') && str_contains($uploadExe['body'], 'html, htm'), $uploadExe['status'] . ' ' . substr($uploadExe['body'], 0, 400));

// --- delete via UI -----------------------------------------------------------
$del = req('POST', $base, [
    'action' => 'delete_attachment',
    'csrf' => $csrf,
    'task_id' => $tid,
    'attachment_id' => $attId,
    'confirm' => '1',
], $jar);
check('UI delete redirects', $del['status'] === 303 && str_contains($del['headers'], 'attachment_deleted=' . $attId), $del['status'] . ' ' . $del['headers'] . ' ' . $del['body']);
check('UI delete removes DB row', attachment_find_by_id($pdo, $attId) === null);
clearstatcache(true, $filePath);
check('UI delete removes file', $filePath !== '' && !is_file($filePath));
$afterDel = req('GET', $downloadBase . '?token=' . $token);
check('old download link returns 404 after UI delete', $afterDel['status'] === 404, (string)$afterDel['status']);
$page4 = req('GET', $base . '?attachment_deleted=' . $attId . '&open=' . $tid, null, $jar);
check('UI delete success note is shown', str_contains($page4['body'], 'Anhang gelöscht.'));
$delAgain = req('POST', $base, [
    'action' => 'delete_attachment',
    'csrf' => $csrf,
    'task_id' => $tid,
    'attachment_id' => $attId,
    'confirm' => '1',
], $jar);
check('UI delete of unknown attachment is rejected (400)', $delAgain['status'] === 400 && str_contains($delAgain['body'], 'nicht gefunden'), (string)$delAgain['status']);
$delMsg = req('POST', $base, [
    'action' => 'delete_attachment',
    'csrf' => $csrf,
    'task_id' => $tid,
    'attachment_id' => $msgAttId,
    'confirm' => '1',
], $jar);
check('UI can delete message attachment', $delMsg['status'] === 303 && attachment_find_by_id($pdo, $msgAttId) === null);

@unlink($tmpPng);
@unlink($tmpTxt);
@unlink($tmpCsv);
@unlink($tmpHtml);
@unlink($tmpSvg);
@unlink($tmpPhp);
@unlink($tmpExe);

echo "Attachment UI tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
