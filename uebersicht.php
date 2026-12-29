<?php
declare(strict_types=1);

/**
 * Agent-Board: Ansichtsseite (uebersicht.php).
 *
 * Reine Ansicht: Projekte, Aufgaben und Nachrichten. Dazu nach Login der
 * Bereich "Agenten" für Anzeigenamen. Zugriff nur mit Passwort (Hash aus config.php).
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

function name_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

/**
 * Token-Namen aus der Konfiguration (gleiche Ableitung wie in mcp.php).
 *
 * @return list<string>
 */
function agent_token_names(array $config): array
{
    $names = [];
    foreach (($config['tokens'] ?? []) as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $name = trim((string)($entry['name'] ?? $entry['role'] ?? ''));
        if ($name === '') {
            $name = 'agent';
        }
        if (!in_array($name, $names, true)) {
            $names[] = $name;
        }
    }
    return $names;
}

function page_head(string $title): void
{
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#f2f4f8" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#0e1319" media="(prefers-color-scheme: dark)">
<title><?= e($title) ?> – Agent-Board</title>
<style>
:root {
  color-scheme: light dark;
  --font: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
  --mono: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  --bg: #f2f4f8;
  --surface: #ffffff;
  --surface-2: #f7f9fc;
  --text: #151b23;
  --muted: #5b6878;
  --faint: #8492a3;
  --border: #e1e6ee;
  --border-strong: #ccd4df;
  --accent: #2b57d6;
  --accent-hover: #2146b5;
  --accent-soft: #eaf0ff;
  --on-accent: #ffffff;
  --shadow: 0 1px 2px rgba(16, 24, 40, .05), 0 10px 28px -20px rgba(16, 24, 40, .28);
  --radius: 16px;
  --radius-sm: 10px;
  --open-bg: #e6eeff;     --open-fg: #1c46bf;
  --claimed-bg: #fdf0d3;  --claimed-fg: #825200;
  --question-bg: #f0e6ff; --question-fg: #6126b5;
  --done-bg: #dff3e6;     --done-fg: #13603a;
  --failed-bg: #fce4e4;   --failed-fg: #ad2424;
  --cancelled-bg: #eaeef3; --cancelled-fg: #475261;
  --chat-left-bg: #ffffff;  --chat-left-border: #e1e6ee;
  --chat-right-bg: #e9f0ff; --chat-right-border: #cfdcfa;
  --av0-bg: #dbe6ff; --av0-fg: #2146b5;
  --av1-bg: #f7e8cb; --av1-fg: #7a5200;
  --av2-bg: #d8efe3; --av2-fg: #156040;
  --av3-bg: #e9e1fb; --av3-fg: #55309f;
}
@media (prefers-color-scheme: dark) {
  :root {
    --bg: #0e1319;
    --surface: #161d26;
    --surface-2: #1b232e;
    --text: #e7edf4;
    --muted: #97a5b6;
    --faint: #718095;
    --border: #26303d;
    --border-strong: #354252;
    --accent: #7a9dff;
    --accent-hover: #93b0ff;
    --accent-soft: #1b2947;
    --on-accent: #0b1220;
    --shadow: 0 1px 2px rgba(0, 0, 0, .35), 0 12px 30px -22px rgba(0, 0, 0, .8);
    --open-bg: #1b2b4f;     --open-fg: #b9cbff;
    --claimed-bg: #3d2f12;  --claimed-fg: #ffd489;
    --question-bg: #33204f; --question-fg: #ddc2ff;
    --done-bg: #143627;     --done-fg: #a2e1ba;
    --failed-bg: #44201f;   --failed-fg: #ffb5b1;
    --cancelled-bg: #27313d; --cancelled-fg: #bcc7d5;
    --chat-left-bg: #1b232e;  --chat-left-border: #2b3645;
    --chat-right-bg: #1c2b4a; --chat-right-border: #2e4270;
    --av0-bg: #22355f; --av0-fg: #b9cbff;
    --av1-bg: #3d2f12; --av1-fg: #ffd489;
    --av2-bg: #143627; --av2-fg: #a2e1ba;
    --av3-bg: #33204f; --av3-fg: #ddc2ff;
  }
}
*, *::before, *::after { box-sizing: border-box; }
html { -webkit-text-size-adjust: 100%; }
body {
  margin: 0;
  font-family: var(--font);
  font-size: 16px;
  line-height: 1.55;
  background: var(--bg);
  color: var(--text);
  font-feature-settings: "cv11", "ss01";
  -webkit-font-smoothing: antialiased;
}
.shell { width: 100%; max-width: 980px; margin: 0 auto; padding: 20px 16px 56px; }
@media (min-width: 720px) { .shell { padding: 36px 28px 72px; } }

a { color: var(--accent); text-decoration: none; }
a:hover { text-decoration: underline; }
:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; border-radius: 6px; }

