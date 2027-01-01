<?php
declare(strict_types=1);

// HTTP/UI tests for direct replies in uebersicht.php.
// Run against a running local PHP server:
//   php tests/reply_ui_test.php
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
$jar = sys_get_temp_dir() . '/board-test-cookies-reply.txt';
$jarAnon = sys_get_temp_dir() . '/board-test-cookies-reply-anon.txt';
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
        echo "FAIL: {$name}" . ($detail !== '' ? ' -- ' . substr($detail, 0, 600) : '') . "\n";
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
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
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
    if (preg_match('/<article class="thread panel" id="task-' . $taskId . '".*?<\/article>/s', $html, $m) === 1) {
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
$pdo->exec("INSERT INTO tasks (project_id, request_key, title, body, status, created_at, updated_at) VALUES ({$pid}, 'reply-ui-1', 'Auftrag mit Antworten', 'Body', 'open', '{$now}', '{$now}')");
$tid = (int)$pdo->lastInsertId();
$insertMsg = $pdo->prepare('INSERT INTO messages (task_id, agent, text, is_question, reply_to, is_system, deleted_at, created_at) VALUES (?, ?, ?, 0, ?, ?, ?, ?)');
$insertMsg->execute([$tid, 'Buffy', 'Erste Nachricht von Buffy', null, 0, null, $now]);
$m1 = (int)$pdo->lastInsertId();
$insertMsg->execute([$tid, 'Buddy', 'Antwort von Buddy auf Buffy', $m1, 0, null, $now]);
$m2 = (int)$pdo->lastInsertId();
$insertMsg->execute([$tid, 'Buffy', 'Spätere Nachricht nach Buddys Antwort', null, 0, null, $now]);
$m3 = (int)$pdo->lastInsertId();
$insertMsg->execute([$tid, 'Buddy', 'Gelöschte Nachricht', null, 0, $now, $now]);
$m4 = (int)$pdo->lastInsertId();
$insertMsg->execute([$tid, 'Buddy', 'Systemzeile', null, 1, null, $now]);
$m5 = (int)$pdo->lastInsertId();

$pngBytes = (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
$tmpPng = tempnam(sys_get_temp_dir(), 'reply_png_');
file_put_contents($tmpPng, $pngBytes);

// --- login ------------------------------------------------------------------
$get = req('GET', $base, null, $jar);
check('login page returns 200', $get['status'] === 200 && str_contains($get['body'], 'Anmeldung'), (string)$get['status']);
$login = req('POST', $base, ['action' => 'login', 'csrf' => csrf($get['body']), 'password' => $viewPassword], $jar);
check('login redirects', $login['status'] === 303, (string)$login['status']);
$page = req('GET', $base . '?open=' . $tid, null, $jar);
check('overview returns 200 after login', $page['status'] === 200);
$token = csrf($page['body']);
check('overview has csrf', $token !== '');
$thread = article($page['body'], $tid);
check('overview keeps attachment CSP', stripos($page['headers'], "Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'") !== false, $page['headers']);

// --- reply controls ---------------------------------------------------------
check('every normal message has a visible reply button', substr_count($thread, '<summary>Antworten</summary>') === 3, 'count=' . substr_count($thread, '<summary>Antworten</summary>'));
check('reply forms target the three normal messages', str_contains($thread, 'name="reply_to" value="' . $m1 . '"') && str_contains($thread, 'name="reply_to" value="' . $m2 . '"') && str_contains($thread, 'name="reply_to" value="' . $m3 . '"'));
check('deleted and system messages have no reply form', !str_contains($thread, 'name="reply_to" value="' . $m4 . '"') && !str_contains($thread, 'name="reply_to" value="' . $m5 . '"'));
check('reply form uploads files with the normal allowed types', str_contains($thread, 'value="reply_message"') && str_contains($thread, 'enctype="multipart/form-data"') && str_contains($thread, 'name="text"') && str_contains($thread, 'name="attachment"') && str_contains($thread, 'accept=".' . implode(',.', array_keys(attachment_allowed_types())) . '"'));
check('message actions are grouped in one tidy action row', substr_count($thread, '<div class="chat-actions">') === 3 && substr_count($thread, 'class="chat-reply"') === 3);
check('reply button styles cover alignment, open state and mobile', str_contains($page['body'], '.chat-reply>summary::before') && str_contains($page['body'], '.chat-turn.right .chat-actions') && str_contains($page['body'], '.chat-reply[open]>summary') && str_contains($page['body'], '@media(max-width:640px)'));
$posM1 = strpos($thread, 'Erste Nachricht von Buffy');
$posM2 = strpos($thread, 'Antwort von Buddy auf Buffy');
$posM3 = strpos($thread, 'Spätere Nachricht nach Buddys Antwort');
check('existing reply is directly under its parent before the next message', $posM1 !== false && $posM2 !== false && $posM3 !== false && $posM1 < $posM2 && $posM2 < $posM3, "$posM1/$posM2/$posM3");

// --- auth, csrf and empty text ----------------------------------------------
$anonGet = req('GET', $base, null, $jarAnon);
$anonCsrf = csrf($anonGet['body']);
$anon = req('POST', $base, ['action' => 'reply_message', 'csrf' => $anonCsrf, 'task_id' => $tid, 'reply_to' => $m1, 'text' => 'x'], $jarAnon);
check('reply without login is rejected (403)', $anon['status'] === 403, (string)$anon['status']);
$badCsrf = req('POST', $base, ['action' => 'reply_message', 'csrf' => 'wrong', 'task_id' => $tid, 'reply_to' => $m1, 'text' => 'x']);
check('reply with wrong csrf is rejected (400)', $badCsrf['status'] === 400, (string)$badCsrf['status']);
$countBefore = (int)$pdo->query("SELECT COUNT(*) FROM messages WHERE task_id = {$tid}")->fetchColumn();
$empty = req('POST', $base, ['action' => 'reply_message', 'csrf' => $token, 'task_id' => $tid, 'reply_to' => $m1, 'text' => '   '], $jar);
$countAfter = (int)$pdo->query("SELECT COUNT(*) FROM messages WHERE task_id = {$tid}")->fetchColumn();
check('empty reply text returns 400 and changes nothing', $empty['status'] === 400 && $countBefore === $countAfter, $empty['status'] . " before=$countBefore after=$countAfter");
check('empty reply text shows the error and keeps the field open', str_contains($empty['body'], 'Bitte eine Antwort eingeben.') && preg_match('/<details class="chat-reply" open>/', $empty['body']) === 1);
$toDeleted = req('POST', $base, ['action' => 'reply_message', 'csrf' => $token, 'task_id' => $tid, 'reply_to' => $m4, 'text' => 'Antwort an gelöscht'], $jar);
check('reply to deleted message is rejected (400)', $toDeleted['status'] === 400 && str_contains($toDeleted['body'], 'nicht gefunden'), (string)$toDeleted['status']);
$toSystem = req('POST', $base, ['action' => 'reply_message', 'csrf' => $token, 'task_id' => $tid, 'reply_to' => $m5, 'text' => 'Antwort an System'], $jar);
check('reply to system message is rejected (400)', $toSystem['status'] === 400, (string)$toSystem['status']);

// --- reply without image ----------------------------------------------------
$reply = req('POST', $base, ['action' => 'reply_message', 'csrf' => $token, 'task_id' => $tid, 'reply_to' => $m1, 'text' => 'Dev Antwort ohne Bild'], $jar);
check('reply without image redirects', $reply['status'] === 303 && preg_match('/[?&]replied=(\d+)/', $reply['headers'], $m) === 1, $reply['status'] . ' ' . $reply['headers']);
$replyId = (int)($m[1] ?? 0);
$row = $pdo->query("SELECT * FROM messages WHERE id = {$replyId}")->fetch();
check('reply is stored as normal message with reply_to', $row && $row['agent'] === 'Dev' && $row['text'] === 'Dev Antwort ohne Bild' && (int)$row['reply_to'] === $m1 && (int)$row['is_system'] === 0 && (int)$row['is_question'] === 0, json_encode($row));
$page2 = req('GET', $base . '?open=' . $tid . '&replied=' . $replyId, null, $jar);
$thread2 = article($page2['body'], $tid);
check('saved note is shown', str_contains($page2['body'], 'Antwort gespeichert.'));
$posReply = strpos($thread2, 'Dev Antwort ohne Bild');
$posM3b = strpos($thread2, 'Spätere Nachricht nach Buddys Antwort');
check('new reply appears directly under its parent before the later message', $posReply !== false && $posM3b !== false && $posReply < $posM3b, "$posReply/$posM3b");
check('reply shows sender Dev and time', preg_match('/<span class="chat-name">Dev<\/span>.*?Dev Antwort ohne Bild/s', $thread2) === 1);

// --- reply with image -------------------------------------------------------
$withImage = req('POST', $base, [
    'action' => 'reply_message',
    'csrf' => $token,
    'task_id' => $tid,
    'reply_to' => $m3,
    'text' => 'Dev Antwort mit Bild',
    'attachment' => new CURLFile($tmpPng, 'image/png', 'antwort.png'),
], $jar);
check('reply with image redirects', $withImage['status'] === 303 && preg_match('/[?&]replied=(\d+)/', $withImage['headers'], $m2match) === 1, $withImage['status'] . ' ' . $withImage['headers']);
$imageReplyId = (int)($m2match[1] ?? 0);
$imageReply = $pdo->query("SELECT * FROM messages WHERE id = {$imageReplyId}")->fetch();
check('image reply is stored with reply_to', $imageReply && $imageReply['agent'] === 'Dev' && $imageReply['text'] === 'Dev Antwort mit Bild' && (int)$imageReply['reply_to'] === $m3, json_encode($imageReply));
$att = $pdo->query("SELECT * FROM attachments WHERE message_id = {$imageReplyId} ORDER BY id DESC LIMIT 1")->fetch();
check('attachment belongs to the new reply message', $att && $att['filename'] === 'antwort.png' && $att['uploaded_by'] === 'Dev' && $att['mime_type'] === 'image/png' && (int)$att['size_bytes'] === strlen($pngBytes) && (int)$att['task_id'] === $tid, json_encode($att));
$attId = (int)($att['id'] ?? 0);
$attToken = (string)($att['token'] ?? '');
$filePath = attachment_file_path($attToken);
clearstatcache(true, $filePath);
check('attachment file is stored', $filePath !== '' && is_file($filePath) && file_get_contents($filePath) === $pngBytes);
$page3 = req('GET', $base . '?open=' . $tid, null, $jar);
$thread3 = article($page3['body'], $tid);
$posImageReply = strpos($thread3, 'Dev Antwort mit Bild');
$posM3c = strpos($thread3, 'Spätere Nachricht nach Buddys Antwort');
check('image reply appears directly under its parent', $posM3c !== false && $posImageReply !== false && $posM3c < $posImageReply, "$posM3c/$posImageReply");
check('image preview is shown in the reply', str_contains($thread3, '<img class="attachment-thumb" src="download.php?token=' . $attToken . '&amp;preview=1"') && str_contains($thread3, 'alt="Vorschau: antwort.png"'));
$preview = req('GET', $downloadBase . '?token=' . $attToken . '&preview=1');
check('preview endpoint returns the image inline', $preview['status'] === 200 && $preview['body'] === $pngBytes && stripos($preview['headers'], 'Content-Type: image/png') !== false && stripos($preview['headers'], 'Content-Disposition: inline;') !== false, $preview['headers']);

// --- reply with CSV ---------------------------------------------------------
$csvBytes = "id;name;note\n1;\"Ä, ö\";ok\n2;Test;fine\n";
$tmpCsv = tempnam(sys_get_temp_dir(), 'reply_csv_');
file_put_contents($tmpCsv, $csvBytes);
$withCsv = req('POST', $base, [
    'action' => 'reply_message',
    'csrf' => $token,
    'task_id' => $tid,
    'reply_to' => $m1,
    'text' => 'Dev Antwort mit CSV',
    'attachment' => new CURLFile($tmpCsv, 'text/csv', 'antwort.csv'),
], $jar);
check('reply with csv redirects', $withCsv['status'] === 303 && preg_match('/[?&]replied=(\d+)/', $withCsv['headers'], $mCsv) === 1, $withCsv['status'] . ' ' . $withCsv['headers']);
$csvReplyId = (int)($mCsv[1] ?? 0);
$csvReply = $csvReplyId > 0 ? $pdo->query("SELECT * FROM messages WHERE id = {$csvReplyId}")->fetch() : false;
check('csv reply is stored with reply_to', $csvReply && $csvReply['agent'] === 'Dev' && $csvReply['text'] === 'Dev Antwort mit CSV' && (int)$csvReply['reply_to'] === $m1, json_encode($csvReply));
$csvAtt = $pdo->query("SELECT * FROM attachments WHERE message_id = {$csvReplyId} ORDER BY id DESC LIMIT 1")->fetch();
check('csv attachment belongs to the new reply message', $csvAtt && $csvAtt['filename'] === 'antwort.csv' && $csvAtt['uploaded_by'] === 'Dev' && $csvAtt['mime_type'] === 'text/csv' && (int)$csvAtt['size_bytes'] === strlen($csvBytes) && (int)$csvAtt['task_id'] === $tid, json_encode($csvAtt));
$csvAttId = (int)($csvAtt['id'] ?? 0);
$csvToken = (string)($csvAtt['token'] ?? '');
$csvFilePath = attachment_file_path($csvToken);
clearstatcache(true, $csvFilePath);
check('csv reply attachment file is stored byte-exact', $csvFilePath !== '' && is_file($csvFilePath) && file_get_contents($csvFilePath) === $csvBytes);
$pageCsv = req('GET', $base . '?open=' . $tid, null, $jar);
$threadCsv = article($pageCsv['body'], $tid);
check('csv reply shows file entry without image preview', str_contains($threadCsv, 'antwort.csv') && str_contains($threadCsv, 'download.php?token=' . $csvToken) && !str_contains($threadCsv, '<img class="attachment-thumb" src="download.php?token=' . $csvToken . '&amp;preview=1"'));
$csvDownload = req('GET', $downloadBase . '?token=' . $csvToken);
check('csv reply download returns exact bytes with text/csv attachment', $csvDownload['status'] === 200 && $csvDownload['body'] === $csvBytes && stripos($csvDownload['headers'], 'Content-Type: text/csv; charset=utf-8') !== false && stripos($csvDownload['headers'], 'Content-Disposition: attachment;') !== false && stripos($csvDownload['headers'], 'X-Content-Type-Options: nosniff') !== false, $csvDownload['headers']);

// --- nested reply to a reply ------------------------------------------------
$nested = req('POST', $base, ['action' => 'reply_message', 'csrf' => $token, 'task_id' => $tid, 'reply_to' => $m2, 'text' => 'Antwort auf Antwort'], $jar);
check('reply to a reply redirects', $nested['status'] === 303, (string)$nested['status']);
preg_match('/[?&]replied=(\d+)/', $nested['headers'], $m3match);
$nestedId = (int)($m3match[1] ?? 0);
$nestedRow = $nestedId > 0 ? $pdo->query("SELECT * FROM messages WHERE id = {$nestedId}")->fetch() : false;
check('reply to a reply points to that reply', $nestedRow && (int)$nestedRow['reply_to'] === $m2, json_encode($nestedRow));
$page4 = req('GET', $base . '?open=' . $tid, null, $jar);
$thread4 = article($page4['body'], $tid);
check('reply to a reply renders nested under its parent', strpos($thread4, 'Antwort von Buddy auf Buffy') !== false && strpos($thread4, 'Antwort auf Antwort') !== false && strpos($thread4, 'Antwort von Buddy auf Buffy') < strpos($thread4, 'Antwort auf Antwort') && strpos($thread4, 'Antwort auf Antwort') < strpos($thread4, 'Spätere Nachricht nach Buddys Antwort'));

// --- invalid file type in a reply -------------------------------------------
$tmpPhp = tempnam(sys_get_temp_dir(), 'reply_php_');
file_put_contents($tmpPhp, '<?php echo "bad";');
$countBefore = (int)$pdo->query("SELECT COUNT(*) FROM messages WHERE task_id = {$tid}")->fetchColumn();
$badFile = req('POST', $base, [
    'action' => 'reply_message',
    'csrf' => $token,
    'task_id' => $tid,
    'reply_to' => $m1,
    'text' => 'Mit PHP',
    'attachment' => new CURLFile($tmpPhp, 'application/x-php', 'evil.php'),
], $jar);
$countAfter = (int)$pdo->query("SELECT COUNT(*) FROM messages WHERE task_id = {$tid}")->fetchColumn();
check('php attachment in a reply is rejected without a message', $badFile['status'] === 400 && str_contains($badFile['body'], 'Dateityp nicht erlaubt') && $countBefore === $countAfter, $badFile['status'] . " $countBefore/$countAfter");

// --- reply reopens a closed task -------------------------------------------
$pdo->exec("UPDATE tasks SET status = 'done', attempts = 1 WHERE id = {$tid}");
$reopen = req('POST', $base, ['action' => 'reply_message', 'csrf' => $token, 'task_id' => $tid, 'reply_to' => $m1, 'text' => 'Antwort öffnet wieder'], $jar);
$taskStatus = (string)$pdo->query("SELECT status FROM tasks WHERE id = {$tid}")->fetchColumn();
check('reply to a closed task reopens it', $reopen['status'] === 303 && $taskStatus === 'open', $reopen['status'] . ' ' . $taskStatus);

// --- MCP get_task sees the reply with reply_to ------------------------------
$mcp = mcp_call_tool($config, ['name' => 'web'], 'get_task', ['task_id' => $tid]);
$mcpData = json_decode($mcp['text'], true);
$found = null;
foreach (($mcpData['messages'] ?? []) as $msg) {
    if ((int)$msg['id'] === $replyId) {
        $found = $msg;
        break;
    }
}
check('MCP get_task lists the reply with reply_to', $mcp['isError'] === false && $found !== null && (int)$found['reply_to'] === $m1 && $found['agent'] === 'Dev' && $found['text'] === 'Dev Antwort ohne Bild', $mcp['text']);

// Cleanup files created by this test.
if ($attId > 0) {
    try {
        attachment_delete_row($pdo, $config, null, $attId, $tid, true);
    } catch (Throwable $e) {
        @unlink($filePath);
    }
}
if ($csvAttId > 0) {
    try {
        attachment_delete_row($pdo, $config, null, $csvAttId, $tid, true);
    } catch (Throwable $e) {
        @unlink($csvFilePath);
    }
}
@unlink($tmpPng);
@unlink($tmpCsv);
@unlink($tmpPhp);

echo "Reply UI tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
