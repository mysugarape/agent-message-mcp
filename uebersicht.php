<?php
declare(strict_types=1);

/**
 * Agent-Board: Ansichtsseite (uebersicht.php).
 *
 * Reine Ansicht: Projekte, Aufgaben und Nachrichten. Kein Anlegen, kein
 * Kommentieren, keine Freigabe. Zugriff nur mit Passwort (Hash aus config.php).
 */

$config = require __DIR__ . '/config.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

const VIEW_STATUSES = [
    'open' => 'Offen',
    'claimed' => 'In Arbeit',
    'question' => 'Rückfrage',
    'done' => 'Erledigt',
    'failed' => 'Fehlgeschlagen',
    'cancelled' => 'Storniert',
];

function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function page_head(string $title): void
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title) ?> – Agent-Board</title>
<style>
:root { color-scheme: light dark; --bg:#f6f7f9; --card:#fff; --text:#1c1f23; --muted:#5f6b7a; --border:#d9dee5; --accent:#2b5cd9; }
@media (prefers-color-scheme: dark) { :root { --bg:#14171a; --card:#1d2126; --text:#e8eaed; --muted:#9aa4b1; --border:#313841; --accent:#7aa2ff; } }
* { box-sizing: border-box; }
body { margin:0; padding:1rem; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; font-size:16px; line-height:1.5; background:var(--bg); color:var(--text); }
main { max-width: 960px; margin: 0 auto; }
header.top { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.5rem 1rem; margin-bottom:1rem; }
header.top h1 { font-size:1.35rem; margin:0; }
a { color: var(--accent); }
.card { background:var(--card); border:1px solid var(--border); border-radius:10px; padding:1rem; margin-bottom:1rem; }
.filters { display:flex; flex-wrap:wrap; gap:.75rem; align-items:flex-end; }
.filters label { display:flex; flex-direction:column; gap:.25rem; font-size:.85rem; color:var(--muted); }
select, input[type=password] { font:inherit; padding:.45rem .55rem; border:1px solid var(--border); border-radius:8px; background:var(--card); color:var(--text); min-width:10rem; max-width:100%; }
button { font:inherit; padding:.5rem .9rem; border:1px solid var(--accent); border-radius:8px; background:var(--accent); color:#fff; cursor:pointer; }
button.secondary { background:transparent; color:var(--accent); }
h2 { font-size:1.1rem; margin:1.5rem 0 .35rem; }
.desc { color:var(--muted); margin:0 0 .75rem; white-space:pre-wrap; }
.task { border:1px solid var(--border); border-radius:10px; background:var(--card); padding:.85rem 1rem; margin-bottom:.75rem; }
.task h3 { font-size:1rem; margin:0 0 .4rem; display:flex; flex-wrap:wrap; align-items:center; gap:.5rem; }
.meta { color:var(--muted); font-size:.85rem; margin:.25rem 0; }
.badge { display:inline-block; padding:.1rem .55rem; border-radius:999px; font-size:.8rem; font-weight:600; border:1px solid transparent; }
.st-open { background:#e8f0ff; color:#1d4ed8; }
.st-claimed { background:#fff4e0; color:#a15c00; }
.st-question { background:#f3e8ff; color:#6b21a8; }
.st-done { background:#e6f6ea; color:#166534; }
.st-failed { background:#fde8e8; color:#b91c1c; }
.st-cancelled { background:#eef0f3; color:#4b5563; }
@media (prefers-color-scheme: dark) {
  .st-open { background:#1e2f5c; color:#b9ccff; } .st-claimed { background:#4a3310; color:#ffd28a; }
  .st-question { background:#3b1f57; color:#e3c2ff; } .st-done { background:#173a24; color:#a7e8bd; }
  .st-failed { background:#4c1d1d; color:#ffb4b4; } .st-cancelled { background:#2b3038; color:#c3cbd6; }
}
.body, .result { white-space:pre-wrap; overflow-wrap:anywhere; margin:.4rem 0; }
.result { border-left:3px solid var(--border); padding-left:.75rem; }
details summary { cursor:pointer; color:var(--muted); font-size:.9rem; }
.messages { list-style:none; margin:.6rem 0 0; padding:0; border-top:1px solid var(--border); }
.messages li { padding:.5rem 0; border-bottom:1px solid var(--border); }
.messages li:last-child { border-bottom:0; }
.messages .who { font-size:.8rem; color:var(--muted); display:block; }
.messages .txt { white-space:pre-wrap; overflow-wrap:anywhere; }
.empty { color:var(--muted); padding:1rem 0; }
.error { color:#b91c1c; }
.login { max-width: 26rem; margin: 3rem auto; }
.login form { display:flex; flex-direction:column; gap:.75rem; }
.row { display:flex; flex-wrap:wrap; gap:.5rem; align-items:center; }
</style>
</head>
<body>
<main>
<?php
}

$enabled = is_string($config['view_password_hash'] ?? null) && $config['view_password_hash'] !== '';
if (!$enabled) {
    http_response_code(503);
    page_head('Nicht eingerichtet');
    ?>
<header class="top"><h1>Agent-Board</h1></header>
<div class="card"><p>Die Ansichtsseite ist nicht eingerichtet. In <code>config.php</code> fehlt <code>view_password_hash</code>.</p></div>
</main></body></html>
<?php
    exit;
}

// ---------------------------------------------------------------------------
// Session und Login
// ---------------------------------------------------------------------------

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

// Cookie-Pfad aus dem Skriptpfad ableiten, damit die Seite auch im Unterordner läuft
// (z. B. /ai-messages/uebersicht.php -> /ai-messages/).
$scriptDir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
$cookiePath = ($scriptDir === '' || $scriptDir === '/' || $scriptDir === '.') ? '/' : rtrim($scriptDir, '/') . '/';

session_set_cookie_params([
    'lifetime' => 0,
    'path' => $cookiePath,
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => $https,
]);
session_name('agent_board_view');
session_start();

if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

$loggedIn = !empty($_SESSION['view_ok']);
$loginError = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $csrf = (string)($_POST['csrf'] ?? '');
    $csrfOk = $csrf !== '' && hash_equals((string)$_SESSION['csrf'], $csrf);

    if (!$csrfOk) {
        http_response_code(400);
        $loginError = 'Ungültige Anfrage. Bitte die Seite neu laden.';
    } elseif ($action === 'logout') {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        header('Location: uebersicht.php', true, 303);
        exit;
    } elseif ($action === 'login') {
        $password = (string)($_POST['password'] ?? '');
        if (password_verify($password, (string)$config['view_password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['view_ok'] = true;
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            header('Location: uebersicht.php', true, 303);
            exit;
        }
        http_response_code(401);
        $loginError = 'Falsches Passwort.';
        usleep(300000);
    } else {
        http_response_code(400);
        $loginError = 'Ungültige Anfrage';
        $loginError = 'Ungültige Anfrage.';
    }
}

if (!$loggedIn) {
    page_head('Anmeldung');
    ?>
<header class="top"><h1>Agent-Board</h1></header>
<div class="card login">
<h2>Anmeldung</h2>
<?php if ($loginError !== ''): ?><p class="error"><?= e($loginError) ?></p><?php endif; ?>
<form method="post" action="uebersicht.php">
<input type="hidden" name="action" value="login">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<label for="password">Passwort</label>
<input id="password" type="password" name="password" autocomplete="current-password" required autofocus>
<div class="row"><button type="submit">Anmelden</button></div>
</form>
</div>
</main></body></html>
<?php
    exit;
}

// ---------------------------------------------------------------------------
// Daten laden (nur angemeldet)
// ---------------------------------------------------------------------------

require_once __DIR__ . '/db.php';

$dbError = '';
$projects = [];
$tasksByProject = [];
$messagesByTask = [];
$filterProject = 0;
$filterStatus = '';

try {
    $pdo = db($config);

    $projects = $pdo->query('SELECT * FROM projects ORDER BY name ASC')->fetchAll();

    $projectIds = array_map(static fn(array $p): int => (int)$p['id'], $projects);

    if (isset($_GET['project']) && ctype_digit((string)$_GET['project'])) {
        $candidate = (int)$_GET['project'];
        if (in_array($candidate, $projectIds, true)) {
            $filterProject = $candidate;
        }
    }
    if (isset($_GET['status']) && is_string($_GET['status']) && array_key_exists($_GET['status'], VIEW_STATUSES)) {
        $filterStatus = $_GET['status'];
    }

    $sql = 'SELECT t.*, p.name AS project_name FROM tasks t JOIN projects p ON p.id = t.project_id';
    $where = [];
    $params = [];
    if ($filterProject > 0) {
        $where[] = 't.project_id = ?';
        $params[] = $filterProject;
    }
    if ($filterStatus !== '') {
        $where[] = 't.status = ?';
        $params[] = $filterStatus;
    }
    if ($where !== []) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY p.name ASC, t.id DESC';

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $tasks = $st->fetchAll();

    foreach ($tasks as $task) {
        $tasksByProject[(int)$task['project_id']][] = $task;
    }

    $taskIds = array_map(static fn(array $t): int => (int)$t['id'], $tasks);
    if ($taskIds !== []) {
        $placeholders = implode(',', array_fill(0, count($taskIds), '?'));
        $st = $pdo->prepare("SELECT * FROM messages WHERE task_id IN ({$placeholders}) ORDER BY id ASC");
        $st->execute($taskIds);
        foreach ($st->fetchAll() as $msg) {
            $messagesByTask[(int)$msg['task_id']][] = $msg;
        }
    }
} catch (Throwable $ex) {
    http_response_code(500);
    $dbError = 'Daten konnten nicht geladen werden.';
    error_log('agent-board: uebersicht database error: ' . $ex->getMessage());
}

$filterActive = ($filterProject > 0 || $filterStatus !== '');

// Projekte für die Anzeige: bei aktivem Filter nur die mit Treffern.
$shownProjects = [];
foreach ($projects as $project) {
    $pid = (int)$project['id'];
    $hasTasks = !empty($tasksByProject[$pid]);
    if ($filterActive && !$hasTasks) {
        continue;
    }
    $shownProjects[] = $project;
}

function fmt(string $value): string
{
    return $value === '' ? '–' : $value;
}

page_head('Übersicht');
?>
<header class="top">
<h1>Agent-Board</h1>
<form method="post" action="uebersicht.php">
<input type="hidden" name="action" value="logout">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<button type="submit" class="secondary">Abmelden</button>
</form>
</header>

<?php if ($dbError !== ''): ?>
<div class="card"><p class="error"><?= e($dbError) ?></p></div>
<?php else: ?>

<div class="card">
<form class="filters" method="get" action="uebersicht.php">
<label>Projekt
<select name="project">
<option value="">Alle Projekte</option>
<?php foreach ($projects as $project): ?>
<option value="<?= (int)$project['id'] ?>"<?= $filterProject === (int)$project['id'] ? ' selected' : '' ?>><?= e($project['name']) ?></option>
<?php endforeach; ?>
</select>
</label>
<label>Status
<select name="status">
<option value="">Alle Status</option>
<?php foreach (VIEW_STATUSES as $key => $label): ?>
<option value="<?= e($key) ?>"<?= $filterStatus === $key ? ' selected' : '' ?>><?= e($label) ?></option>
<?php endforeach; ?>
</select>
</label>
<div class="row">
<button type="submit">Filtern</button>
<?php if ($filterActive): ?><a href="uebersicht.php">Zurücksetzen</a><?php endif; ?>
</div>
</form>
<?php $shownTaskCount = 0; foreach ($shownProjects as $p) { $shownTaskCount += count($tasksByProject[(int)$p['id']] ?? []); } ?>
<p class="meta"><?= count($shownProjects) ?> Projekte, <?= $shownTaskCount ?> Aufgaben</p>
</div>

<?php if ($projects === []): ?>
<div class="card"><p class="empty">Noch keine Projekte vorhanden.</p></div>
<?php elseif ($shownProjects === []): ?>
<div class="card"><p class="empty">Keine Aufgaben für diesen Filter.</p></div>
<?php endif; ?>

<?php foreach ($shownProjects as $project): ?>
<?php $pid = (int)$project['id']; ?>
<h2><?= e($project['name']) ?></h2>
<?php if (($project['description'] ?? null) !== null && $project['description'] !== ''): ?>
<p class="desc"><?= e($project['description']) ?></p>
<?php endif; ?>

<?php $projectTasks = $tasksByProject[$pid] ?? []; ?>
<?php if ($projectTasks === []): ?>
<div class="card"><p class="empty">Keine Aufgaben in diesem Projekt.</p></div>
<?php endif; ?>

<?php foreach ($projectTasks as $task): ?>
<?php
    $tid = (int)$task['id'];
    $status = (string)$task['status'];
    $statusLabel = VIEW_STATUSES[$status] ?? $status;
    $statusClass = isset(VIEW_STATUSES[$status]) ? 'st-' . $status : 'st-cancelled';
    $msgs = $messagesByTask[$tid] ?? [];
?>
<article class="task">
<h3><span>#<?= $tid ?> <?= e($task['title']) ?></span><span class="badge <?= e($statusClass) ?>"><?= e($statusLabel) ?></span></h3>
<p class="meta">Angelegt: <?= e(fmt((string)$task['created_at'])) ?> · Geändert: <?= e(fmt((string)$task['updated_at'])) ?> · Versuche: <?= (int)$task['attempts'] ?></p>
<?php if ($task['lease_until'] !== null): ?>
<p class="meta">Sperre bis: <?= e((string)$task['lease_until']) ?></p>
<?php endif; ?>
<?php if ($task['body'] !== ''): ?>
<details>
<summary>Auftrag</summary>
<div class="body"><?= e((string)$task['body']) ?></div>
</details>
<?php endif; ?>
<?php if ($task['result'] !== null && $task['result'] !== ''): ?>
<div class="result"><span class="meta">Ergebnis:</span> <?= e((string)$task['result']) ?></div>
<?php endif; ?>
<?php if ($msgs !== []): ?>
<ul class="messages">
<?php foreach ($msgs as $msg): ?>
<li><span class="who"><?= e((string)$msg['agent']) ?> · <?= e((string)$msg['created_at']) ?></span><span class="txt"><?= e((string)$msg['text']) ?></span></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</article>
<?php endforeach; ?>
<?php endforeach; ?>

<?php endif; ?>
</main>
</body>
</html>