/* Kopfbereich */
.topbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 22px; }
.brand { display: flex; align-items: center; gap: 12px; min-width: 0; }
.brand-mark {
  flex: none; display: grid; place-items: center; width: 40px; height: 40px; border-radius: 12px;
  background: var(--accent); color: var(--on-accent); font-weight: 700; font-size: 1.05rem; letter-spacing: -.02em;
}
.brand-text { min-width: 0; }
.topbar h1 { margin: 0; font-size: 1.15rem; font-weight: 650; letter-spacing: -.015em; line-height: 1.25; }
.brand-sub { margin: 1px 0 0; font-size: .8rem; color: var(--muted); }

/* Flächen */
.panel {
  background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius);
  box-shadow: var(--shadow); padding: 18px;
}
@media (min-width: 720px) { .panel { padding: 22px; } }

/* Buttons */
.btn {
  display: inline-flex; align-items: center; justify-content: center; gap: 6px;
  font: inherit; font-size: .9rem; font-weight: 600; line-height: 1.2;
  min-height: 42px; padding: 10px 18px; border-radius: var(--radius-sm);
  border: 1px solid transparent; cursor: pointer; white-space: nowrap;
  background: var(--accent); color: var(--on-accent);
}
.btn:hover { background: var(--accent-hover); }
.btn-ghost { background: transparent; color: var(--text); border-color: var(--border-strong); }
.btn-ghost:hover { background: var(--surface-2); }
.link-quiet { font-size: .9rem; font-weight: 550; padding: 10px 8px; }

/* Formularfelder */
.field { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
.field-label { font-size: .78rem; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); }
select, input[type=password], input[type=text] {
  font: inherit; font-size: .95rem; width: 100%; min-height: 42px; padding: 9px 12px;
  color: var(--text); background: var(--surface-2); border: 1px solid var(--border-strong); border-radius: var(--radius-sm);
}
select { padding-right: 34px; }
input[type=password], input[type=text] { background: var(--surface); }
input[type=password]::placeholder, input[type=text]::placeholder { color: var(--faint); }

/* Filter */
.filters-panel { margin-bottom: 26px; }
.filters { display: grid; grid-template-columns: 1fr; gap: 14px; align-items: end; }
@media (min-width: 640px) { .filters { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto; } }
.filter-actions { display: flex; align-items: center; gap: 10px; }
@media (max-width: 639px) { .filter-actions .btn { flex: 1; } }
.summary {
  margin: 16px 0 0; padding-top: 14px; border-top: 1px solid var(--border);
  font-size: .85rem; color: var(--muted);
}

/* Projekte */
.project { margin-bottom: 30px; }
.project-head { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; margin-bottom: 4px; }
.project h2 { margin: 0; font-size: 1.2rem; font-weight: 650; letter-spacing: -.015em; overflow-wrap: anywhere; }
.project-count { flex: none; font-size: .8rem; color: var(--muted); font-variant-numeric: tabular-nums; }
.desc { margin: 0 0 14px; color: var(--muted); font-size: .92rem; white-space: pre-wrap; overflow-wrap: anywhere; }

