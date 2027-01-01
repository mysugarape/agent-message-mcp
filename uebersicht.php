<?php
declare(strict_types=1);

/**
 * Agent-Board: Ansichtsseite (uebersicht.php).
 *
 * Reine Ansicht: Projekte, Aufgaben und Nachrichten als Chat-Übersicht. Dazu
 * nach Login der Bereich "Agenten" für Anzeigenamen. Zugriff nur mit Passwort
 * (Hash aus config.php). Kein JavaScript: die Auswahl der Unterhaltung läuft
 * über Anker (#task-ID) und CSS.
 */

$config = require __DIR__ . '/config.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

require_once __DIR__ . '/tools.php';

const VIEW_STATUSES = [
    'open' => 'Offen',
    'in_progress' => 'In Arbeit',
    'waiting' => 'Wartet auf Antwort',
    'done' => 'Erledigt',
    'failed' => 'Fehlgeschlagen',
    'cancelled' => 'Storniert',
];

// CSS for the archive page: always dark, grouped lists, read-only thread.
const ARCHIVE_CSS = <<<'CSS'
body.archive-dark {
  color-scheme: dark;
  --bg: #0c1016;
  --surface: #151b24;
  --surface-2: #1a212c;
  --surface-3: #202836;
  --text: #e8edf4;
  --muted: #98a5b6;
  --faint: #6f7d90;
  --border: #242e3b;
  --border-strong: #33404f;
  --accent: #7ea2ff;
  --accent-hover: #96b4ff;
  --accent-soft: #1a2745;
  --on-accent: #0b1220;
  --shadow: 0 1px 2px rgba(0, 0, 0, .35), 0 14px 34px -24px rgba(0, 0, 0, .9);
  --open-bg: #1b2b4f;     --open-fg: #b9cbff;
  --claimed-bg: #3d2f12;  --claimed-fg: #ffd489;
  --question-bg: #33204f; --question-fg: #ddc2ff;
  --done-bg: #143627;     --done-fg: #a2e1ba;
  --failed-bg: #44201f;   --failed-fg: #ffb5b1;
  --cancelled-bg: #27313d; --cancelled-fg: #bcc7d5;
  --chat-bg: #111720;
  --chat-left-bg: #1a222d;  --chat-left-border: #28323f;
  --chat-right-bg: #1d2c4c; --chat-right-border: #2e4373;
  --quote-bg: rgba(255, 255, 255, .05);
  --code-bg: rgba(255, 255, 255, .09);
  --av0-bg: #22355f; --av0-fg: #b9cbff;
  --av1-bg: #3d2f12; --av1-fg: #ffd489;
  --av2-bg: #143627; --av2-fg: #a2e1ba;
  --av3-bg: #33204f; --av3-fg: #ddc2ff;
}
body.archive-dark .thread { display: block; margin-bottom: 16px; }
body.archive-dark .archive-back { display: inline-flex; }
body.archive-dark .archive-panel { padding: 18px; }
@media (min-width: 720px) { body.archive-dark .archive-panel { padding: 22px; } }
.archive-group { margin-top: 14px; border-top: 1px solid var(--border); padding-top: 12px; }
.archive-group:first-of-type { border-top: 0; padding-top: 0; }
.archive-group > summary {
  display: flex; align-items: center; gap: 8px; cursor: pointer; list-style: none;
  font-size: .95rem; font-weight: 650; color: var(--text); padding: 4px 0; user-select: none;
}
.archive-group > summary::-webkit-details-marker { display: none; }
.archive-group > summary::before {
  content: ""; flex: none; width: 6px; height: 6px;
  border-right: 1.5px solid currentColor; border-bottom: 1.5px solid currentColor; transform: rotate(-45deg);
}
.archive-group[open] > summary::before { transform: rotate(45deg); }
.archive-group .status-count { font-size: .78rem; font-weight: 600; color: var(--muted); }
.archive-list { list-style: none; margin: 10px 0 0; padding: 0; display: flex; flex-direction: column; gap: 6px; }
.archive-item {
  display: flex; align-items: center; justify-content: space-between; gap: 12px;
  padding: 11px 13px; border-radius: var(--radius-sm); background: var(--surface-2);
  border: 1px solid var(--border); color: var(--text); text-decoration: none;
}
.archive-item:hover { background: var(--surface-3); border-color: var(--border-strong); text-decoration: none; }
.archive-item-main { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
.archive-item-title { font-size: .93rem; font-weight: 620; overflow-wrap: anywhere; }
.archive-item-meta { font-size: .75rem; color: var(--muted); font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
.topbar-actions { display: flex; align-items: center; gap: 8px; flex: none; }
.archive-link .status-count { font-variant-numeric: tabular-nums; opacity: .85; }
CSS;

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

function page_head(string $title, string $extraCss = '', bool $neutral = false, string $bodyClass = ''): void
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
<meta name="theme-color" content="#f3f4f7" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#0c1016" media="(prefers-color-scheme: dark)">
<title><?= e($title) ?><?= $neutral ? '' : ' – Agent-Board' ?></title>
<?php if ($neutral): ?>
<style>
:root {
  color-scheme: light dark;
  --font: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
  --bg: #f3f4f7;
  --surface: #ffffff;
  --surface-2: #f7f8fa;
  --text: #141a22;
  --muted: #5c6877;
  --border: #e4e7ee;
  --border-strong: #cfd5e0;
  --accent: #2f5fe0;
  --accent-hover: #234cc0;
  --on-accent: #ffffff;
  --shadow: 0 1px 2px rgba(16, 24, 40, .04), 0 12px 32px -24px rgba(16, 24, 40, .35);
  --radius: 20px;
  --radius-sm: 12px;
  --failed-fg: #ad2424;
}
@media (prefers-color-scheme: dark) {
  :root {
    --bg: #0c1016;
    --surface: #151b24;
    --surface-2: #1a212c;
    --text: #e8edf4;
    --muted: #98a5b6;
    --border: #242e3b;
    --border-strong: #33404f;
    --accent: #7ea2ff;
    --accent-hover: #96b4ff;
    --on-accent: #0b1220;
    --shadow: 0 1px 2px rgba(0, 0, 0, .35), 0 14px 34px -24px rgba(0, 0, 0, .9);
    --failed-fg: #ffb5b1;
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
  -webkit-font-smoothing: antialiased;
}
.shell { width: 100%; max-width: 1180px; margin: 0 auto; padding: 18px 14px 56px; }
@media (min-width: 720px) { .shell { padding: 28px 24px 64px; } }
:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; border-radius: 8px; }
.panel {
  background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius);
  box-shadow: var(--shadow);
}
.btn {
  display: inline-flex; align-items: center; justify-content: center; gap: 6px;
  font: inherit; font-size: .88rem; font-weight: 600; line-height: 1.2;
  min-height: 40px; padding: 9px 16px; border-radius: var(--radius-sm);
  border: 1px solid transparent; cursor: pointer; white-space: nowrap;
  background: var(--accent); color: var(--on-accent);
}
.btn:hover { background: var(--accent-hover); }
.field { display: flex; flex-direction: column; gap: 5px; min-width: 0; }
.field-label { font-size: .72rem; font-weight: 650; letter-spacing: .05em; text-transform: uppercase; color: var(--muted); }
input[type=password] {
  font: inherit; font-size: .92rem; width: 100%; min-height: 40px; padding: 8px 12px;
  color: var(--text); background: var(--surface); border: 1px solid var(--border-strong); border-radius: var(--radius-sm);
}
.error-text { margin: 0 0 12px; font-size: .88rem; font-weight: 550; color: var(--failed-fg); }
.auth { max-width: 400px; margin: clamp(28px, 9vh, 88px) auto 0; }
.auth > h1 { margin: 0 0 20px; text-align: center; font-size: 1.3rem; font-weight: 650; letter-spacing: -.015em; }
.auth .panel { padding: 22px; }
@media (min-width: 480px) { .auth .panel { padding: 26px; } }
.auth-title { margin: 0 0 4px; font-size: 1.05rem; font-weight: 650; }
.auth-hint { margin: 0 0 18px; font-size: .88rem; color: var(--muted); }
.login-form { display: flex; flex-direction: column; gap: 14px; }
.login-form .btn { width: 100%; margin-top: 2px; }
</style>
<?php else: ?>
<style>
:root {
  color-scheme: light dark;
  --font: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
  --mono: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  --bg: #f3f4f7;
  --surface: #ffffff;
  --surface-2: #f7f8fa;
  --surface-3: #eef0f4;
  --text: #141a22;
  --muted: #5c6877;
  --faint: #8a95a5;
  --border: #e4e7ee;
  --border-strong: #cfd5e0;
  --accent: #2f5fe0;
  --accent-hover: #234cc0;
  --accent-soft: #eaf0ff;
  --on-accent: #ffffff;
  --shadow: 0 1px 2px rgba(16, 24, 40, .04), 0 12px 32px -24px rgba(16, 24, 40, .35);
  --radius: 20px;
  --radius-sm: 12px;
  --open-bg: #e6eeff;     --open-fg: #1c46bf;
  --claimed-bg: #fdf0d3;  --claimed-fg: #825200;
  --question-bg: #f0e6ff; --question-fg: #6126b5;
  --done-bg: #dff3e6;     --done-fg: #13603a;
  --failed-bg: #fce4e4;   --failed-fg: #ad2424;
  --cancelled-bg: #eaeef3; --cancelled-fg: #475261;
  --chat-bg: #f6f7fa;
  --chat-left-bg: #ffffff;  --chat-left-border: #e3e7ef;
  --chat-right-bg: #e7efff; --chat-right-border: #cfdcfb;
  --quote-bg: rgba(20, 26, 34, .04);
  --code-bg: rgba(20, 26, 34, .07);
  --av0-bg: #dbe6ff; --av0-fg: #2146b5;
  --av1-bg: #f7e8cb; --av1-fg: #7a5200;
  --av2-bg: #d8efe3; --av2-fg: #156040;
  --av3-bg: #e9e1fb; --av3-fg: #55309f;
}
@media (prefers-color-scheme: dark) {
  :root {
    --bg: #0c1016;
    --surface: #151b24;
    --surface-2: #1a212c;
    --surface-3: #202836;
    --text: #e8edf4;
    --muted: #98a5b6;
    --faint: #6f7d90;
    --border: #242e3b;
    --border-strong: #33404f;
    --accent: #7ea2ff;
    --accent-hover: #96b4ff;
    --accent-soft: #1a2745;
    --on-accent: #0b1220;
    --shadow: 0 1px 2px rgba(0, 0, 0, .35), 0 14px 34px -24px rgba(0, 0, 0, .9);
    --open-bg: #1b2b4f;     --open-fg: #b9cbff;
    --claimed-bg: #3d2f12;  --claimed-fg: #ffd489;
    --question-bg: #33204f; --question-fg: #ddc2ff;
    --done-bg: #143627;     --done-fg: #a2e1ba;
    --failed-bg: #44201f;   --failed-fg: #ffb5b1;
    --cancelled-bg: #27313d; --cancelled-fg: #bcc7d5;
    --chat-bg: #111720;
    --chat-left-bg: #1a222d;  --chat-left-border: #28323f;
    --chat-right-bg: #1d2c4c; --chat-right-border: #2e4373;
    --quote-bg: rgba(255, 255, 255, .05);
    --code-bg: rgba(255, 255, 255, .09);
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
.shell { width: 100%; max-width: 1180px; margin: 0 auto; padding: 18px 14px 56px; }
@media (min-width: 720px) { .shell { padding: 28px 24px 64px; } }

a { color: var(--accent); text-decoration: none; }
a:hover { text-decoration: underline; }
:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; border-radius: 8px; }

/* Kopfbereich */
.topbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 16px; }
.brand { display: flex; align-items: center; gap: 12px; min-width: 0; }
.brand-mark {
  flex: none; display: grid; place-items: center; width: 38px; height: 38px; border-radius: 12px;
  background: var(--accent); color: var(--on-accent); font-weight: 700; font-size: 1rem; letter-spacing: -.02em;
}
.brand-text { min-width: 0; }
.topbar h1 { margin: 0; font-size: 1.1rem; font-weight: 650; letter-spacing: -.015em; line-height: 1.25; }
.brand-sub { margin: 1px 0 0; font-size: .78rem; color: var(--muted); }

/* Flächen */
.panel {
  background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius);
  box-shadow: var(--shadow);
}

