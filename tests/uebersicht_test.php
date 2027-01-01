<?php
declare(strict_types=1);

// UI tests for uebersicht.php against a running test server.
// Run: php tests/uebersicht_test.php
// Env: BOARD_TEST_DB_HOST, BOARD_TEST_DB_PORT, BOARD_TEST_DB_NAME,
//      BOARD_TEST_DB_USER, BOARD_TEST_DB_PASS, BOARD_TEST_URL,
//      BOARD_TEST_VIEW_PASSWORD.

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
    'tokens' => [['name' => 'web'], ['name' => 'lokal']],
    'lease_minutes' => 15,
    'max_attempts' => 3,
    'max_text_length' => 20000,
];
$pdo = db($config);
$base = getenv('BOARD_TEST_URL') ?: 'http://127.0.0.1:8099/ai-messages/uebersicht.php';
$viewPassword = getenv('BOARD_TEST_VIEW_PASSWORD') ?: 'geheim123';
$jar = sys_get_temp_dir() . '/board-test-cookies-ui.txt';
$jarAnon = sys_get_temp_dir() . '/board-test-cookies-anon.txt';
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
        echo "FAIL: {$name}" . ($detail !== '' ? ' -- ' . substr($detail, 0, 400) : '') . "\n";
    }
}

function tool(string $name, array $args, string $client = 'web'): array
{
    global $config;
    $res = mcp_call_tool($config, ['name' => $client], $name, $args);
    $data = json_decode($res['text'], true);
    if ($res['isError']) {
        check("tool $name ok", false, $res['text']);
    }
    return $data;
}

function req(string $method, string $url, ?array $post = null, string $cookieJar = ''): array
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
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $headers = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    return ['status' => $status, 'headers' => $headers, 'body' => $body];
}

function csrf(string $html): string
{
    if (preg_match('/name="csrf" value="([a-f0-9]+)"/', $html, $m) === 1) {
        return $m[1];
    }
    return '';
}

/** Thread HTML of one conversation. */
function article(string $html, int $taskId): string
{
    if (preg_match('/<article class="thread panel" id="task-' . $taskId . '" .*?<\/article>/s', $html, $m) === 1) {
        return $m[0];
    }
    return '';
}

/** List item HTML of one conversation. */
function conv(string $html, int $taskId): string
{
    if (preg_match('/<a class="conv[^"]*" href="uebersicht\.php\?open=' . $taskId . '[^"]*#task-' . $taskId . '".*?<\/a>/s', $html, $m) === 1) {
        return $m[0];
    }
    return '';
}

/** Text inside the chat-quote blocks. */
function quoteTexts(string $articleHtml): string
{
    if (preg_match_all('/<div class="chat-quote">.*?<\/div>/s', $articleHtml, $m) > 0) {
        return implode("\n", $m[0]);
    }
    return '';
}