/* Aufgaben */
.task {
  background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius);
  box-shadow: var(--shadow); padding: 16px; margin-bottom: 12px;
}
@media (min-width: 720px) { .task { padding: 18px 20px; } }
.task-head { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 8px 10px; }
.task-id {
  flex: none; font-family: var(--mono); font-size: .78rem; font-weight: 600; color: var(--muted);
  background: var(--surface-2); border: 1px solid var(--border); border-radius: 7px; padding: 2px 7px; margin-top: 1px;
  font-variant-numeric: tabular-nums;
}
.task h3 { margin: 0; flex: 1 1 12rem; min-width: 0; font-size: 1rem; font-weight: 620; line-height: 1.4; overflow-wrap: anywhere; }
.task-head .badge { margin-left: auto; }
.meta {
  display: flex; flex-wrap: wrap; gap: 4px 16px; margin: 10px 0 0;
  font-size: .8rem; color: var(--muted); font-variant-numeric: tabular-nums;
}
.meta span { white-space: nowrap; }
@media (max-width: 420px) { .meta span { white-space: normal; } }

/* Status-Abzeichen */
.badge {
  display: inline-flex; align-items: center; gap: 6px; flex: none;
  padding: 3px 10px 3px 8px; border-radius: 999px; font-size: .76rem; font-weight: 650; line-height: 1.5;
  background: var(--st-bg, var(--surface-2)); color: var(--st-fg, var(--muted)); white-space: nowrap;
}
.badge::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: currentColor; opacity: .9; }
.badge.st-open { --st-bg: var(--open-bg); --st-fg: var(--open-fg); }
.badge.st-claimed { --st-bg: var(--claimed-bg); --st-fg: var(--claimed-fg); }
.badge.st-question { --st-bg: var(--question-bg); --st-fg: var(--question-fg); }
.badge.st-done { --st-bg: var(--done-bg); --st-fg: var(--done-fg); }
.badge.st-failed { --st-bg: var(--failed-bg); --st-fg: var(--failed-fg); }
.badge.st-cancelled { --st-bg: var(--cancelled-bg); --st-fg: var(--cancelled-fg); }

/* Ergebnis */
.result {
  margin-top: 12px; padding: 10px 12px; border-radius: var(--radius-sm);
  background: var(--surface-2); border: 1px solid var(--border); border-left: 3px solid var(--border-strong);
}
.result-label { display: block; font-size: .74rem; font-weight: 650; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); margin-bottom: 2px; }
.prose { white-space: pre-wrap; overflow-wrap: anywhere; }
.result .prose { font-size: .92rem; margin: 0; }

/* Geschlossene Aufgabe: Hinweis auf Weiterantworten */
.reopen-hint {
  margin: 12px 0 0; padding: 9px 12px; border-radius: var(--radius-sm);
  font-size: .84rem; color: var(--muted);
  background: var(--surface-2); border: 1px solid var(--border);
}

/* Aufklappbares */
details.fold { margin-top: 12px; border-top: 1px solid var(--border); padding-top: 10px; }
details.fold > summary {
  display: flex; align-items: center; gap: 8px; cursor: pointer; list-style: none;
  font-size: .82rem; font-weight: 600; color: var(--muted); padding: 2px 0; user-select: none;
}
details.fold > summary::-webkit-details-marker { display: none; }
details.fold > summary::before {
  content: ""; flex: none; width: 6px; height: 6px; margin: 0 3px 0 1px;
  border-right: 1.5px solid currentColor; border-bottom: 1.5px solid currentColor; transform: rotate(-45deg);
}
details.fold[open] > summary::before { transform: rotate(45deg); }
details.fold > summary:hover { color: var(--text); }
details.fold > summary .count { font-weight: 500; color: var(--faint); }
.fold-body { margin-top: 10px; font-size: .93rem; }