/* Buttons */
.btn {
  display: inline-flex; align-items: center; justify-content: center; gap: 6px;
  font: inherit; font-size: .88rem; font-weight: 600; line-height: 1.2;
  min-height: 40px; padding: 9px 16px; border-radius: var(--radius-sm);
  border: 1px solid transparent; cursor: pointer; white-space: nowrap;
  background: var(--accent); color: var(--on-accent);
}
.btn:hover { background: var(--accent-hover); }
.btn-ghost { background: transparent; color: var(--text); border-color: var(--border-strong); }
.btn-ghost:hover { background: var(--surface-2); }
.link-quiet { font-size: .88rem; font-weight: 550; padding: 8px 6px; }

/* Formularfelder */
.field { display: flex; flex-direction: column; gap: 5px; min-width: 0; }
.field-label { font-size: .72rem; font-weight: 650; letter-spacing: .05em; text-transform: uppercase; color: var(--muted); }
select, input[type=password], input[type=text], textarea {
  font: inherit; font-size: .92rem; width: 100%; min-height: 40px; padding: 8px 12px;
  color: var(--text); background: var(--surface-2); border: 1px solid var(--border-strong); border-radius: var(--radius-sm);
}
select { padding-right: 32px; }
input[type=password], input[type=text], textarea { background: var(--surface); }
input[type=password]::placeholder, input[type=text]::placeholder, textarea::placeholder { color: var(--faint); }
textarea { resize: vertical; min-height: 66px; line-height: 1.5; }

/* Filterleiste */
.toolbar { padding: 14px 16px; margin-bottom: 16px; }
.filters { display: grid; grid-template-columns: 1fr; gap: 10px; align-items: end; }
@media (min-width: 640px) { .filters { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto; } }
.filter-actions { display: flex; align-items: center; gap: 8px; }
@media (max-width: 639px) { .filter-actions .btn { flex: 1; } }
.summary { margin: 10px 0 0; font-size: .82rem; color: var(--muted); font-variant-numeric: tabular-nums; }

/* Status tabs with counters */
.status-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 12px 0 0; }
.status-tab {
  display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px;
  font-size: .78rem; font-weight: 620; color: var(--muted); background: var(--surface-2);
  border: 1px solid var(--border); white-space: nowrap;
}
.status-tab:hover { color: var(--text); border-color: var(--border-strong); text-decoration: none; }
.status-tab.active { background: var(--accent-soft); color: var(--accent); border-color: transparent; }
.status-count { font-variant-numeric: tabular-nums; opacity: .8; }

/* Waiting queue on top */
.queue-panel { padding: 16px 18px; margin-bottom: 16px; }
.queue-title { margin: 0 0 4px; font-size: .82rem; font-weight: 650; letter-spacing: .05em; text-transform: uppercase; color: var(--muted); }
.queue-empty { margin: 4px 0 0; font-size: .88rem; color: var(--muted); }
.queue-list { display: flex; flex-direction: column; gap: 14px; margin-top: 10px; }
.queue-item { padding: 12px 14px; border-radius: var(--radius-sm); background: var(--surface-2); border: 1px solid var(--border); }
.queue-head { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 10px; }
.queue-task { font-size: .95rem; font-weight: 650; color: var(--text); }
.queue-meta { font-size: .76rem; color: var(--muted); font-variant-numeric: tabular-nums; }
.queue-question {
  margin: 8px 0 10px; padding: 8px 11px; border-left: 3px solid var(--question-fg); border-radius: 8px;
  background: var(--surface); font-size: .9rem; white-space: pre-wrap; overflow-wrap: anywhere;
}
.queue-form { display: flex; flex-direction: column; gap: 6px; }
.queue-form .btn { align-self: flex-start; }

/* Stuck marker in the list */
.stuck-tag {
  display: inline-flex; align-items: center; padding: 1px 8px; border-radius: 999px; line-height: 1.6;
  font-size: .64rem; font-weight: 650; letter-spacing: .03em; white-space: nowrap;
  background: var(--failed-bg); color: var(--failed-fg);
}