// --- fixtures ---------------------------------------------------------------
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['agent_names', 'task_reads', 'messages', 'tasks', 'projects'] as $table) {
    $pdo->exec("TRUNCATE TABLE {$table}");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

$pdo->exec("INSERT INTO agent_names (token_name, display_name) VALUES ('web', 'Buffy'), ('lokal', 'Buddy')");
tool('create_project', ['name' => 'website', 'description' => 'Webseite']);
tool('create_project', ['name' => 'archiv'], 'lokal');

// Task 1: question, answer with reply_to, done (the thread from Dev's example).
$t1 = tool('create_task', ['project' => 'website', 'title' => 'Hallo Buddy', 'body' => 'Wie weit ist das Team?', 'request_key' => 'ui-1']);
$tid1 = (int)$t1['task']['id'];
$c1 = tool('claim_task', ['project' => 'website'], 'lokal');
$q1 = tool('add_message', ['task_id' => $tid1, 'text' => 'Hallo Buddy, wie weit ist das Team?', 'is_question' => true, 'claim_id' => $c1['task']['claim_id']], 'lokal');
$q1id = (int)$q1['message']['id'];
$a1 = tool('add_message', ['task_id' => $tid1, 'text' => 'Das Team steht, wir können starten.', 'reply_to' => $q1id], 'web');
$c2 = tool('claim_task', ['project' => 'website'], 'lokal');
tool('finish_task', ['task_id' => $tid1, 'claim_id' => $c2['task']['claim_id'], 'ok' => true, 'result' => 'Team steht.'], 'lokal');
// Closed task gets a reply that reopens it, then it is finished again:
$t4 = tool('create_task', ['project' => 'website', 'title' => 'Wieder geöffnet', 'body' => 'B', 'request_key' => 'ui-4']);
$tid4 = (int)$t4['task']['id'];
$c4 = tool('claim_task', ['project' => 'website'], 'lokal');
$aid4 = tool('add_message', ['task_id' => $tid4, 'text' => 'Erster Durchlauf.', 'claim_id' => $c4['task']['claim_id']], 'lokal');
tool('finish_task', ['task_id' => $tid4, 'claim_id' => $c4['task']['claim_id'], 'ok' => true, 'result' => 'Alt.'], 'lokal');
tool('add_message', ['task_id' => $tid4, 'text' => 'Bitte noch eine Datei.', 'reply_to' => (int)$aid4['message']['id']], 'web');
// Task 4 is now open and keeps the old result.

// Task 2: old-style task without is_question / reply_to, open, with link and code.
$t2 = tool('create_task', ['project' => 'website', 'title' => 'Alte Aufgabe', 'body' => 'Alter Auftrag.', 'request_key' => 'ui-2']);
$tid2 = (int)$t2['task']['id'];
$pdo->exec("INSERT INTO messages (task_id, agent, text, created_at) VALUES
    ({$tid2}, 'Buffy', 'Alte Nachricht ohne Bezug', '2026-12-01 09:00:00'),
    ({$tid2}, 'Buddy', 'Alte Antwort ohne Bezug', '2026-12-01 09:05:00')");
$linkMsg = tool('add_message', ['task_id' => $tid2, 'text' => 'Siehe https://example.com/doku. Und `demo.php` bitte prüfen.', 'reply_to' => null], 'web');

// Task 3: cancelled with a broken reply_to, a cross-task reply_to, XSS and a long question.
$t3 = tool('create_task', ['project' => 'website', 'title' => 'Kaputte Referenz', 'body' => 'B', 'request_key' => 'ui-3']);
$tid3 = (int)$t3['task']['id'];
$longText = str_repeat('Sehr lange Frage ', 30) . '<b>Ende</b>';
$pdo->prepare("INSERT INTO messages (task_id, agent, text, is_question, reply_to, created_at) VALUES (?, 'Buffy', ?, 1, NULL, '2026-12-28 10:00:00')")
    ->execute([$tid3, $longText]);
$longQid = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO messages (task_id, agent, text, is_question, reply_to, created_at) VALUES (?, 'Buddy', ?, 0, ?, '2026-12-28 10:05:00')")
    ->execute([$tid3, '<script>alert("xss")</script> & "zitat"', $longQid]);
$pdo->exec("INSERT INTO messages (task_id, agent, text, is_question, reply_to, created_at) VALUES
    ({$tid3}, 'Buffy', 'Antwort mit kaputtem Bezug', 0, 999999, '2026-12-28 10:10:00'),
    ({$tid3}, 'Buddy', 'Antwort mit Bezug auf andere Aufgabe', 0, {$q1id}, '2026-12-28 10:15:00')");
tool('cancel_task', ['task_id' => $tid3]);

// Task 5: failed. Task 6: in_progress (with future lease).
$t5 = tool('create_task', ['project' => 'archiv', 'title' => 'Fehlgeschlagen', 'body' => 'B', 'request_key' => 'ui-5']);
$tid5 = (int)$t5['task']['id'];
$pdo->exec("UPDATE tasks SET status = 'failed', result = 'Ging schief.' WHERE id = {$tid5}");
$t6 = tool('create_task', ['project' => 'archiv', 'title' => 'In Arbeit', 'body' => 'B', 'request_key' => 'ui-6']);
$tid6 = (int)$t6['task']['id'];
$pdo->exec("UPDATE tasks SET status = 'in_progress', claim_id = 'abc', lease_until = '2030-01-01 00:00:00', updated_at = '2026-01-01 00:00:00' WHERE id = {$tid6}");

// Task 7: waiting for an answer (shown in the queue on top).
$t7 = tool('create_task', ['project' => 'website', 'title' => 'Wartende Frage', 'body' => 'B', 'request_key' => 'ui-7']);
$tid7 = (int)$t7['task']['id'];
$pdo->exec("UPDATE tasks SET status = 'in_progress', claim_id = 'abc7', lease_until = '2030-01-01 00:00:00' WHERE id = {$tid7}");
$w7 = tool('set_waiting', ['task_id' => $tid7, 'claim_id' => 'abc7', 'question' => 'Welche Farbe soll der Button haben?', 'waiting_for' => 'Dev'], 'lokal');
$q7id = (int)$w7['message']['id'];

// Task 8: in_progress with expired lease -> derived "liegen geblieben".
$t8 = tool('create_task', ['project' => 'website', 'title' => 'Liegen geblieben', 'body' => 'B', 'request_key' => 'ui-8']);
$tid8 = (int)$t8['task']['id'];
$pdo->exec("UPDATE tasks SET status = 'in_progress', claim_id = 'stuck', lease_until = '2020-01-01 00:00:00', updated_at = '2026-01-01 00:00:00' WHERE id = {$tid8}");

// --- anonymous access -------------------------------------------------------
$anon = req('GET', $base, null, $jarAnon);
check('anonymous gets login page', $anon['status'] === 200 && str_contains($anon['body'], 'Anmeldung') && str_contains($anon['body'], 'name="password"'));
check('login page is neutral', str_contains($anon['body'], '<title>Anmeldung</title>') && str_contains($anon['body'], 'Interner Bereich') && str_contains($anon['body'], 'Bitte melde dich an.') && !str_contains($anon['body'], 'Agent-Board') && !str_contains($anon['body'], 'AI-Board') && !preg_match('/projekt|aufgabe|agent|\bKI\b|config\.php|brand-mark/i', $anon['body']));
check('anonymous sees no data', !str_contains($anon['body'], 'Hallo Buddy') && !str_contains($anon['body'], 'class="conv-list"') && !str_contains($anon['body'], 'Kaputte Referenz') && !str_contains($anon['body'], '>website</h2>'));
check('security header nosniff', stripos($anon['headers'], 'X-Content-Type-Options: nosniff') !== false);
check('security header frame', stripos($anon['headers'], 'X-Frame-Options: DENY') !== false);
check('security header referrer', stripos($anon['headers'], 'Referrer-Policy: no-referrer') !== false);
check('security header csp', stripos($anon['headers'], "Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'") !== false);
check('security header cache', stripos($anon['headers'], 'Cache-Control: no-store') !== false);

$loginCsrf = csrf($anon['body']);
check('login page has csrf', $loginCsrf !== '');
$badCsrf = req('POST', $base, ['action' => 'login', 'csrf' => 'falsch', 'password' => $viewPassword], $jarAnon);
check('login without valid csrf is 400', $badCsrf['status'] === 400 && str_contains($badCsrf['body'], 'Ungültige Anfrage'));
$badPw = req('POST', $base, ['action' => 'login', 'csrf' => $loginCsrf, 'password' => 'falsch'], $jarAnon);
check('wrong password is 401', $badPw['status'] === 401 && str_contains($badPw['body'], 'Falsches Passwort'));
$login = req('POST', $base, ['action' => 'login', 'csrf' => $loginCsrf, 'password' => $viewPassword], $jarAnon);
check('login redirects', $login['status'] === 303 && stripos($login['headers'], 'Location: uebersicht.php') !== false);

// save_agents without login -> 403 (valid CSRF token, fresh session, not logged in)
$jar2 = sys_get_temp_dir() . '/board-test-cookies-ui2.txt';
@unlink($jar2);
$fresh = req('GET', $base, null, $jar2);
$noLogin = req('POST', $base, ['action' => 'save_agents', 'csrf' => csrf($fresh['body']), 'display_name' => ['web' => 'X']], $jar2);
check('save_agents without login is 403', $noLogin['status'] === 403 && str_contains($noLogin['body'], 'Bitte zuerst anmelden'));
check('save_agents without login changes nothing', (string)$pdo->query("SELECT display_name FROM agent_names WHERE token_name = 'web'")->fetchColumn() === 'Buffy');
$noLoginAnswer = req('POST', $base, ['action' => 'answer_task', 'csrf' => csrf($fresh['body']), 'task_id' => $tid7, 'text' => 'Heimliche Antwort.'], $jar2);
check('answer_task without login is 403', $noLoginAnswer['status'] === 403 && str_contains($noLoginAnswer['body'], 'Bitte zuerst anmelden'));
check('answer_task without login changes nothing', (string)$pdo->query("SELECT status FROM tasks WHERE id = {$tid7}")->fetchColumn() === 'waiting');
$noLoginDelete = req('POST', $base, ['action' => 'delete_message', 'csrf' => csrf($fresh['body']), 'task_id' => $tid1, 'message_id' => $q1id, 'confirm' => '1'], $jar2);
check('delete_message without login is 403', $noLoginDelete['status'] === 403 && str_contains($noLoginDelete['body'], 'Bitte zuerst anmelden'));
check('delete_message without login changes nothing', $pdo->query("SELECT deleted_at FROM messages WHERE id = {$q1id}")->fetchColumn() === null);

// --- logged in page (first visit records the seen state) ---------------------
$page = req('GET', $base, null, $jarAnon);
$html = $page['body'];
check('page is 200', $page['status'] === 200);
check('no script tag', stripos($html, '<script') === false);
check('no external resources', stripos($html, '<link') === false && !preg_match('/\ssrc=/', $html));
check('no inline event handlers', !preg_match('/\son(click|load|error|mouseover)=/i', $html));
$pageCsrf = csrf($html);
check('page has csrf', $pageCsrf !== '');

// Design markers: messenger layout, two panes on desktop, single column on mobile.
check('design workspace grid', str_contains($html, 'class="workspace"') && str_contains($html, 'grid-template-columns: 320px minmax(0, 1fr)'));
check('design conv list and threads', str_contains($html, 'class="panel conv-panel" id="liste"') && str_contains($html, 'class="threads"'));
check('design thread anchors', str_contains($html, '.thread:target { display: block; }') && str_contains($html, 'href="uebersicht.php?open=' . $tid1 . '#task-' . $tid1 . '"'));
check('design active css per task', str_contains($html, 'body:has(#task-' . $tid1 . ':target) .conv[href$="#task-' . $tid1 . '"]'));
check('design mobile hides list in thread', str_contains($html, '.workspace:has(.thread:target) .conv-panel { display: none; }'));
check('design back link', str_contains($html, 'class="back-link" href="#liste"'));
check('design sticky list on desktop', str_contains($html, '.conv-panel { position: sticky;'));
check('design light and dark palettes', str_contains($html, '--chat-bg: #f6f7fa;') && str_contains($html, '@media (prefers-color-scheme: dark)') && str_contains($html, '--chat-bg: #111720;'));
check('design bubble variables', str_contains($html, '--chat-right-bg: #e7efff;') && str_contains($html, '--chat-left-bg: #ffffff;'));
check('design focus ring', str_contains($html, ':focus-visible { outline: 2px solid var(--accent);'));
check('design link and code styles', str_contains($html, '.chat-text a {') && str_contains($html, '.chat-text code {'));

// Conversation list: one item per task, preview, status, project, time.
check('list header', str_contains($html, '<h2 class="panel-title">Unterhaltungen</h2>'));
check('list summary', str_contains($html, '8 Unterhaltungen'));
check('status tabs with counters', str_contains($html, 'class="status-tabs"') && preg_match('/class="status-tab[^"]*"[^>]*>Alle <span class="status-count">8<\/span>/', $html) === 1 && preg_match('/class="status-tab[^"]*"[^>]*>Wartet auf Antwort <span class="status-count">1<\/span>/', $html) === 1 && preg_match('/class="status-tab[^"]*"[^>]*>In Arbeit <span class="status-count">2<\/span>/', $html) === 1);
check('queue panel on top', str_contains($html, 'class="panel queue-panel"') && str_contains($html, 'id="queue-title">Wartet auf Antwort') && str_contains($html, '#' . $tid7 . ' Wartende Frage') && str_contains($html, 'Welche Farbe soll der Button haben?') && str_contains($html, 'Antwort als Dev') && str_contains($html, 'name="action" value="answer_task"') && str_contains($html, 'name="task_id" value="' . $tid7 . '"') && str_contains($html, 'name="text"'));
check('queue is above the toolbar', strpos($html, 'queue-panel') < strpos($html, 'class="panel toolbar"'));
$c1 = conv($html, $tid1);
check('conv item exists', $c1 !== '');
check('conv title and preview', str_contains($c1, 'Hallo Buddy') && str_contains($c1, 'Team steht.'));
check('conv status badge done', str_contains($c1, 'badge st-done') && str_contains($c1, 'Erledigt'));
check('conv project and time', str_contains($c1, 'conv-project">website<') && preg_match('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', $c1) === 1);
check('conv avatar initial', preg_match('/conv-avatar" aria-hidden="true">B<\/span>/', $c1) === 1);
$c6 = conv($html, $tid6);
check('conv without messages', str_contains($c6, 'Noch keine Nachrichten') && str_contains($c6, 'conv-avatar" aria-hidden="true">#</span>') && str_contains($c6, 'badge st-in_progress'));
check('conv in_progress with future lease is not stuck', !str_contains($c6, 'stuck-tag'));
$c7 = conv($html, $tid7);
check('conv waiting badge', str_contains($c7, 'badge st-waiting') && str_contains($c7, 'Wartet auf Antwort') && !str_contains($c7, 'stuck-tag'));
$c8 = conv($html, $tid8);
check('conv stuck marker derived', str_contains($c8, 'badge st-in_progress') && str_contains($c8, 'class="stuck-tag"') && str_contains($c8, 'liegen geblieben'));
check('first visit has no unread marker', !str_contains($html, 'class="conv-new"') && !str_contains($html, ' unread"'));

// Sorting by last activity: the task with the newest message comes first.
$order = [];
if (preg_match_all('/<a class="conv[^"]*" href="uebersicht\.php\?open=(\d+)/', $html, $m) > 0) {
    $order = array_map('intval', $m[1]);
}
$expectedOrder = array_map('intval', $pdo->query('SELECT t.id FROM tasks t ORDER BY COALESCE((SELECT MAX(m.created_at) FROM messages m WHERE m.task_id = t.id), t.updated_at) DESC, t.id DESC')->fetchAll(PDO::FETCH_COLUMN));
check('list sorted by last activity', $order !== [] && $order === $expectedOrder && array_search($tid2, $order, true) < array_search($tid4, $order, true) && array_search($tid3, $order, true) < array_search($tid6, $order, true), json_encode($order) . ' vs ' . json_encode($expectedOrder));

// Task 1 thread: done, question + answer in one chat.
$a1html = article($html, $tid1);
check('task1 thread exists', $a1html !== '' && str_contains($a1html, 'id="task-title-' . $tid1 . '"'));
check('task1 header title', str_contains($a1html, '<h2 id="task-title-' . $tid1 . '">Hallo Buddy</h2>'));
check('task1 shows done badge', str_contains($a1html, 'badge st-done') && str_contains($a1html, 'Erledigt'));
check('task1 header last writer and time', str_contains($a1html, 'Zuletzt: Buddy · ') && str_contains($a1html, 'Projekt: website'));
check('task1 closed hint', str_contains($a1html, 'reply-hint is-closed') && str_contains($a1html, 'öffnet die Aufgabe wieder auf „Offen“'));
check('task1 result not duplicated as box', !str_contains($a1html, 'class="result"') && !str_contains($a1html, 'Ergebnis:'));
check('task1 status lines in thread', substr_count($a1html, 'class="chat-system"') === 5 && str_contains($a1html, '<strong>Buddy</strong> übernommen') && str_contains($a1html, '<strong>Buddy</strong> wartet auf Antwort') && str_contains($a1html, '<strong>Buffy</strong> Antwort erhalten') && str_contains($a1html, '<strong>Buddy</strong> erledigt') && preg_match('/class="chat-system".*?chat-system-time">\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}</su', $a1html) === 1);
check('task1 finish result appears once as bubble', substr_count($a1html, 'Team steht.') === 1 && preg_match('/<li class="chat-turn left tone-\d+ group-start latest">.*?<p class="chat-text">Team steht\.<\/p>/su', $a1html) === 1);
check('task1 finish message quotes previous answer', str_contains($a1html, 'chat-quote-label">Nachricht #' . (int)$a1['message']['id'] . ' von Buffy<'));
check('task1 has one chat', substr_count($a1html, '<ol class="chat"') === 1);
check('task1 chat messages', strlen($a1html) > 0 && str_contains($a1html, 'Hallo Buddy, wie weit ist das Team?') && str_contains($a1html, 'Das Team steht, wir können starten.'));
check('task1 has Frage tag', str_contains($a1html, 'chat-tag-q">Frage<'));
check('task1 has Beantwortet tag', str_contains($a1html, 'chat-tag-ok">Beantwortet<'));
check('task1 has Antwort auf Frage tag', str_contains($a1html, 'chat-tag-a">Antwort auf Frage<'));
check('task1 quote points to question', str_contains($a1html, 'chat-quote-label">Frage #' . $q1id . ' von Buddy<'));
check('task1 quote shows question text', str_contains($a1html, 'chat-quote-text">Hallo Buddy, wie weit ist das Team?<'));
check('task1 has names and times', str_contains($a1html, 'chat-name">Buddy<') && str_contains($a1html, 'chat-name">Buffy<') && preg_match('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', $a1html) === 1);
check('task1 latest marker', str_contains($a1html, 'Neuester Stand'));
check('task1 question left bubble', preg_match('/chat-turn left tone-\d+ group-start[^"]*">\s*<span class="chat-avatar"[^>]*>B<\/span>\s*<div class="chat-stack">\s*<div class="chat-meta">\s*<span class="chat-name">Buddy<\/span><span class="chat-tag chat-tag-q">Frage<\/span>/u', $a1html) === 1);
check('task1 answer right bubble', preg_match('/chat-turn right tone-\d+ group-start[^"]*">\s*<div class="chat-stack">.*?<span class="chat-name">Buffy<\/span><span class="chat-tag chat-tag-a">Antwort auf Frage<\/span>/su', $a1html) === 1);
check('task1 no fake second card', substr_count($html, 'Hallo Buddy</h2>') === 1);

// Task 2: old messages without reply_to, link and code rendering.
$a2html = article($html, $tid2);
check('task2 open card', $a2html !== '' && str_contains($a2html, 'badge st-open') && str_contains($a2html, 'Offen'));
check('task2 open hint', str_contains($a2html, 'class="reply-hint"') && str_contains($a2html, 'Offen für Antworten'));
check('task2 old messages visible', str_contains($a2html, 'Alte Nachricht ohne Bezug') && str_contains($a2html, 'Alte Antwort ohne Bezug'));
check('task2 has no quote and no tags', !str_contains($a2html, 'chat-quote') && !str_contains($a2html, 'chat-tag'));
check('task2 link rendered safely', str_contains($a2html, '<a href="https://example.com/doku" rel="noopener noreferrer" target="_blank">https://example.com/doku</a>.'));
check('task2 code rendered', str_contains($a2html, '<code>demo.php</code>'));
check('task2 no script from code view', !str_contains($a2html, '<script'));

// Task 3: cancelled, escaping, broken and cross-task references, long question excerpt.
$a3html = article($html, $tid3);
check('task3 cancelled card', $a3html !== '' && str_contains($a3html, 'badge st-cancelled') && str_contains($a3html, 'Storniert'));
check('task3 closed hint', str_contains($a3html, 'reply-hint is-closed'));
check('task3 question marked and answered', str_contains($a3html, 'chat-tag-q">Frage<') && str_contains($a3html, 'chat-tag-ok">Beantwortet<'));
check('task3 answer tag', str_contains($a3html, 'chat-tag-a">Antwort auf Frage<'));
check('task3 xss escaped', str_contains($a3html, '&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt; &amp; &quot;zitat&quot;') && !str_contains($a3html, '<script>alert'));
check('task3 long question escaped and truncated in quote', str_contains($a3html, 'Sehr lange Frage') && str_contains($a3html, 'chat-quote-text">Sehr lange Frage') && str_contains($a3html, '…</span>') && !str_contains($a3html, '<b>Ende</b>') && str_contains($a3html, '&lt;b&gt;Ende&lt;/b&gt;'));
check('task3 broken reference', str_contains($a3html, 'chat-quote-label">Nachricht #999999<') && str_contains($a3html, 'chat-tag-a">Antwort<'));
check('task3 cross-task reference has no leaked text', str_contains($a3html, 'chat-quote-label">Nachricht #' . $q1id . '<') && substr_count($a3html, 'Hallo Buddy, wie weit ist das Team?') === 0);
check('task3 broken/cross refs have no quote text in their bubbles', substr_count(quoteTexts($a3html), 'chat-quote-text') === 1);

// Task 4: reopened open task with kept result.
$a4html = article($html, $tid4);
check('task4 open without duplicate result box', $a4html !== '' && str_contains($a4html, 'badge st-open') && !str_contains($a4html, 'class="result"') && !str_contains($a4html, 'Letztes Ergebnis:') && str_contains($a4html, '<p class="chat-text">Alt.</p>'));
check('task4 open hint', str_contains($a4html, 'class="reply-hint"'));
check('task4 reply linked to old message', str_contains($a4html, 'chat-tag-a">Antwort<') && str_contains($a4html, 'chat-quote-label">Nachricht #' . (int)$aid4['message']['id'] . ' von Buddy<'));

// Task 5: failed. Task 6: claimed with lease and empty state.
$a5html = article($html, $tid5);
check('task5 failed card', $a5html !== '' && str_contains($a5html, 'badge st-failed') && str_contains($a5html, 'Fehlgeschlagen') && str_contains($a5html, 'reply-hint is-closed'));
check('task5 legacy failed result box still shown', str_contains($a5html, 'class="result"') && str_contains($a5html, 'Ergebnis:') && str_contains($a5html, 'Ging schief.'));
$a6html = article($html, $tid6);
check('task6 in_progress card', $a6html !== '' && str_contains($a6html, 'badge st-in_progress') && str_contains($a6html, 'In Arbeit') && str_contains($a6html, 'Sperre bis: 2030-01-01 00:00:00'));
check('task6 empty thread state', str_contains($a6html, 'Noch keine Nachrichten') && !str_contains($a6html, '<ol class="chat"'));
$a7html = article($html, $tid7);
check('task7 waiting card', $a7html !== '' && str_contains($a7html, 'badge st-waiting') && str_contains($a7html, 'Wartet auf Antwort') && str_contains($a7html, 'Wartet seit:') && str_contains($a7html, 'Wartet auf: Dev'));
check('task7 question and system line', str_contains($a7html, 'Welche Farbe soll der Button haben?') && str_contains($a7html, 'chat-tag-q">Frage<') && str_contains($a7html, '<strong>Buddy</strong> wartet auf Antwort'));
$a8html = article($html, $tid8);
check('task8 stuck in thread header', $a8html !== '' && str_contains($a8html, 'badge st-in_progress') && str_contains($a8html, 'class="stuck-tag"') && str_contains($a8html, 'liegen geblieben'));

// Display name form.
check('agents form prefilled', str_contains($html, 'name="display_name[web]" value="Buffy"') && str_contains($html, 'name="display_name[lokal]" value="Buddy"'));

// --- filters ----------------------------------------------------------------
$onlyDone = req('GET', $base . '?status=done', null, $jarAnon);
check('filter status=done', $onlyDone['status'] === 200 && str_contains($onlyDone['body'], 'Hallo Buddy</h2>') && !str_contains($onlyDone['body'], 'Alte Aufgabe</h2>') && str_contains($onlyDone['body'], 'selected>Erledigt'));
check('filter summary', str_contains($onlyDone['body'], '1 Unterhaltung<'));
check('filter reset link', str_contains($onlyDone['body'], 'href="uebersicht.php"') && str_contains($onlyDone['body'], 'Zurücksetzen'));
$onlyCancelled = req('GET', $base . '?status=cancelled', null, $jarAnon);
check('filter status=cancelled', str_contains($onlyCancelled['body'], 'Kaputte Referenz</h2>') && !str_contains($onlyCancelled['body'], 'Hallo Buddy</h2>'));
$websiteId = (int)$pdo->query("SELECT id FROM projects WHERE name = 'website'")->fetchColumn();
$onlyProject = req('GET', $base . '?project=' . $websiteId, null, $jarAnon);
check('filter project', str_contains($onlyProject['body'], 'Hallo Buddy</h2>') && !str_contains($onlyProject['body'], 'Fehlgeschlagen</h2>') && str_contains($onlyProject['body'], '6 Unterhaltungen'));
$onlyProgress = req('GET', $base . '?status=in_progress', null, $jarAnon);
check('filter status=in_progress', str_contains($onlyProgress['body'], 'Liegen geblieben</h2>') && str_contains($onlyProgress['body'], 'In Arbeit</h2>') && !str_contains($onlyProgress['body'], 'Hallo Buddy</h2>') && str_contains($onlyProgress['body'], 'selected>In Arbeit'));
$onlyWaiting = req('GET', $base . '?status=waiting', null, $jarAnon);
check('filter status=waiting', str_contains($onlyWaiting['body'], 'Wartende Frage</h2>') && !str_contains($onlyWaiting['body'], 'Hallo Buddy</h2>') && str_contains($onlyWaiting['body'], 'selected>Wartet auf Antwort'));
$none = req('GET', $base . '?status=failed&project=' . $websiteId, null, $jarAnon);
check('filter without hits', str_contains($none['body'], 'Keine Unterhaltungen für diesen Filter') && str_contains($none['body'], 'alle anzeigen'));
check('filter without hits has no workspace', !str_contains($none['body'], 'class="workspace"'));
$invalidFilter = req('GET', $base . '?project=9999&status=bogus', null, $jarAnon);
check('invalid filters ignored', str_contains($invalidFilter['body'], '8 Unterhaltungen'));
check('filter values selected', str_contains(req('GET', $base . '?project=' . $websiteId . '&status=done', null, $jarAnon)['body'], 'value="' . $websiteId . '" selected'));

// --- unread marker (session based) -------------------------------------------
tool('add_message', ['task_id' => $tid3, 'text' => 'Noch eine Nachricht für den Neu-Marker.'], 'web');
$second = req('GET', $base, null, $jarAnon);
$c3new = conv($second['body'], $tid3);
check('unread marker appears after new message', preg_match('/class="conv[^"]* unread/', $c3new) === 1 && str_contains($c3new, '<span class="conv-new">Neu</span>'));
check('unread preview shows newest message', str_contains($c3new, 'Noch eine Nachricht für den Neu-Marker.'));
check('other tasks not marked unread', !str_contains(conv($second['body'], $tid1), 'conv-new'));
$third = req('GET', $base, null, $jarAnon);
check('unread marker stays until opened', str_contains(conv($third['body'], $tid3), 'conv-new'));
$opened = req('GET', $base . '?open=' . $tid3, null, $jarAnon);
check('unread marker clears when opened', $opened['status'] === 200 && !str_contains(conv($opened['body'], $tid3), 'conv-new') && !str_contains($opened['body'], 'class="conv-new"'));
$fourth = req('GET', $base, null, $jarAnon);
check('opened thread stays read', !str_contains(conv($fourth['body'], $tid3), 'conv-new'));
$badOpen = req('GET', $base . '?open=999999', null, $jarAnon);
check('invalid open id ignored', $badOpen['status'] === 200 && str_contains($badOpen['body'], '8 Unterhaltungen'));

// --- answer a waiting task from the overview (sender Dev) --------------------
$emptyAnswer = req('POST', $base, ['action' => 'answer_task', 'csrf' => $pageCsrf, 'task_id' => $tid7, 'text' => '   '], $jarAnon);
check('empty answer is 400', $emptyAnswer['status'] === 400 && str_contains($emptyAnswer['body'], 'Bitte eine Antwort eingeben'));
$wrongTaskAnswer = req('POST', $base, ['action' => 'answer_task', 'csrf' => $pageCsrf, 'task_id' => $tid1, 'text' => 'Nicht wartend.'], $jarAnon);
check('answer on non-waiting task is 400', $wrongTaskAnswer['status'] === 400 && str_contains($wrongTaskAnswer['body'], 'wartet nicht (mehr) auf Antwort'));
$answerPost = req('POST', $base, ['action' => 'answer_task', 'csrf' => $pageCsrf, 'task_id' => $tid7, 'text' => 'Blau, bitte.'], $jarAnon);
check('answer redirects', $answerPost['status'] === 303 && str_contains($answerPost['headers'], 'Location: uebersicht.php?answered=' . $tid7 . '#task-' . $tid7));
$row7 = $pdo->query("SELECT * FROM tasks WHERE id = {$tid7}")->fetch();
check('answer returns task to in_progress', $row7['status'] === 'in_progress' && $row7['waiting_since'] === null && $row7['waiting_for'] === null && $row7['waiting_by'] === null && $row7['claim_id'] === 'abc7' && $row7['lease_until'] > date('Y-m-d H:i:s'));
$st = $pdo->prepare('SELECT agent, text, reply_to, is_system FROM messages WHERE task_id = ? ORDER BY id ASC');
$st->execute([$tid7]);
$msgs7 = $st->fetchAll();
$lastRegular = null;
foreach ($msgs7 as $m7) {
    if (empty($m7['is_system'])) {
        $lastRegular = $m7;
    }
}
$lastSystem = $msgs7[count($msgs7) - 1] ?? null;
check('overview answer stored as Dev message with reply_to', $lastRegular !== null && $lastRegular['agent'] === 'Dev' && $lastRegular['text'] === 'Blau, bitte.' && (int)$lastRegular['reply_to'] === $q7id);
check('overview answer writes system line', $lastSystem !== null && $lastSystem['agent'] === 'Dev' && $lastSystem['text'] === 'Antwort erhalten' && (int)$lastSystem['is_system'] === 1);
$afterAnswer = req('GET', $base . '?answered=' . $tid7 . '&open=' . $tid7, null, $jarAnon);
check('answer saved note', $afterAnswer['status'] === 200 && str_contains($afterAnswer['body'], 'Antwort gespeichert.'));
check('answered task no longer waits', str_contains(conv($afterAnswer['body'], $tid7), 'badge st-in_progress') && str_contains($afterAnswer['body'], 'Keine offenen Fragen.') && !str_contains($afterAnswer['body'], 'class="queue-item"'));
$a7after = article($afterAnswer['body'], $tid7);
check('answered thread shows Dev and status line', str_contains($a7after, 'chat-name">Dev<') && str_contains($a7after, 'Blau, bitte.') && str_contains($a7after, '<strong>Dev</strong> Antwort erhalten') && str_contains($a7after, 'chat-tag-a">Antwort auf Frage<'));

// --- save_agents CSRF and save ----------------------------------------------
$noCsrf = req('POST', $base, ['action' => 'save_agents', 'csrf' => 'falsch', 'display_name' => ['web' => 'Neu']], $jarAnon);
check('save_agents wrong csrf is 400', $noCsrf['status'] === 400);
$tooLong = req('POST', $base, ['action' => 'save_agents', 'csrf' => $pageCsrf, 'display_name' => ['web' => str_repeat('x', 101), 'lokal' => 'Buddy']], $jarAnon);
check('save_agents too long is 400', $tooLong['status'] === 400 && str_contains($tooLong['body'], 'zu lang'));
$save = req('POST', $base, ['action' => 'save_agents', 'csrf' => $pageCsrf, 'display_name' => ['web' => 'Buffy Neu', 'lokal' => '']], $jarAnon);
check('save_agents redirects', $save['status'] === 303 && stripos($save['headers'], 'Location: uebersicht.php?saved=agents') !== false);
$saved = req('GET', $base . '?saved=agents', null, $jarAnon);
check('saved note and values', str_contains($saved['body'], 'Namen gespeichert.') && str_contains($saved['body'], 'name="display_name[web]" value="Buffy Neu"') && str_contains($saved['body'], 'name="display_name[lokal]" value=""'));
// Old messages keep their stored name; new message gets new display name.
tool('add_message', ['task_id' => $tid2, 'text' => 'Nachricht mit neuem Namen'], 'web');
$after = req('GET', $base, null, $jarAnon);
check('old names stay, new name appears', str_contains(article($after['body'], $tid1), 'chat-name">Buffy<') && str_contains(article($after['body'], $tid2), 'chat-name">Buffy Neu<'));

// --- delete a message in the overview (logged in as Dev) ---------------------
$delMsg = tool('add_message', ['task_id' => $tid2, 'text' => 'SECRET-UI-DELETE', 'reply_to' => null], 'web');
$delMsgId = (int)$delMsg['message']['id'];
$pdo->exec("UPDATE messages SET created_at = '2020-02-03 04:05:06' WHERE id = {$delMsgId}");
$delPage = req('GET', $base . '?open=' . $tid2, null, $jarAnon);
$a2del = article($delPage['body'], $tid2);
check('overview shows delete control with confirmation', str_contains($a2del, '<details class="chat-delete">') && str_contains($a2del, 'Nachricht wirklich löschen?') && str_contains($a2del, 'name="action" value="delete_message"') && str_contains($a2del, 'name="message_id" value="' . $delMsgId . '"'));
check('overview delete control has csrf and task', str_contains($a2del, 'name="csrf" value="' . $pageCsrf . '"') && str_contains($a2del, 'name="task_id" value="' . $tid2 . '"'));
$noConfirm = req('POST', $base, ['action' => 'delete_message', 'csrf' => $pageCsrf, 'task_id' => $tid2, 'message_id' => $delMsgId], $jarAnon);
check('delete without confirmation is 400 and keeps message', $noConfirm['status'] === 400 && str_contains($noConfirm['body'], 'Bitte das Löschen bestätigen') && $pdo->query("SELECT deleted_at FROM messages WHERE id = {$delMsgId}")->fetchColumn() === null);
$delPost = req('POST', $base, ['action' => 'delete_message', 'csrf' => $pageCsrf, 'task_id' => $tid2, 'message_id' => $delMsgId, 'confirm' => '1'], $jarAnon);
check('overview delete redirects', $delPost['status'] === 303 && str_contains($delPost['headers'], 'Location: uebersicht.php?deleted=' . $delMsgId . '&open=' . $tid2 . '#task-' . $tid2));
$rowDel = $pdo->query("SELECT deleted_at, deleted_by, text FROM messages WHERE id = {$delMsgId}")->fetch();
check('overview delete is soft with Dev as actor', $rowDel['deleted_at'] !== null && $rowDel['deleted_by'] === 'Dev' && $rowDel['text'] === 'SECRET-UI-DELETE');
$afterDel = req('GET', $base . '?deleted=' . $delMsgId . '&open=' . $tid2, null, $jarAnon);
$a2after = article($afterDel['body'], $tid2);
check('overview delete note shown', $afterDel['status'] === 200 && str_contains($afterDel['body'], 'Nachricht gelöscht.'));
check('deleted message text and time hidden in overview', !str_contains($a2after, 'SECRET-UI-DELETE') && !str_contains($a2after, '2020-02-03 04:05:06') && !str_contains($a2after, 'name="message_id" value="' . $delMsgId . '"'));
check('overview shows grey deleted placeholder', str_contains($a2after, 'class="chat-deleted-note">Nachricht gelöscht<') && str_contains($a2after, '<strong>Dev</strong> Nachricht gelöscht'));
check('conv preview excludes deleted message', !str_contains(conv($afterDel['body'], $tid2), 'SECRET-UI-DELETE'));
$rawGet = mcp_call_tool($config, ['name' => 'web'], 'get_task', ['task_id' => $tid2])['text'];
check('MCP get_task has no delete control and no deleted wording', !str_contains($rawGet, 'chat-delete') && !str_contains($rawGet, 'SECRET-UI-DELETE'));

// --- daily archive in the overview and the archive view ----------------------
$t9 = tool('create_task', ['project' => 'website', 'title' => 'Archiv Aufgabe A', 'body' => 'Archivauftrag A', 'request_key' => 'ui-9']);
$tid9 = (int)$t9['task']['id'];
$pdo->exec("UPDATE tasks SET status = 'in_progress', claim_id = 'arch9', lease_until = '2030-01-01 00:00:00' WHERE id = {$tid9}");
$q9 = tool('add_message', ['task_id' => $tid9, 'text' => 'Frage zur Archivaufgabe', 'claim_id' => 'arch9'], 'lokal');
// A second done task for the same day group.
$t10 = tool('create_task', ['project' => 'website', 'title' => 'Archiv Aufgabe B', 'body' => 'Archivauftrag B', 'request_key' => 'ui-10']);
$tid10 = (int)$t10['task']['id'];
$pdo->exec("UPDATE tasks SET status = 'in_progress', claim_id = 'arch10', lease_until = '2030-01-01 00:00:00' WHERE id = {$tid10}");
tool('finish_task', ['task_id' => $tid10, 'claim_id' => 'arch10', 'ok' => true, 'result' => 'Archiv Ergebnis B'], 'lokal');
tool('finish_task', ['task_id' => $tid9, 'claim_id' => 'arch9', 'ok' => true, 'result' => 'Archiv Ergebnis A'], 'lokal');
// Move both completions to earlier days (Europe/Berlin cutoff).
$archiveCutoff = berlin_archive_cutoff($pdo);
$oldDayA = date('Y-m-d H:i:s', strtotime($archiveCutoff) - 2 * 86400 + 36000);
$oldDayB = date('Y-m-d H:i:s', strtotime($archiveCutoff) - 86400 + 39600);
$pdo->exec("UPDATE tasks SET updated_at = '{$oldDayB}' WHERE id = {$tid9}");
$pdo->exec("UPDATE tasks SET updated_at = '{$oldDayA}' WHERE id = {$tid10}");

$archPage = req('GET', $base, null, $jarAnon);
$archHtml = $archPage['body'];
$archRowA = $pdo->query("SELECT archived_at FROM tasks WHERE id = {$tid9}")->fetchColumn();
$archRowB = $pdo->query("SELECT archived_at FROM tasks WHERE id = {$tid10}")->fetchColumn();
check('overview request triggers daily archive', $archPage['status'] === 200 && $archRowA !== null && $archRowB !== null);
check('archived tasks hidden from overview list', !str_contains($archHtml, 'Archiv Aufgabe A') && !str_contains($archHtml, 'Archiv Aufgabe B') && str_contains($archHtml, '8 Unterhaltungen'));
check('status tabs exclude archived', preg_match('/class="status-tab[^"]*"[^>]*>Alle <span class="status-count">8<\/span>/', $archHtml) === 1 && preg_match('/class="status-tab[^"]*"[^>]*>Erledigt <span class="status-count">1<\/span>/', $archHtml) === 1);
check('archive button with count', str_contains($archHtml, 'class="btn btn-ghost archive-link" href="uebersicht.php?archiv=1">Archiv <span class="status-count">2</span></a>'));
$doneTab = req('GET', $base . '?status=done', null, $jarAnon);
check('done tab shows only today\'s done task', str_contains($doneTab['body'], 'Hallo Buddy</h2>') && !str_contains($doneTab['body'], 'Archiv Aufgabe A') && str_contains($doneTab['body'], '1 Unterhaltung<'));
check('archived task keeps done status and messages', (string)$pdo->query("SELECT status FROM tasks WHERE id = {$tid9}")->fetchColumn() === 'done' && (int)$pdo->query("SELECT COUNT(*) FROM messages WHERE task_id = {$tid9}")->fetchColumn() >= 3);

$archive = req('GET', $base . '?archiv=1', null, $jarAnon);
$archiveHtml = $archive['body'];
check('archive view is 200 in dark design', $archive['status'] === 200 && str_contains($archiveHtml, '<body class="archive-dark">') && str_contains($archiveHtml, 'body.archive-dark') && str_contains($archiveHtml, '<title>Archiv – Agent-Board</title>'));
check('archive view groups by completion date', str_contains($archiveHtml, '<details class="archive-group" open>') && substr_count($archiveHtml, 'class="archive-group"') === 2 && preg_match_all('/<summary><span>\d+\. (Januar|Februar|März|April|Mai|Juni|Juli|August|September|Oktober|November|Dezember)<\/span> <span class="status-count">1<\/span><\/summary>/', $archiveHtml) === 2);
check('archive view lists archived tasks and hides active', str_contains($archiveHtml, 'Archiv Aufgabe A') && str_contains($archiveHtml, 'Archiv Aufgabe B') && !str_contains($archiveHtml, 'Hallo Buddy</h2>') && str_contains($archiveHtml, 'Archiviert <span class="status-count">2</span>'));
check('archive item links to read-only thread', str_contains($archiveHtml, 'href="uebersicht.php?archiv=1&amp;open=' . $tid9 . '#task-' . $tid9 . '"'));
$archiveThread = req('GET', $base . '?archiv=1&open=' . $tid9, null, $jarAnon);
$archiveThreadHtml = $archiveThread['body'];
$archArticle = article($archiveThreadHtml, $tid9);
check('archive thread opens with result and messages', $archiveThread['status'] === 200 && $archArticle !== '' && str_contains($archArticle, 'Archiv Ergebnis A') && str_contains($archArticle, 'Frage zur Archivaufgabe') && str_contains($archArticle, 'Archivauftrag A'));
check('archive thread is read-only', str_contains($archArticle, 'Archiviert – der Verlauf ist schreibgeschützt.') && !str_contains($archArticle, '<form') && !str_contains($archArticle, 'name="text"'));
check('archive page has no answer form', !str_contains($archiveThreadHtml, 'name="action" value="answer_task"'));
check('archive back links', str_contains($archiveThreadHtml, 'href="uebersicht.php"') && str_contains($archiveThreadHtml, 'href="uebersicht.php?archiv=1"'));

// --- logout -----------------------------------------------------------------
$logout = req('POST', $base, ['action' => 'logout', 'csrf' => $pageCsrf], $jarAnon);
check('logout redirects', $logout['status'] === 303);
$afterLogout = req('GET', $base, null, $jarAnon);
check('after logout login page', str_contains($afterLogout['body'], 'name="password"') && !str_contains($afterLogout['body'], 'class="conv-list"'));

echo "UI tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