/* Nachrichten: Chatverlauf */
.chat {
  list-style: none; margin: 0; padding: 0;
  display: flex; flex-direction: column; gap: 4px;
}
.chat-turn { display: flex; align-items: flex-end; gap: 8px; margin: 0; }
.chat-turn.group-start { margin-top: 12px; }
.chat-turn.right { justify-content: flex-end; }
.chat-avatar {
  flex: none; display: grid; place-items: center; width: 30px; height: 30px; margin-bottom: 2px;
  border-radius: 50%; font-size: .74rem; font-weight: 700;
  background: var(--av-bg, var(--surface-2)); color: var(--av-fg, var(--muted));
}
.chat-turn.tone-0 .chat-avatar { --av-bg: var(--av0-bg); --av-fg: var(--av0-fg); }
.chat-turn.tone-1 .chat-avatar { --av-bg: var(--av1-bg); --av-fg: var(--av1-fg); }
.chat-turn.tone-2 .chat-avatar { --av-bg: var(--av2-bg); --av-fg: var(--av2-fg); }
.chat-turn.tone-3 .chat-avatar { --av-bg: var(--av3-bg); --av-fg: var(--av3-fg); }
.chat-stack { display: flex; flex-direction: column; gap: 3px; min-width: 0; max-width: calc(100% - 40px); }
.chat-turn.right .chat-stack { align-items: flex-end; }
.chat-meta { display: flex; flex-wrap: wrap; align-items: baseline; gap: 2px 8px; padding: 0 4px; }
.chat-name { font-size: .8rem; font-weight: 650; color: var(--text); overflow-wrap: anywhere; }
.chat-time { font-size: .73rem; color: var(--faint); font-variant-numeric: tabular-nums; white-space: nowrap; }
.chat-latest {
  display: inline-flex; align-items: center; gap: 5px; font-size: .66rem; font-weight: 650;
  letter-spacing: .05em; text-transform: uppercase; color: var(--accent);
}
.chat-latest::before { content: ""; width: 5px; height: 5px; border-radius: 50%; background: currentColor; }
.chat-bubble {
  padding: 10px 13px; border-radius: 15px; max-width: 100%;
  background: var(--chat-left-bg); border: 1px solid var(--chat-left-border); color: var(--text);
}
.chat-turn.left.group-start .chat-bubble { border-top-left-radius: 5px; }
.chat-turn.right .chat-bubble { background: var(--chat-right-bg); border-color: var(--chat-right-border); }
.chat-turn.right.group-start .chat-bubble { border-top-right-radius: 5px; }
.chat-text { margin: 0; font-size: .93rem; line-height: 1.55; white-space: pre-wrap; overflow-wrap: anywhere; }
.chat-tag {
  display: inline-flex; align-items: center; padding: 1px 8px; border-radius: 999px; line-height: 1.5;
  font-size: .66rem; font-weight: 650; letter-spacing: .03em; white-space: nowrap;
  background: var(--surface-2); color: var(--muted); border: 1px solid var(--border);
}
.chat-tag-q { background: var(--question-bg); color: var(--question-fg); border-color: transparent; }
.chat-tag-a { background: var(--open-bg); color: var(--open-fg); border-color: transparent; }
.chat-tag-ok { background: var(--done-bg); color: var(--done-fg); border-color: transparent; }
.chat-quote {
  display: flex; flex-direction: column; gap: 2px; min-width: 0;
  margin: 0 0 8px; padding: 6px 10px; border-radius: 8px;
  background: var(--surface-2); border-left: 3px solid var(--border-strong);
}
.chat-turn.right .chat-quote { background: var(--surface); }
.chat-quote-label { font-size: .68rem; font-weight: 650; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); }
.chat-quote-text { font-size: .84rem; line-height: 1.45; color: var(--muted); white-space: pre-wrap; overflow-wrap: anywhere; }
@media (min-width: 720px) {
  .chat { gap: 5px; }
  .chat-turn.group-start { margin-top: 14px; }
  .chat-stack { max-width: min(76%, 38rem); }
  .chat-text { font-size: .94rem; }
}

/* Leere Zustände, Fehler, Hinweise */
.empty {
  margin: 0; padding: 26px 18px; text-align: center; color: var(--muted); font-size: .93rem;
  background: var(--surface); border: 1px dashed var(--border-strong); border-radius: var(--radius);
}
.project .empty { background: transparent; }
.error-box {
  margin: 0 0 16px; padding: 12px 14px; border-radius: var(--radius-sm); font-size: .9rem;
  background: var(--failed-bg); color: var(--failed-fg); border: 1px solid transparent;
}
.error-text { margin: 0 0 12px; font-size: .88rem; font-weight: 550; color: var(--failed-fg); }

/* Agenten */
.agents-panel { margin-top: 30px; }
.agents-title { margin: 0 0 4px; font-size: 1.05rem; font-weight: 650; }
.agents-hint { margin: 0 0 14px; font-size: .88rem; color: var(--muted); }
.agents-grid { display: grid; grid-template-columns: 1fr; gap: 14px; margin-bottom: 14px; }
@media (min-width: 640px) { .agents-grid { grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); } }
.agents-form .btn { min-width: 140px; }
.saved-note {
  margin: 0 0 12px; padding: 10px 12px; border-radius: var(--radius-sm); font-size: .9rem;
  background: var(--done-bg); color: var(--done-fg);
}