/* Arbeitsfläche: Liste + Verlauf */
.workspace { display: block; }
@media (min-width: 960px) {
  .workspace { display: grid; grid-template-columns: 320px minmax(0, 1fr); gap: 18px; align-items: start; }
}

/* Unterhaltungsliste */
.conv-panel { padding: 10px; }
.panel-title {
  margin: 6px 8px 8px; font-size: .72rem; font-weight: 650; letter-spacing: .06em;
  text-transform: uppercase; color: var(--muted);
}
.conv-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 2px; }
.conv {
  display: flex; align-items: flex-start; gap: 11px; padding: 10px 10px; border-radius: 14px;
  color: var(--text); text-decoration: none; min-width: 0;
}
.conv:hover { background: var(--surface-2); text-decoration: none; }
.conv:focus-visible { outline-offset: -2px; }
.conv-avatar {
  flex: none; display: grid; place-items: center; width: 36px; height: 36px; margin-top: 1px;
  border-radius: 50%; font-size: .8rem; font-weight: 700;
  background: var(--av-bg, var(--surface-3)); color: var(--av-fg, var(--muted));
}
.conv.tone-0 .conv-avatar { --av-bg: var(--av0-bg); --av-fg: var(--av0-fg); }
.conv.tone-1 .conv-avatar { --av-bg: var(--av1-bg); --av-fg: var(--av1-fg); }
.conv.tone-2 .conv-avatar { --av-bg: var(--av2-bg); --av-fg: var(--av2-fg); }
.conv.tone-3 .conv-avatar { --av-bg: var(--av3-bg); --av-fg: var(--av3-fg); }
.conv-main { display: flex; flex-direction: column; gap: 2px; min-width: 0; flex: 1 1 auto; }
.conv-top { display: flex; align-items: baseline; justify-content: space-between; gap: 8px; min-width: 0; }
.conv-title { font-size: .9rem; font-weight: 620; letter-spacing: -.005em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }
.conv-time { flex: none; font-size: .7rem; color: var(--faint); font-variant-numeric: tabular-nums; white-space: nowrap; }
.conv-preview {
  font-size: .82rem; color: var(--muted); line-height: 1.4;
  display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; overflow-wrap: anywhere;
}
.conv-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 3px; }
.conv-project { font-size: .72rem; color: var(--faint); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 100%; }
.conv-new {
  display: inline-flex; align-items: center; gap: 5px; font-size: .68rem; font-weight: 650;
  letter-spacing: .04em; text-transform: uppercase; color: var(--accent);
}
.conv-new::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.conv.unread .conv-title { font-weight: 700; }
.conv.unread .conv-preview { color: var(--text); }
.conv .badge { font-size: .68rem; padding: 1px 8px 1px 6px; }
.conv.is-default { background: var(--surface-2); }
@media (min-width: 960px) {
  .conv-panel { position: sticky; top: 16px; max-height: calc(100vh - 32px); overflow-y: auto; }
  body:not(:has(.thread:target)) .conv.is-default { background: var(--accent-soft); box-shadow: inset 3px 0 0 var(--accent); }
}

/* Verlauf */
.threads { min-width: 0; }
.thread { display: none; overflow: hidden; scroll-margin-top: 14px; }
.thread:target { display: block; }
.threads:not(:has(.thread:target)) .thread:first-of-type { display: block; }
.back-link {
  display: none; align-items: center; gap: 6px; margin: 0 0 10px; padding: 8px 4px;
  font-size: .88rem; font-weight: 600; color: var(--accent);
}
@media (max-width: 959px) {
  .workspace:has(.thread:target) .conv-panel { display: none; }
  .workspace:has(.thread:target) .back-link { display: inline-flex; }
  .threads:not(:has(.thread:target)) .thread:first-of-type { display: none; }
}
@supports not selector(:has(*)) {
  .thread { display: block; margin-bottom: 16px; }
  .conv-panel { display: none; }
}

/* Kopf der Unterhaltung */
.thread-head { padding: 18px 18px 14px; border-bottom: 1px solid var(--border); }
@media (min-width: 720px) { .thread-head { padding: 20px 22px 16px; } }
.thread-title-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 10px; }
.task-id {
  flex: none; font-family: var(--mono); font-size: .74rem; font-weight: 600; color: var(--muted);
  background: var(--surface-2); border: 1px solid var(--border); border-radius: 7px; padding: 1px 7px;
  font-variant-numeric: tabular-nums;
}
.thread-head h2 { margin: 0; flex: 1 1 12rem; min-width: 0; font-size: 1.12rem; font-weight: 660; letter-spacing: -.015em; line-height: 1.35; overflow-wrap: anywhere; }
.thread-meta {
  display: flex; flex-wrap: wrap; gap: 3px 14px; margin: 9px 0 0;
  font-size: .78rem; color: var(--muted); font-variant-numeric: tabular-nums;
}
.thread-meta span { overflow-wrap: anywhere; }
.reply-hint {
  display: flex; align-items: flex-start; gap: 8px; margin: 12px 0 0; padding: 8px 11px;
  border-radius: var(--radius-sm); font-size: .82rem; line-height: 1.45;
  color: var(--muted); background: var(--surface-2); border: 1px solid var(--border);
}
.reply-hint::before {
  content: ""; flex: none; width: 7px; height: 7px; margin-top: 5px; border-radius: 50%;
  background: var(--done-fg);
}
.reply-hint.is-closed::before { background: var(--faint); }

/* Status-Abzeichen */
.badge {
  display: inline-flex; align-items: center; gap: 6px; flex: none;
  padding: 2px 10px 2px 8px; border-radius: 999px; font-size: .74rem; font-weight: 650; line-height: 1.5;
  background: var(--st-bg, var(--surface-2)); color: var(--st-fg, var(--muted)); white-space: nowrap;
}
.badge::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: currentColor; opacity: .9; }
.badge.st-open { --st-bg: var(--open-bg); --st-fg: var(--open-fg); }
.badge.st-in_progress { --st-bg: var(--claimed-bg); --st-fg: var(--claimed-fg); }
.badge.st-waiting { --st-bg: var(--question-bg); --st-fg: var(--question-fg); }
.badge.st-done { --st-bg: var(--done-bg); --st-fg: var(--done-fg); }
.badge.st-failed { --st-bg: var(--failed-bg); --st-fg: var(--failed-fg); }
.badge.st-cancelled { --st-bg: var(--cancelled-bg); --st-fg: var(--cancelled-fg); }

/* Auftrag und Ergebnis */
.thread-body { padding: 14px 14px 18px; background: var(--chat-bg); }
@media (min-width: 720px) { .thread-body { padding: 16px 22px 22px; } }
.result {
  margin: 0 0 12px; padding: 10px 12px; border-radius: var(--radius-sm);
  background: var(--surface); border: 1px solid var(--border); border-left: 3px solid var(--border-strong);
}
.result-label { display: block; font-size: .7rem; font-weight: 650; letter-spacing: .05em; text-transform: uppercase; color: var(--muted); margin-bottom: 2px; }
.prose { white-space: pre-wrap; overflow-wrap: anywhere; }
.result .prose { font-size: .9rem; margin: 0; }

/* Aufklappbares */
details.fold { margin: 0 0 12px; }
details.fold > summary {
  display: inline-flex; align-items: center; gap: 7px; cursor: pointer; list-style: none;
  font-size: .8rem; font-weight: 600; color: var(--muted); padding: 5px 10px; border-radius: 999px;
  background: var(--surface); border: 1px solid var(--border); user-select: none;
}
details.fold > summary::-webkit-details-marker { display: none; }
details.fold > summary::before {
  content: ""; flex: none; width: 5px; height: 5px;
  border-right: 1.5px solid currentColor; border-bottom: 1.5px solid currentColor; transform: rotate(-45deg);
}
details.fold[open] > summary::before { transform: rotate(45deg); }
details.fold > summary:hover { color: var(--text); border-color: var(--border-strong); }
.fold-body {
  margin-top: 8px; padding: 11px 13px; border-radius: var(--radius-sm); font-size: .9rem;
  background: var(--surface); border: 1px solid var(--border);
}

/* Nachrichten: Chatverlauf */
.chat {
  list-style: none; margin: 0; padding: 0;
  display: flex; flex-direction: column; gap: 3px;
}
.chat-turn { display: flex; align-items: flex-end; gap: 8px; margin: 0; }
.chat-turn.group-start { margin-top: 14px; }
.chat-turn.right { justify-content: flex-end; }
.chat-avatar {
  flex: none; display: grid; place-items: center; width: 30px; height: 30px; margin-bottom: 2px;
  border-radius: 50%; font-size: .72rem; font-weight: 700;
  background: var(--av-bg, var(--surface-3)); color: var(--av-fg, var(--muted));
}
.chat-turn.tone-0 .chat-avatar { --av-bg: var(--av0-bg); --av-fg: var(--av0-fg); }
.chat-turn.tone-1 .chat-avatar { --av-bg: var(--av1-bg); --av-fg: var(--av1-fg); }
.chat-turn.tone-2 .chat-avatar { --av-bg: var(--av2-bg); --av-fg: var(--av2-fg); }
.chat-turn.tone-3 .chat-avatar { --av-bg: var(--av3-bg); --av-fg: var(--av3-fg); }
.chat-stack { display: flex; flex-direction: column; gap: 3px; min-width: 0; max-width: calc(100% - 40px); }
.chat-turn.right .chat-stack { align-items: flex-end; }
.chat-meta { display: flex; flex-wrap: wrap; align-items: baseline; gap: 2px 8px; padding: 0 5px; }
.chat-name { font-size: .78rem; font-weight: 650; color: var(--text); overflow-wrap: anywhere; }
.chat-time { font-size: .7rem; color: var(--faint); font-variant-numeric: tabular-nums; white-space: nowrap; }
.chat-latest {
  display: inline-flex; align-items: center; gap: 5px; font-size: .64rem; font-weight: 650;
  letter-spacing: .05em; text-transform: uppercase; color: var(--accent);
}
.chat-latest::before { content: ""; width: 5px; height: 5px; border-radius: 50%; background: currentColor; }
.chat-bubble {
  padding: 9px 13px; border-radius: 18px; max-width: 100%;
  background: var(--chat-left-bg); border: 1px solid var(--chat-left-border); color: var(--text);
  box-shadow: 0 1px 1px rgba(16, 24, 40, .03);
}
.chat-turn.left.group-start .chat-bubble { border-top-left-radius: 6px; }
.chat-turn.right .chat-bubble { background: var(--chat-right-bg); border-color: var(--chat-right-border); }
.chat-turn.right.group-start .chat-bubble { border-top-right-radius: 6px; }
.chat-text { margin: 0; font-size: .92rem; line-height: 1.55; white-space: pre-wrap; overflow-wrap: anywhere; }
.chat-text a { color: var(--accent); text-decoration: underline; text-underline-offset: 2px; }
.chat-text code {
  font-family: var(--mono); font-size: .85em; padding: 1px 5px; border-radius: 5px;
  background: var(--code-bg); overflow-wrap: anywhere;
}
.chat-tag {
  display: inline-flex; align-items: center; padding: 0 7px; border-radius: 999px; line-height: 1.6;
  font-size: .64rem; font-weight: 650; letter-spacing: .03em; white-space: nowrap;
  background: var(--surface-3); color: var(--muted);
}
.chat-tag-q { background: var(--question-bg); color: var(--question-fg); }
.chat-tag-a { background: var(--open-bg); color: var(--open-fg); }
.chat-tag-ok { background: var(--done-bg); color: var(--done-fg); }
.chat-quote {
  display: flex; flex-direction: column; gap: 1px; min-width: 0;
  margin: 0 0 7px; padding: 5px 9px; border-radius: 9px;
  background: var(--quote-bg); border-left: 2px solid var(--border-strong);
}
.chat-quote-label { font-size: .64rem; font-weight: 650; letter-spacing: .05em; text-transform: uppercase; color: var(--muted); }
.chat-quote-text { font-size: .82rem; line-height: 1.45; color: var(--muted); white-space: pre-wrap; overflow-wrap: anywhere; }
@media (min-width: 720px) {
  .chat { gap: 4px; }
  .chat-turn.group-start { margin-top: 16px; }
  .chat-stack { max-width: min(74%, 36rem); }
  .chat-text { font-size: .93rem; }
}

/* Message delete controls (overview only) */
.btn-danger-ghost {
  min-height: 30px; padding: 5px 10px; font-size: .78rem;
  background: transparent; color: var(--failed-fg); border-color: var(--border-strong);
}
.btn-danger-ghost:hover { background: var(--failed-bg); border-color: transparent; }
.chat-delete { font-size: .68rem; color: var(--faint); }
.chat-delete > summary {
  display: inline-flex; padding: 2px 6px; border-radius: 6px; cursor: pointer;
  list-style: none; user-select: none;
}
.chat-delete > summary::-webkit-details-marker { display: none; }
.chat-delete > summary:hover { color: var(--failed-fg); }
.chat-delete-form {
  display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 4px;
  padding: 7px 9px; border-radius: 10px; background: var(--surface); border: 1px solid var(--border);
}
.chat-delete-confirm { margin: 0; font-size: .76rem; font-weight: 600; color: var(--text); }
.chat-deleted { display: flex; justify-content: center; margin: 8px 0; list-style: none; }
.chat-deleted-note {
  display: inline-flex; padding: 3px 12px; border-radius: 999px; font-size: .74rem; font-style: italic;
  color: var(--faint); background: var(--surface-2); border: 1px dashed var(--border-strong);
}

/* System lines in the thread */
.chat-system { display: flex; justify-content: center; margin: 10px 0; list-style: none; }
.chat-system-text {
  display: inline-flex; flex-wrap: wrap; align-items: baseline; justify-content: center; gap: 4px 6px;
  padding: 2px 12px; border-radius: 999px; font-size: .74rem; color: var(--muted);
  background: var(--surface-2); border: 1px solid var(--border); text-align: center;
}
.chat-system-text strong { color: var(--text); font-weight: 650; }
.chat-system-time { font-size: .68rem; color: var(--faint); font-variant-numeric: tabular-nums; white-space: nowrap; }

/* Leere Zustände, Fehler, Hinweise */
.empty {
  margin: 0; padding: 26px 18px; text-align: center; color: var(--muted); font-size: .92rem;
  background: var(--surface); border: 1px dashed var(--border-strong); border-radius: var(--radius);
}
.empty strong { display: block; margin-bottom: 4px; color: var(--text); font-weight: 620; }
.error-box {
  margin: 0 0 16px; padding: 12px 14px; border-radius: var(--radius-sm); font-size: .9rem;
  background: var(--failed-bg); color: var(--failed-fg); border: 1px solid transparent;
}
.error-text { margin: 0 0 12px; font-size: .88rem; font-weight: 550; color: var(--failed-fg); }

/* Agenten */
.agents-panel { margin-top: 22px; padding: 18px; }
@media (min-width: 720px) { .agents-panel { padding: 22px; } }
.agents-title { margin: 0 0 4px; font-size: 1.02rem; font-weight: 650; }
.agents-hint { margin: 0 0 14px; font-size: .86rem; color: var(--muted); }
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
<?= $extraCss ?>
</style>
<?php endif; ?>
</head>
<body<?= $bodyClass !== '' ? ' class="' . e($bodyClass) . '"' : '' ?>>
<?php
}