/* Anmeldung */
.auth { max-width: 400px; margin: clamp(28px, 9vh, 88px) auto 0; }
.auth-brand { display: flex; align-items: center; gap: 12px; justify-content: center; margin-bottom: 20px; }
.auth-brand h1 { margin: 0; font-size: 1.3rem; font-weight: 650; letter-spacing: -.015em; }
.auth .panel { padding: 22px; }
@media (min-width: 480px) { .auth .panel { padding: 26px; } }
.auth-title { margin: 0 0 4px; font-size: 1.05rem; font-weight: 650; }
.auth-hint { margin: 0 0 18px; font-size: .88rem; color: var(--muted); }
.login-form { display: flex; flex-direction: column; gap: 14px; }
.login-form .btn { width: 100%; margin-top: 2px; }
</style>
</head>
<body>
<?php
}

$enabled = is_string($config['view_password_hash'] ?? null) && $config['view_password_hash'] !== '';
if (!$enabled) {
    http_response_code(503);
    page_head('Nicht eingerichtet');
    ?>
<main class="shell">
<div class="auth">
<div class="auth-brand"><span class="brand-mark" aria-hidden="true">A</span><h1>Agent-Board</h1></div>
<div class="panel">
<h2 class="auth-title">Nicht eingerichtet</h2>
<p class="auth-hint">Die Ansichtsseite ist nicht eingerichtet. In <code>config.php</code> fehlt <code>view_password_hash</code>.</p>
</div>
</div>
</main>
</body>
</html>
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
$agentError = '';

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
    } elseif ($action === 'save_agents') {
        if (!$loggedIn) {
            http_response_code(403);
            $loginError = 'Bitte zuerst anmelden.';
        } else {
            require_once __DIR__ . '/db.php';
            $posted = $_POST['display_name'] ?? [];
            $posted = is_array($posted) ? $posted : [];
            $names = [];
            foreach (agent_token_names($config) as $tokenName) {
                $value = $posted[$tokenName] ?? '';
                $value = is_string($value) ? trim($value) : '';
                if (name_length($value) > 100) {
                    $agentError = 'Der Name für „' . $tokenName . '“ ist zu lang (höchstens 100 Zeichen).';
                    break;
                }
                $names[$tokenName] = $value;
            }
            if ($agentError !== '') {
                http_response_code(400);
            } else {
                $pdoSave = null;
                try {
                    $pdoSave = db($config);
                    $pdoSave->beginTransaction();
                    $upsert = $pdoSave->prepare(
                        'INSERT INTO agent_names (token_name, display_name) VALUES (?, ?)'
                        . ' ON DUPLICATE KEY UPDATE display_name = VALUES(display_name)'
                    );
                    $delete = $pdoSave->prepare('DELETE FROM agent_names WHERE token_name = ?');
                    foreach ($names as $tokenName => $value) {
                        if ($value === '') {
                            $delete->execute([$tokenName]);
                        } else {
                            $upsert->execute([$tokenName, $value]);
                        }
                    }
                    $pdoSave->commit();
                    header('Location: uebersicht.php?saved=agents', true, 303);
                    exit;
                } catch (Throwable $ex) {
                    if ($pdoSave instanceof PDO && $pdoSave->inTransaction()) {
                        $pdoSave->rollBack();
                    }
                    http_response_code(500);
                    $agentError = 'Namen konnten nicht gespeichert werden.';
                    error_log('agent-board: uebersicht save agents error: ' . $ex->getMessage());
                }
            }
        }
    } else {
        http_response_code(400);
        $loginError = 'Ungültige Anfrage.';
    }
}