$enabled = is_string($config['view_password_hash'] ?? null) && $config['view_password_hash'] !== '';
if (!$enabled) {
    http_response_code(503);
    page_head('Anmeldung', '', true);
    ?>
<main class="shell">
<div class="auth">
<h1>Interner Bereich</h1>
<div class="panel">
<h2 class="auth-title">Nicht verfügbar</h2>
<p class="auth-hint">Der Zugang ist derzeit nicht verfügbar.</p>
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
$answerError = '';
$deleteError = '';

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
    } elseif ($action === 'answer_task') {
        if (!$loggedIn) {
            http_response_code(403);
            $loginError = 'Bitte zuerst anmelden.';
        } else {
            $taskId = isset($_POST['task_id']) && ctype_digit((string)$_POST['task_id']) ? (int)$_POST['task_id'] : 0;
            $text = is_string($_POST['text'] ?? null) ? trim((string)$_POST['text']) : '';
            if ($taskId <= 0) {
                http_response_code(400);
                $answerError = 'Ungültige Anfrage.';
            } elseif ($text === '') {
                http_response_code(400);
                $answerError = 'Bitte eine Antwort eingeben.';
            } else {
                try {
                    $pdoAnswer = db($config);
                    // Admin answer from the overview page: sender is Dev.
                    task_answer_waiting($pdoAnswer, $config, $taskId, $text, 'Dev', null);
                    header('Location: uebersicht.php?answered=' . $taskId . '#task-' . $taskId, true, 303);
                    exit;
                } catch (ToolError $ex) {
                    http_response_code(400);
                    $answerError = str_contains($ex->getMessage(), 'too long')
                        ? 'Die Antwort ist zu lang.'
                        : 'Antwort konnte nicht gespeichert werden. Die Aufgabe wartet nicht (mehr) auf Antwort.';
                } catch (Throwable $ex) {
                    http_response_code(500);
                    $answerError = 'Antwort konnte nicht gespeichert werden.';
                    error_log('agent-board: uebersicht answer task error: ' . $ex->getMessage());
                }
            }
        }
    } elseif ($action === 'delete_message') {
        if (!$loggedIn) {
            http_response_code(403);
            $loginError = 'Bitte zuerst anmelden.';
        } else {
            $messageId = isset($_POST['message_id']) && ctype_digit((string)$_POST['message_id']) ? (int)$_POST['message_id'] : 0;
            $taskId = isset($_POST['task_id']) && ctype_digit((string)$_POST['task_id']) ? (int)$_POST['task_id'] : 0;
            $confirmed = (string)($_POST['confirm'] ?? '') === '1';
            if ($messageId <= 0 || $taskId <= 0) {
                http_response_code(400);
                $deleteError = 'Ungültige Anfrage.';
            } elseif (!$confirmed) {
                http_response_code(400);
                $deleteError = 'Bitte das Löschen bestätigen.';
            } else {
                try {
                    soft_delete_message(db($config), $config, $messageId, 'Dev', $taskId);
                    header('Location: uebersicht.php?deleted=' . $messageId . '&open=' . $taskId . '#task-' . $taskId, true, 303);
                    exit;
                } catch (ToolError $ex) {
                    http_response_code(400);
                    $msg = $ex->getMessage();
                    if (str_contains($msg, 'already deleted')) {
                        $deleteError = 'Die Nachricht ist bereits gelöscht.';
                    } elseif (str_contains($msg, 'System messages')) {
                        $deleteError = 'Systemzeilen können nicht gelöscht werden.';
                    } elseif (str_contains($msg, 'Unknown message')) {
                        $deleteError = 'Die Nachricht wurde nicht gefunden.';
                    } elseif (str_contains($msg, 'does not belong')) {
                        $deleteError = 'Die Nachricht gehört nicht zu dieser Aufgabe.';
                    } else {
                        $deleteError = 'Nachricht konnte nicht gelöscht werden.';
                    }
                } catch (Throwable $ex) {
                    http_response_code(500);
                    $deleteError = 'Nachricht konnte nicht gelöscht werden.';
                    error_log('agent-board: uebersicht delete message error: ' . $ex->getMessage());
                }
            }
        }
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
    page_head('Anmeldung', '', true);
    ?>
<main class="shell">
<div class="auth">
<h1>Interner Bereich</h1>
<div class="panel">
<h2 class="auth-title">Anmeldung</h2>
<p class="auth-hint">Bitte melde dich an.</p>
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

function fmt(string $value): string
{
    return $value === '' ? '–' : $value;
}

/** Kurzer Auszug eines Nachrichtentextes für Vorschau und Bezug (Zitat). */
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

/**
 * Nachrichtentext sicher ausgeben: erst maskieren, dann `Code` und
 * http(s)-Links in HTML umsetzen. Alles andere bleibt Text.
 */
function chat_format(string $text): string
{
    $codeParts = preg_split('/`([^`\n]+)`/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($codeParts === false) {
        return e($text);
    }
    $html = '';
    foreach ($codeParts as $i => $part) {
        if ($i % 2 === 1) {
            $html .= '<code>' . e($part) . '</code>';
            continue;
        }
        $urlParts = preg_split('~(https?://[^\s<>"\']+)~i', $part, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($urlParts === false) {
            $html .= e($part);
            continue;
        }
        foreach ($urlParts as $j => $chunk) {
            if ($j % 2 === 0) {
                $html .= e($chunk);
                continue;
            }
            $url = $chunk;
            $trail = '';
            while ($url !== '' && in_array(substr($url, -1), ['.', ',', ';', ':', '!', '?', ')'], true)) {
                $trail = substr($url, -1) . $trail;
                $url = substr($url, 0, -1);
            }
            if ($url === '') {
                $html .= e($chunk);
            } else {
                $html .= '<a href="' . e($url) . '" rel="noopener noreferrer" target="_blank">' . e($url) . '</a>' . e($trail);
            }
        }
    }
    return $html;
}

function sender_initial(string $name): string
{
    return function_exists('mb_substr')
        ? mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8')
        : strtoupper(substr($name, 0, 1));
}

/**
 * Render one task thread (read-only). Used by the overview and by the archive.
 */
function render_task_thread(array $task, array $msgs, string $dbNow, bool $archiveReadOnly = false): void
{
    $tid = (int)$task['id'];
    $status = (string)$task['status'];
    $statusLabel = VIEW_STATUSES[$status] ?? $status;
    $statusClass = isset(VIEW_STATUSES[$status]) ? 'st-' . $status : 'st-cancelled';
    $taskClosed = in_array($status, ['done', 'failed', 'cancelled'], true);
    $msgCount = count($msgs);
    $lastContent = null;
    for ($li = $msgCount - 1; $li >= 0; $li--) {
        if (empty($msgs[$li]['is_system']) && empty($msgs[$li]['deleted_at'])) {
            $lastContent = $msgs[$li];
            break;
        }
    }
    $lastMsg = $lastContent;
    if ($lastMsg === null) {
        for ($li = $msgCount - 1; $li >= 0; $li--) {
            if (empty($msgs[$li]['deleted_at'])) {
                $lastMsg = $msgs[$li];
                break;
            }
        }
    }
    $threadStuck = $status === 'in_progress' && $task['lease_until'] !== null && (string)$task['lease_until'] < $dbNow;
    $lastAgent = $lastMsg !== null ? trim((string)$lastMsg['agent']) : '';
    if ($lastAgent === '') {
        $lastAgent = $lastMsg !== null ? 'Unbekannt' : '';
    }
    // Ergebnis-Kasten nur zeigen, wenn der Ergebnis-Text nicht schon als
    // Nachricht im Verlauf steht (z. B. bei alten Aufgaben ohne Abschlussnachricht).
    $resultText = $task['result'] !== null ? trim((string)$task['result']) : '';
    $resultInThread = false;
    if ($resultText !== '') {
        foreach ($msgs as $msg) {
            if (empty($msg['deleted_at']) && trim((string)$msg['text']) === $resultText) {
                $resultInThread = true;
                break;
            }
        }
    }
    ?>
<article class="thread panel" id="task-<?= $tid ?>" aria-labelledby="task-title-<?= $tid ?>">
<header class="thread-head">
<div class="thread-title-row">
<span class="task-id">#<?= $tid ?></span>
<h2 id="task-title-<?= $tid ?>"><?= e((string)$task['title']) ?></h2>
<span class="badge <?= e($statusClass) ?>"><?= e($statusLabel) ?></span>
</div>
<p class="thread-meta">
<span>Projekt: <?= e((string)$task['project_name']) ?></span>
<?php if ($lastMsg !== null): ?>
<span>Zuletzt: <?= e($lastAgent) ?> · <?= e((string)$lastMsg['created_at']) ?></span>
<?php else: ?>
<span>Noch keine Nachrichten</span>
<?php endif; ?>
<span>Angelegt: <?= e(fmt((string)$task['created_at'])) ?></span>
<span>Versuche: <?= (int)$task['attempts'] ?></span>
<?php if ($task['lease_until'] !== null): ?><span>Sperre bis: <?= e((string)$task['lease_until']) ?></span><?php endif; ?>
<?php if ($threadStuck): ?><span class="stuck-tag">liegen geblieben</span><?php endif; ?>
<?php if ($status === 'waiting'): ?>
<span>Wartet seit: <?= e(fmt((string)($task['waiting_since'] ?? $task['updated_at']))) ?></span>
<?php if (trim((string)($task['waiting_for'] ?? '')) !== ''): ?><span>Wartet auf: <?= e((string)$task['waiting_for']) ?></span><?php endif; ?>
<?php endif; ?>
</p>
<p class="reply-hint<?= $taskClosed ? ' is-closed' : '' ?>">
<?php if ($archiveReadOnly): ?>
Archiviert – der Verlauf ist schreibgeschützt.
<?php elseif ($taskClosed): ?>
Geschlossen – der Verlauf bleibt lesbar. Eine neue Nachricht im Thread öffnet die Aufgabe wieder auf „Offen“.
<?php else: ?>
Offen für Antworten – neue Nachrichten bleiben in diesem Thread.
<?php endif; ?>
</p>
</header>
<div class="thread-body">
<?php if ($resultText !== '' && !$resultInThread): ?>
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
    // Erster Absender links, alle anderen rechts; Initialenfarbe je Absender.
    $senders = [];
    $msgById = [];
    $answeredIds = [];
    $lastRegularId = 0;
    foreach ($msgs as $msg) {
        if (!empty($msg['is_system']) || !empty($msg['deleted_at'])) {
            continue;
        }
        $lastRegularId = (int)$msg['id'];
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
<ol class="chat" aria-label="Nachrichten">
<?php foreach ($msgs as $mi => $msg): ?>
<?php
    if (!empty($msg['deleted_at'])): ?>
<li class="chat-deleted"><span class="chat-deleted-note">Nachricht gelöscht</span></li>
<?php continue; endif; ?>
<?php
    $agent = trim((string)$msg['agent']);
    if ($agent === '') {
        $agent = 'Unbekannt';
    }
    if (!empty($msg['is_system'])): ?>
<li class="chat-system"><span class="chat-system-text"><strong><?= e($agent) ?></strong> <?= e((string)$msg['text']) ?><span class="chat-system-time"><?= e((string)$msg['created_at']) ?></span></span></li>
<?php continue; endif; ?>
<?php
    $senderIndex = (int)array_search($agent, $senders, true);
    $side = (count($senders) > 1 && $senderIndex > 0) ? 'right' : 'left';
    $tone = $senderIndex % 4;
    $groupStart = ($agent !== $prevAgent);
    $isLast = ((int)$msg['id'] === $lastRegularId);
    $initial = sender_initial($agent);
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
<p class="chat-text"><?= chat_format((string)$msg['text']) ?></p>
</div>
<?php if (!$archiveReadOnly): ?>
<details class="chat-delete">
<summary>Löschen</summary>
<form class="chat-delete-form" method="post" action="uebersicht.php">
<input type="hidden" name="action" value="delete_message">
<input type="hidden" name="csrf" value="<?= e((string)$_SESSION['csrf']) ?>">
<input type="hidden" name="task_id" value="<?= $tid ?>">
<input type="hidden" name="message_id" value="<?= (int)$msg['id'] ?>">
<input type="hidden" name="confirm" value="1">
<p class="chat-delete-confirm">Nachricht wirklich löschen?</p>
<button class="btn btn-danger-ghost" type="submit">Ja, löschen</button>
</form>
</details>
<?php endif; ?>
</div>
<?php if ($side === 'right'): ?><span class="chat-avatar" aria-hidden="true"><?= e($initial) ?></span><?php endif; ?>
</li>
<?php $prevAgent = $agent; ?>
<?php endforeach; ?>
</ol>
<?php else: ?>
<p class="empty"><strong>Noch keine Nachrichten</strong>Der Thread ist leer. Die erste Nachricht startet die Unterhaltung.</p>
<?php endif; ?>
</div>
</article>
<?php
}

// ---------------------------------------------------------------------------
// Archive view (?archiv=1): archived done tasks, grouped by completion date
// ---------------------------------------------------------------------------

$archiveMode = isset($_GET['archiv']);
if ($archiveMode) {
    $archiveError = '';
    $archivedTasks = [];
    $archivedMessages = [];
    $archDbNow = '';
    $openArchived = null;

    try {
        $pdoArchive = db($config);
        $archDbNow = (string)$pdoArchive->query('SELECT NOW()')->fetchColumn();
        $archivedTasks = $pdoArchive->query(
            "SELECT t.*, p.name AS project_name FROM tasks t JOIN projects p ON p.id = t.project_id
             WHERE t.archived_at IS NOT NULL
             ORDER BY t.updated_at DESC, t.id DESC"
        )->fetchAll();
        $archIds = array_map(static fn(array $t): int => (int)$t['id'], $archivedTasks);
        if ($archIds !== []) {
            $placeholders = implode(',', array_fill(0, count($archIds), '?'));
            $st = $pdoArchive->prepare("SELECT * FROM messages WHERE task_id IN ({$placeholders}) ORDER BY id ASC");
            $st->execute($archIds);
            foreach ($st->fetchAll() as $msg) {
                $archivedMessages[(int)$msg['task_id']][] = $msg;
            }
        }
        if (isset($_GET['open']) && ctype_digit((string)$_GET['open'])) {
            $candidate = (int)$_GET['open'];
            foreach ($archivedTasks as $at) {
                if ((int)$at['id'] === $candidate) {
                    $openArchived = $at;
                    break;
                }
            }
        }
    } catch (Throwable $ex) {
        http_response_code(500);
        $archiveError = 'Archiv konnte nicht geladen werden.';
        error_log('agent-board: uebersicht archive error: ' . $ex->getMessage());
    }

    // Group by completion date (day of updated_at).
    $monthNames = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    $groups = [];
    foreach ($archivedTasks as $at) {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string)$at['updated_at']);
        $dayKey = $dt !== false ? $dt->format('Y-m-d') : substr((string)$at['updated_at'], 0, 10);
        if (!isset($groups[$dayKey])) {
            $label = $dayKey;
            if ($dt !== false) {
                $label = (int)$dt->format('j') . '. ' . ($monthNames[(int)$dt->format('n')] ?? $dt->format('F'));
            }
            $groups[$dayKey] = ['label' => $label, 'tasks' => []];
        }
        $groups[$dayKey]['tasks'][] = $at;
    }

    page_head('Archiv', ARCHIVE_CSS, false, 'archive-dark');
    ?>
<main class="shell">
<header class="topbar">
<div class="brand">
<span class="brand-mark" aria-hidden="true">A</span>
<div class="brand-text">
<h1>Agent-Board</h1>
<p class="brand-sub">Archiv</p>
</div>
</div>
<div class="topbar-actions">
<a class="btn btn-ghost" href="uebersicht.php">← Zur Übersicht</a>
<form method="post" action="uebersicht.php">
<input type="hidden" name="action" value="logout">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<button class="btn btn-ghost" type="submit">Abmelden</button>
</form>
</div>
</header>
<?php if ($archiveError !== ''): ?>
<div class="panel" style="padding:16px"><p class="error-box" style="margin:0" role="alert"><?= e($archiveError) ?></p></div>
<?php else: ?>
<?php if ($openArchived !== null): ?>
<a class="back-link archive-back" href="uebersicht.php?archiv=1">← Zurück zum Archiv</a>
<?php render_task_thread($openArchived, $archivedMessages[(int)$openArchived['id']] ?? [], $archDbNow, true); ?>
<?php endif; ?>
<section class="panel archive-panel" aria-labelledby="archive-title">
<h2 class="queue-title" id="archive-title">Archiviert <span class="status-count"><?= count($archivedTasks) ?></span></h2>
<?php if ($archivedTasks === []): ?>
<p class="queue-empty">Noch keine archivierten Aufgaben. Erledigte Aufgaben wandern am nächsten Tag ins Archiv.</p>
<?php else: ?>
<?php foreach ($groups as $group): ?>
<details class="archive-group" open>
<summary><span><?= e($group['label']) ?></span> <span class="status-count"><?= count($group['tasks']) ?></span></summary>
<ol class="archive-list">
<?php foreach ($group['tasks'] as $at): ?>
<?php $atid = (int)$at['id']; ?>
<li><a class="archive-item" href="uebersicht.php?archiv=1&amp;open=<?= $atid ?>#task-<?= $atid ?>">
<span class="archive-item-main">
<span class="archive-item-title"><?= e((string)$at['title']) ?></span>
<span class="archive-item-meta">#<?= $atid ?> · <?= e((string)$at['project_name']) ?> · erledigt <?= e((string)$at['updated_at']) ?><?= $at['archived_at'] !== null ? ' · archiviert ' . e((string)$at['archived_at']) : '' ?></span>
</span>
<span class="badge st-done">Erledigt</span>
</a></li>
<?php endforeach; ?>
</ol>
</details>
<?php endforeach; ?>
<?php endif; ?>
</section>
<?php endif; ?>
</main>
</body>
</html>
<?php
    exit;
}

$dbError = '';
$projects = [];
$tasks = [];
$messagesByTask = [];
$agentNames = [];
$filterProject = 0;
$filterStatus = '';
$queueTasks = [];
$queueMessagesByTask = [];
$statusCounts = [];
$totalCount = 0;
$archiveCount = 0;
$dbNow = '';

try {
    $pdo = db($config);
    // Daily archive run: done tasks from before today (Europe/Berlin).
    archive_done_tasks($pdo);

    try {
        foreach ($pdo->query('SELECT token_name, display_name FROM agent_names')->fetchAll() as $nameRow) {
            $agentNames[(string)$nameRow['token_name']] = (string)$nameRow['display_name'];
        }
    } catch (Throwable $ex) {
        $agentNames = []; // Tabelle fehlt (alte Installation): Token-Name anzeigen.
    }

    $projects = $pdo->query('SELECT * FROM projects ORDER BY name ASC')->fetchAll();
    $dbNow = (string)$pdo->query('SELECT NOW()')->fetchColumn();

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

    // Number of archived tasks for the archive button.
    $archiveCount = (int)$pdo->query('SELECT COUNT(*) FROM tasks WHERE archived_at IS NOT NULL')->fetchColumn();

    // Counters per status for the tabs. Archived tasks are not counted; the
    // counters respect the project filter only.
    $countSql = 'SELECT status, COUNT(*) AS c FROM tasks WHERE archived_at IS NULL';
    $countParams = [];
    if ($filterProject > 0) {
        $countSql .= ' AND project_id = ?';
        $countParams[] = $filterProject;
    }
    $countSql .= ' GROUP BY status';
    $st = $pdo->prepare($countSql);
    $st->execute($countParams);
    $statusCounts = array_fill_keys(array_keys(VIEW_STATUSES), 0);
    foreach ($st->fetchAll() as $countRow) {
        $key = (string)$countRow['status'];
        if (isset($statusCounts[$key])) {
            $statusCounts[$key] = (int)$countRow['c'];
        }
        $totalCount += (int)$countRow['c'];
    }

    // Waiting queue on top: all waiting tasks (project filter applies).
    $queueSql = "SELECT t.*, p.name AS project_name FROM tasks t JOIN projects p ON p.id = t.project_id WHERE t.status = 'waiting' AND t.archived_at IS NULL";
    $queueParams = [];
    if ($filterProject > 0) {
        $queueSql .= ' AND t.project_id = ?';
        $queueParams[] = $filterProject;
    }
    $queueSql .= ' ORDER BY COALESCE(t.waiting_since, t.updated_at) ASC, t.id ASC';
    $st = $pdo->prepare($queueSql);
    $st->execute($queueParams);
    $queueTasks = $st->fetchAll();
    $queueIds = array_map(static fn(array $t): int => (int)$t['id'], $queueTasks);
    if ($queueIds !== []) {
        $placeholders = implode(',', array_fill(0, count($queueIds), '?'));
        $st = $pdo->prepare("SELECT * FROM messages WHERE task_id IN ({$placeholders}) ORDER BY id ASC");
        $st->execute($queueIds);
        foreach ($st->fetchAll() as $msg) {
            $queueMessagesByTask[(int)$msg['task_id']][] = $msg;
        }
    }

    // Sortierung nach letzter Aktivität: neueste Nachricht, sonst letzte Änderung.
    $sql = 'SELECT t.*, p.name AS project_name,
                   (SELECT MAX(m.created_at) FROM messages m WHERE m.task_id = t.id AND m.deleted_at IS NULL) AS last_message_at
            FROM tasks t JOIN projects p ON p.id = t.project_id';
    $where = ['t.archived_at IS NULL'];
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
    $sql .= ' ORDER BY COALESCE(last_message_at, t.updated_at) DESC, t.id DESC';

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $tasks = $st->fetchAll();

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

// "Neu"-Marker: merkt sich in der Sitzung, welche Unterhaltung zuletzt geöffnet
// wurde (?open=ID). Der Marker bleibt, bis die Unterhaltung geöffnet wird.
// Der Lesestand der Werkzeuge (task_reads) bleibt unberührt.
$openedTask = 0;
if (isset($_GET['open']) && ctype_digit((string)$_GET['open'])) {
    $candidate = (int)$_GET['open'];
    foreach ($tasks as $task) {
        if ((int)$task['id'] === $candidate) {
            $openedTask = $candidate;
            break;
        }
    }
}
$hasSeen = isset($_SESSION['seen']) && is_array($_SESSION['seen']);
$seen = $hasSeen ? $_SESSION['seen'] : [];
$newTasks = [];
foreach ($tasks as $task) {
    $tid = (int)$task['id'];
    $msgs = $messagesByTask[$tid] ?? [];
    $visibleMsgs = array_values(array_filter($msgs, static fn(array $m): bool => empty($m['deleted_at'])));
    if ($visibleMsgs === []) {
        continue;
    }
    $lastId = (int)$visibleMsgs[count($visibleMsgs) - 1]['id'];
    $prev = $hasSeen && isset($seen[$tid]) ? (int)$seen[$tid] : null;
    if ($hasSeen && $prev !== null && $lastId > $prev && $tid !== $openedTask) {
        $newTasks[$tid] = true;
    }
    if (!$hasSeen || $tid === $openedTask || $prev === null) {
        $seen[$tid] = $tid === $openedTask ? $lastId : max($prev ?? 0, $lastId);
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $_SESSION['seen'] = $seen;
}

// Filter für Links in der Liste erhalten.
$filterQuery = [];
if ($filterProject > 0) {
    $filterQuery['project'] = $filterProject;
}
if ($filterStatus !== '') {
    $filterQuery['status'] = $filterStatus;
}
$tabQuery = [];
if ($filterProject > 0) {
    $tabQuery['project'] = $filterProject;
}

// Aktive Unterhaltung in der Liste (CSS :has + :target, kein JavaScript).
$activeCss = '';
foreach ($tasks as $task) {
    $tid = (int)$task['id'];
    $activeCss .= 'body:has(#task-' . $tid . ':target) .conv[href$="#task-' . $tid . '"]{background:var(--accent-soft);box-shadow:inset 3px 0 0 var(--accent);}';
}

$shownTaskCount = count($tasks);
$firstTaskId = $tasks !== [] ? (int)$tasks[0]['id'] : 0;

page_head('Übersicht', $activeCss);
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
<div class="topbar-actions">
<a class="btn btn-ghost archive-link" href="uebersicht.php?archiv=1">Archiv <span class="status-count"><?= $archiveCount ?></span></a>
<form method="post" action="uebersicht.php">
<input type="hidden" name="action" value="logout">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<button class="btn btn-ghost" type="submit">Abmelden</button>
</form>
</div>
</header>

<?php if ($dbError !== ''): ?>
<div class="panel" style="padding:16px"><p class="error-box" style="margin:0" role="alert"><?= e($dbError) ?></p></div>
<?php else: ?>
<?php if (isset($_GET['answered']) && ctype_digit((string)$_GET['answered'])): ?>
<p class="saved-note" role="status">Antwort gespeichert.</p>
<?php endif; ?>
<?php if (isset($_GET['deleted']) && ctype_digit((string)$_GET['deleted'])): ?>
<p class="saved-note" role="status">Nachricht gelöscht.</p>
<?php endif; ?>
<?php if ($deleteError !== ''): ?>
<p class="error-box" role="alert"><?= e($deleteError) ?></p>
<?php endif; ?>

<section class="panel queue-panel" aria-labelledby="queue-title">
<h2 class="queue-title" id="queue-title">Wartet auf Antwort <span class="status-count"><?= count($queueTasks) ?></span></h2>
<?php if ($answerError !== ''): ?><p class="error-text" role="alert"><?= e($answerError) ?></p><?php endif; ?>
<?php if ($queueTasks === []): ?>
<p class="queue-empty">Keine offenen Fragen. Aufgaben, die auf eine Antwort warten, erscheinen hier.</p>
<?php else: ?>
<div class="queue-list">
<?php foreach ($queueTasks as $qt): ?>
<?php
    $qtid = (int)$qt['id'];
    $qmsgs = $queueMessagesByTask[$qtid] ?? [];
    $qText = '';
    for ($qi = count($qmsgs) - 1; $qi >= 0; $qi--) {
        if (!empty($qmsgs[$qi]['is_question']) && empty($qmsgs[$qi]['is_system']) && empty($qmsgs[$qi]['deleted_at'])) {
            $qText = (string)$qmsgs[$qi]['text'];
            break;
        }
    }
    if ($qText === '') {
        for ($qi = count($qmsgs) - 1; $qi >= 0; $qi--) {
            if (empty($qmsgs[$qi]['is_system']) && empty($qmsgs[$qi]['deleted_at'])) {
                $qText = (string)$qmsgs[$qi]['text'];
                break;
            }
        }
    }
    $qFor = trim((string)($qt['waiting_for'] ?? ''));
    $qSince = fmt((string)($qt['waiting_since'] ?? $qt['updated_at']));
?>
<article class="queue-item" id="wait-<?= $qtid ?>">
<div class="queue-head">
<a class="queue-task" href="uebersicht.php?open=<?= $qtid ?>#task-<?= $qtid ?>">#<?= $qtid ?> <?= e((string)$qt['title']) ?></a>
<span class="queue-meta"><?= e((string)$qt['project_name']) ?> · seit <?= e($qSince) ?><?= $qFor !== '' ? ' · wartet auf ' . e($qFor) : '' ?></span>
</div>
<?php if ($qText !== ''): ?><blockquote class="queue-question"><?= e($qText) ?></blockquote><?php endif; ?>
<form class="queue-form" method="post" action="uebersicht.php">
<input type="hidden" name="action" value="answer_task">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<input type="hidden" name="task_id" value="<?= $qtid ?>">
<label class="field-label" for="answer-<?= $qtid ?>">Antwort als Dev</label>
<textarea id="answer-<?= $qtid ?>" name="text" rows="2" required placeholder="Antwort in den Thread schreiben …"></textarea>
<button class="btn" type="submit">Antwort senden</button>
</form>
</article>
<?php endforeach; ?>
</div>
<?php endif; ?>
</section>

<section class="panel toolbar" aria-label="Filter">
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
<p class="summary"><?= $shownTaskCount ?> <?= $shownTaskCount === 1 ? 'Unterhaltung' : 'Unterhaltungen' ?></p>
<nav class="status-tabs" aria-label="Status">
<a class="status-tab<?= $filterStatus === '' ? ' active' : '' ?>" href="<?= e('uebersicht.php' . ($tabQuery !== [] ? '?' . http_build_query($tabQuery) : '') . '#liste') ?>">Alle <span class="status-count"><?= $totalCount ?></span></a>
<?php foreach (VIEW_STATUSES as $key => $label): ?>
<?php $tabParams = $tabQuery; $tabParams['status'] = $key; ?>
<a class="status-tab<?= $filterStatus === $key ? ' active' : '' ?>" href="<?= e('uebersicht.php?' . http_build_query($tabParams) . '#liste') ?>"><?= e($label) ?> <span class="status-count"><?= (int)($statusCounts[$key] ?? 0) ?></span></a>
<?php endforeach; ?>
</nav>
</section>

<?php if ($tasks === []): ?>
<p class="empty">
<?php if ($projects === []): ?>
<strong>Noch keine Unterhaltungen</strong>
Sobald ein Agent eine Aufgabe anlegt, erscheint sie hier als Chat.
<?php else: ?>
<strong>Keine Unterhaltungen für diesen Filter</strong>
Andere Filter wählen oder <a href="uebersicht.php">alle anzeigen</a>.
<?php endif; ?>
</p>
<?php else: ?>

<div class="workspace">
<aside class="panel conv-panel" id="liste" aria-label="Unterhaltungen">
<h2 class="panel-title">Unterhaltungen</h2>
<ol class="conv-list">
<?php foreach ($tasks as $task): ?>
<?php
    $tid = (int)$task['id'];
    $status = (string)$task['status'];
    $statusLabel = VIEW_STATUSES[$status] ?? $status;
    $statusClass = isset(VIEW_STATUSES[$status]) ? 'st-' . $status : 'st-cancelled';
    $msgs = $messagesByTask[$tid] ?? [];
    $lastContent = null;
    for ($li = count($msgs) - 1; $li >= 0; $li--) {
        if (empty($msgs[$li]['is_system']) && empty($msgs[$li]['deleted_at'])) {
            $lastContent = $msgs[$li];
            break;
        }
    }
    $lastMsg = $lastContent;
    if ($lastMsg === null) {
        for ($li = count($msgs) - 1; $li >= 0; $li--) {
            if (empty($msgs[$li]['deleted_at'])) {
                $lastMsg = $msgs[$li];
                break;
            }
        }
    }
    $lastAgent = $lastMsg !== null ? trim((string)$lastMsg['agent']) : '';
    if ($lastAgent === '') {
        $lastAgent = $lastMsg !== null ? 'Unbekannt' : '';
    }
    $preview = $lastMsg !== null ? chat_excerpt((string)$lastMsg['text'], 140) : 'Noch keine Nachrichten';
    $convTone = $lastMsg !== null ? (crc32($lastAgent) % 4) : 0;
    // Derived state: in_progress with an expired lease (no own DB status).
    $isStuck = $status === 'in_progress' && $task['lease_until'] !== null && (string)$task['lease_until'] < $dbNow;
    $convClass = 'conv tone-' . $convTone . (isset($newTasks[$tid]) ? ' unread' : '') . ($tid === $firstTaskId ? ' is-default' : '');
?>
<li>
<a class="<?= e($convClass) ?>" href="<?= e('uebersicht.php?' . http_build_query(['open' => $tid] + $filterQuery) . '#task-' . $tid) ?>" aria-label="Unterhaltung #<?= $tid ?>: <?= e((string)$task['title']) ?>">
<span class="conv-avatar" aria-hidden="true"><?= $lastMsg !== null ? e(sender_initial($lastAgent)) : '#' ?></span>
<span class="conv-main">
<span class="conv-top">
<span class="conv-title"><?= e((string)$task['title']) ?></span>
<span class="conv-time"><?= e(fmt((string)($lastMsg['created_at'] ?? $task['updated_at']))) ?></span>
</span>
<span class="conv-preview"><?= e($preview) ?></span>
<span class="conv-meta">
<span class="badge <?= e($statusClass) ?>"><?= e($statusLabel) ?></span>
<?php if ($isStuck): ?><span class="stuck-tag" title="In Arbeit, aber die Übernahme ist abgelaufen">liegen geblieben</span><?php endif; ?>
<span class="conv-project"><?= e((string)$task['project_name']) ?></span>
<?php if (isset($newTasks[$tid])): ?><span class="conv-new">Neu</span><?php endif; ?>
</span>
</span>
</a>
</li>
<?php endforeach; ?>
</ol>
</aside>

<section class="threads" aria-label="Verlauf">
<a class="back-link" href="#liste">← Alle Unterhaltungen</a>
<?php foreach ($tasks as $task): ?>
<?php render_task_thread($task, $messagesByTask[(int)$task['id']] ?? [], $dbNow); ?>
<?php endforeach; ?>
</section>
</div>

<?php endif; ?>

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