if (!$loggedIn) {
    page_head('Anmeldung');
    ?>
<main class="shell">
<div class="auth">
<div class="auth-brand"><span class="brand-mark" aria-hidden="true">A</span><h1>Agent-Board</h1></div>
<div class="panel">
<h2 class="auth-title">Anmeldung</h2>
<p class="auth-hint">Bitte melde dich an, um Projekte und Aufgaben zu sehen.</p>
<?php if ($loginError !== ''): ?><p class="error-text" role="alert"><?= e($loginError) ?></p><?php endif; ?>
<form class="login-form" method="post" action="uebersicht.php">
<input type="hidden" name="action" value="login">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<div class="field">
<label class="field-label" for="password">Passwort</label>
<input id="password" type="password" name="password" autocomplete="current-password" required autofocus>
</div>
<button class="btn" type="submit">Anmelden</button>
</form>
</div>
</div>
</main>
</body>
</html>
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
$agentNames = [];
$filterProject = 0;
$filterStatus = '';

try {
    $pdo = db($config);

    try {
        foreach ($pdo->query('SELECT token_name, display_name FROM agent_names')->fetchAll() as $nameRow) {
            $agentNames[(string)$nameRow['token_name']] = (string)$nameRow['display_name'];
        }
    } catch (Throwable $ex) {
        $agentNames = []; // Tabelle fehlt (alte Installation): Token-Name anzeigen.
    }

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

/** Kurzer Auszug eines Nachrichtentextes für den Bezug (Zitat). */
function chat_excerpt(string $text, int $max): string
{
    $flat = preg_replace('/\s+/u', ' ', trim($text));
    if (is_string($flat)) {
        $text = trim($flat);
    }
    if (function_exists('mb_strlen')) {
        if (mb_strlen($text, 'UTF-8') > $max) {
            return rtrim(mb_substr($text, 0, $max, 'UTF-8')) . '…';
        }
        return $text;
    }
    if (strlen($text) > $max) {
        return rtrim(substr($text, 0, $max)) . '…';
    }
    return $text;
}

$shownTaskCount = 0;
foreach ($shownProjects as $p) {
    $shownTaskCount += count($tasksByProject[(int)$p['id']] ?? []);
}

page_head('Übersicht');
?>
<main class="shell">
<header class="topbar">
<div class="brand">
<span class="brand-mark" aria-hidden="true">A</span>
<div class="brand-text">
<h1>Agent-Board</h1>
<p class="brand-sub">Übersicht</p>
</div>
</div>
<form method="post" action="uebersicht.php">
<input type="hidden" name="action" value="logout">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<button class="btn btn-ghost" type="submit">Abmelden</button>
</form>
</header>

<?php if ($dbError !== ''): ?>
<div class="panel" style="margin-bottom:20px"><p class="error-box" style="margin:0" role="alert"><?= e($dbError) ?></p></div>
<?php else: ?>

<section class="panel filters-panel" aria-label="Filter">
<form class="filters" method="get" action="uebersicht.php">
<div class="field">
<label class="field-label" for="filter-project">Projekt</label>
<select id="filter-project" name="project">
<option value="">Alle Projekte</option>
<?php foreach ($projects as $project): ?>
<option value="<?= (int)$project['id'] ?>"<?= $filterProject === (int)$project['id'] ? ' selected' : '' ?>><?= e($project['name']) ?></option>
<?php endforeach; ?>
</select>
</div>
<div class="field">
<label class="field-label" for="filter-status">Status</label>
<select id="filter-status" name="status">
<option value="">Alle Status</option>
<?php foreach (VIEW_STATUSES as $key => $label): ?>
<option value="<?= e($key) ?>"<?= $filterStatus === $key ? ' selected' : '' ?>><?= e($label) ?></option>
<?php endforeach; ?>
</select>
</div>
<div class="filter-actions">
<button class="btn" type="submit">Filtern</button>
<?php if ($filterActive): ?><a class="link-quiet" href="uebersicht.php">Zurücksetzen</a><?php endif; ?>
</div>
</form>
<p class="summary"><?= count($shownProjects) ?> Projekte, <?= $shownTaskCount ?> Aufgaben</p>
</section>

<?php if ($projects === []): ?>
<p class="empty">Noch keine Projekte vorhanden.</p>
<?php elseif ($shownProjects === []): ?>
<p class="empty">Keine Aufgaben für diesen Filter.</p>
<?php endif; ?>

<?php foreach ($shownProjects as $project): ?>
<?php
    $pid = (int)$project['id'];
    $projectTasks = $tasksByProject[$pid] ?? [];
?>
<section class="project" aria-labelledby="project-<?= $pid ?>">
<div class="project-head">
<h2 id="project-<?= $pid ?>"><?= e($project['name']) ?></h2>
<span class="project-count"><?= count($projectTasks) ?> <?= count($projectTasks) === 1 ? 'Aufgabe' : 'Aufgaben' ?></span>
</div>
<?php if (($project['description'] ?? null) !== null && $project['description'] !== ''): ?>
<p class="desc"><?= e($project['description']) ?></p>
<?php endif; ?>

<?php if ($projectTasks === []): ?>
<p class="empty">Keine Aufgaben in diesem Projekt.</p>
<?php endif; ?>

<?php foreach ($projectTasks as $task): ?>
<?php
    $tid = (int)$task['id'];
    $status = (string)$task['status'];
    $statusLabel = VIEW_STATUSES[$status] ?? $status;
    $statusClass = isset(VIEW_STATUSES[$status]) ? 'st-' . $status : 'st-cancelled';
    $taskClosed = in_array($status, ['done', 'failed', 'cancelled'], true);
    $msgs = $messagesByTask[$tid] ?? [];
?>
<article class="task" aria-labelledby="task-<?= $tid ?>">
<div class="task-head">
<span class="task-id">#<?= $tid ?></span>
<h3 id="task-<?= $tid ?>"><?= e($task['title']) ?></h3>
<span class="badge <?= e($statusClass) ?>"><?= e($statusLabel) ?></span>
</div>
<p class="meta">
<span>Angelegt: <?= e(fmt((string)$task['created_at'])) ?></span>
<span>Geändert: <?= e(fmt((string)$task['updated_at'])) ?></span>
<span>Versuche: <?= (int)$task['attempts'] ?></span>
<?php if ($task['lease_until'] !== null): ?><span>Sperre bis: <?= e((string)$task['lease_until']) ?></span><?php endif; ?>
</p>
<?php if ($taskClosed): ?>
<p class="reopen-hint">Geschlossen – der Verlauf bleibt lesbar. Eine neue Nachricht im Thread öffnet die Aufgabe wieder auf „Offen“.</p>
<?php endif; ?>
<?php if ($task['result'] !== null && $task['result'] !== ''): ?>
<div class="result">
<span class="result-label"><?= $taskClosed ? 'Ergebnis:' : 'Letztes Ergebnis:' ?></span>
<p class="prose"><?= e((string)$task['result']) ?></p>
</div>
<?php endif; ?>
<?php if ($task['body'] !== ''): ?>
<details class="fold">
<summary>Auftrag</summary>
<div class="fold-body prose"><?= e((string)$task['body']) ?></div>
</details>
<?php endif; ?>
<?php if ($msgs !== []): ?>
<?php
    $msgCount = count($msgs);
    // Erster Absender links, alle anderen rechts; Initialenfarbe je Absender.
    $senders = [];
    $msgById = [];
    $answeredIds = [];
    foreach ($msgs as $msg) {
        $senderName = trim((string)$msg['agent']);
        if ($senderName === '') {
            $senderName = 'Unbekannt';
        }
        if (!in_array($senderName, $senders, true)) {
            $senders[] = $senderName;
        }
        $msgById[(int)$msg['id']] = $msg;
        $replyRef = (int)($msg['reply_to'] ?? 0);
        if ($replyRef > 0) {
            $answeredIds[$replyRef] = true;
        }
    }
    $prevAgent = null;
?>
<details class="fold">
<summary>Chatverlauf <span class="count">(<?= $msgCount ?>)</span></summary>
<div class="fold-body">
<ol class="chat" aria-label="Nachrichten">
<?php foreach ($msgs as $mi => $msg): ?>
<?php
    $agent = trim((string)$msg['agent']);
    if ($agent === '') {
        $agent = 'Unbekannt';
    }
    $senderIndex = (int)array_search($agent, $senders, true);
    $side = (count($senders) > 1 && $senderIndex > 0) ? 'right' : 'left';
    $tone = $senderIndex % 4;
    $groupStart = ($agent !== $prevAgent);
    $isLast = ($mi === $msgCount - 1);
    $initial = function_exists('mb_substr')
        ? mb_strtoupper(mb_substr($agent, 0, 1, 'UTF-8'), 'UTF-8')
        : strtoupper(substr($agent, 0, 1));
    $isQuestionMsg = !empty($msg['is_question']);
    $isAnswered = isset($answeredIds[(int)$msg['id']]);
    $replyTo = isset($msg['reply_to']) ? (int)$msg['reply_to'] : 0;
    $replyTarget = $replyTo > 0 ? ($msgById[$replyTo] ?? null) : null;
    $targetIsQuestion = $replyTarget !== null && !empty($replyTarget['is_question']);
    $targetAgent = $replyTarget !== null ? trim((string)$replyTarget['agent']) : '';
    if ($targetAgent === '') {
        $targetAgent = 'Unbekannt';
    }
    $quoteText = $replyTarget !== null ? chat_excerpt((string)$replyTarget['text'], 240) : '';
    $turnClass = 'chat-turn ' . $side . ' tone-' . $tone . ($groupStart ? ' group-start' : '') . ($isLast ? ' latest' : '');
?>
<li class="<?= e($turnClass) ?>">
<?php if ($side === 'left'): ?><span class="chat-avatar" aria-hidden="true"><?= e($initial) ?></span><?php endif; ?>
<div class="chat-stack">
<div class="chat-meta">
<?php if ($groupStart): ?><span class="chat-name"><?= e($agent) ?></span><?php endif; ?>
<?php if ($isQuestionMsg): ?><span class="chat-tag chat-tag-q">Frage</span><?php if ($isAnswered): ?><span class="chat-tag chat-tag-ok">Beantwortet</span><?php endif; ?><?php endif; ?>
<?php if ($replyTo > 0): ?><span class="chat-tag chat-tag-a"><?= $targetIsQuestion ? 'Antwort auf Frage' : 'Antwort' ?></span><?php endif; ?>
<span class="chat-time"><?= e((string)$msg['created_at']) ?></span>
<?php if ($isLast): ?><span class="chat-latest">Neuester Stand</span><?php endif; ?>
</div>
<div class="chat-bubble">
<?php if ($replyTo > 0): ?>
<div class="chat-quote">
<span class="chat-quote-label"><?= $targetIsQuestion ? 'Frage' : 'Nachricht' ?> #<?= $replyTo ?><?= $replyTarget !== null ? ' von ' . e($targetAgent) : '' ?></span>
<?php if ($quoteText !== ''): ?><span class="chat-quote-text"><?= e($quoteText) ?></span><?php endif; ?>
</div>
<?php endif; ?>
<p class="chat-text"><?= e((string)$msg['text']) ?></p>
</div>
</div>
<?php if ($side === 'right'): ?><span class="chat-avatar" aria-hidden="true"><?= e($initial) ?></span><?php endif; ?>
</li>
<?php $prevAgent = $agent; ?>
<?php endforeach; ?>
</ol>
</div>
</details>
<?php endif; ?>
</article>
<?php endforeach; ?>
</section>
<?php endforeach; ?>

<?php $agentTokens = agent_token_names($config); ?>
<?php if ($agentTokens !== []): ?>
<section class="panel agents-panel" aria-labelledby="agents-title">
<h2 id="agents-title" class="agents-title">Agenten</h2>
<p class="agents-hint">Anzeigename für jeden Token. Leer lassen: Dann erscheint der Token-Name.</p>
<?php if ($agentError !== ''): ?><p class="error-text" role="alert"><?= e($agentError) ?></p><?php endif; ?>
<?php if (($_GET['saved'] ?? '') === 'agents'): ?><p class="saved-note" role="status">Namen gespeichert.</p><?php endif; ?>
<form class="agents-form" method="post" action="uebersicht.php">
<input type="hidden" name="action" value="save_agents">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<div class="agents-grid">
<?php foreach ($agentTokens as $i => $tokenName): ?>
<div class="field">
<label class="field-label" for="agent-name-<?= $i ?>"><?= e($tokenName) ?></label>
<input id="agent-name-<?= $i ?>" type="text" name="display_name[<?= e($tokenName) ?>]" value="<?= e($agentNames[$tokenName] ?? '') ?>" maxlength="100" autocomplete="off">
</div>
<?php endforeach; ?>
</div>
<button class="btn" type="submit">Speichern</button>
</form>
</section>
<?php endif; ?>

<?php endif; ?>
</main>
</body>
</html>
