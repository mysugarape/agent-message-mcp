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
  --bg: #0a0d10;
  --surface: #0f1418;
  --surface-2: #141a20;
  --surface-3: #1b242c;
  --text: #e7edf2;
  --muted: #8794a1;
  --faint: #6f7d8a;
  --border: #1c242c;
  --border-strong: #26323d;
  --accent: #c8f560;
  --accent-hover: #d4fa76;
  --accent-soft: #182129;
  --on-accent: #0b0f0c;
  --shadow: 0 1px 2px rgba(0, 0, 0, .35), 0 14px 34px -24px rgba(0, 0, 0, .9);
  --open-bg: #1a222b;     --open-fg: #a9b6c2;
  --claimed-bg: #10262c;  --claimed-fg: #6ee7f9;
  --question-bg: #2e2011; --question-fg: #ffb35c;
  --done-bg: #1b2811;     --done-fg: #c8f560;
  --failed-bg: #331613;   --failed-fg: #ff8f7a;
  --cancelled-bg: #1a1d20; --cancelled-fg: #6f7d8a;
  --chat-bg: #0c1115;
  --chat-left-bg: #141b21;  --chat-left-border: #202b35;
  --chat-right-bg: #18241a; --chat-right-border: #2b3e23;
  --quote-bg: rgba(255, 255, 255, .05);
  --code-bg: #0b1014;
  --av0-bg: #22303c; --av0-fg: #c8f560;
  --av1-bg: #2b2438; --av1-fg: #c7a6ff;
  --av2-bg: #12302c; --av2-fg: #6ee7f9;
  --av3-bg: #33261a; --av3-fg: #ffb35c;
}
body.archive-dark .thread { display: block; margin-bottom: 16px; }
body.archive-dark .archive-back { display: inline-flex; }
.archive-panel { padding: 0; overflow: hidden; }
.archive-hero {
  position: relative;
  padding: 24px 22px 20px;
  border-bottom: 1px solid var(--border);
  background:
    radial-gradient(120% 140% at 100% 0%, rgba(200,245,96,.10) 0%, rgba(200,245,96,0) 45%),
    linear-gradient(180deg, #121a1f 0%, #0f1418 100%);
}
.archive-kicker { margin: 0 0 7px; font-size: 10px; letter-spacing: .16em; text-transform: uppercase; font-weight: 700; color: var(--lime); }
.archive-hero h2 { margin: 0; font-size: 26px; line-height: 1.1; letter-spacing: -.025em; font-weight: 650; color: var(--text); }
.archive-intro { margin: 9px 0 0; max-width: 58ch; font-size: 12.5px; line-height: 1.55; color: var(--muted); }
.archive-stats { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 16px; }
.archive-stat { display: inline-flex; align-items: baseline; gap: 6px; padding: 7px 10px; border-radius: 8px; border: 1px solid var(--line2); background: #0c1115; color: var(--muted); font-size: 11px; }
.archive-stat strong { color: var(--text); font-size: 13px; font-variant-numeric: tabular-nums; }
.archive-empty { margin: 18px 22px 24px; padding: 18px; border: 1px dashed var(--border-strong); border-radius: 12px; font-size: 12.5px; line-height: 1.55; color: var(--muted); background: #0c1216; }
.archive-groups { padding: 18px 18px 22px; display: grid; gap: 12px; }
@media (min-width: 720px) {
  .archive-hero { padding: 28px 28px 24px; }
  .archive-hero h2 { font-size: 30px; }
  .archive-groups { padding: 20px 24px 26px; }
}
.archive-group { margin: 0; padding: 13px 15px; border: 1px solid var(--border); border-radius: 12px; background: #0c1216; }
.archive-group > summary {
  display: flex; align-items: center; gap: 8px; cursor: pointer; list-style: none;
  font-size: .95rem; font-weight: 650; color: var(--text); padding: 0; user-select: none;
}
.archive-group > summary::-webkit-details-marker { display: none; }
.archive-group > summary::before {
  content: ""; flex: none; width: 6px; height: 6px;
  border-right: 1.5px solid var(--lime); border-bottom: 1.5px solid var(--lime); transform: rotate(-45deg);
}
.archive-group[open] > summary::before { transform: rotate(45deg); }
.archive-group[open] > summary { margin-bottom: 8px; }
.archive-group .status-count { font-size: .78rem; font-weight: 600; color: var(--muted); }
.archive-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 6px; }
.archive-item {
  display: flex; align-items: center; justify-content: space-between; gap: 12px;
  padding: 11px 12px; border-radius: 10px; background: #11181e;
  border: 1px solid #1e2831; color: var(--text); text-decoration: none;
}
.archive-item:hover { background: #151e26; border-color: var(--line2); text-decoration: none; }
.archive-item-main { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
.archive-item-title { font-size: .93rem; font-weight: 620; overflow-wrap: anywhere; color: #eef3f7; }
.archive-item-meta { font-size: .75rem; color: var(--faint); font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
.archive-item .badge { flex: none; }
.topbar-actions { display: flex; align-items: center; gap: 8px; flex: none; }
.archive-link .status-count { font-variant-numeric: tabular-nums; opacity: .85; }
.topbar-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.topbar-actions form { margin: 0; }
.arch-strip { display: flex; align-items: center; justify-content: space-between; gap: 12px 18px; flex-wrap: wrap; padding: 13px 16px; margin-bottom: 16px; background: var(--panel); border: 1px solid var(--line); border-radius: 14px; }
.arch-strip-main { display: flex; align-items: center; gap: 12px; min-width: 0; }
.arch-strip-icon { width: 34px; height: 34px; flex: none; border-radius: 9px; background: #151d26; border: 1px solid var(--line2); display: inline-flex; align-items: center; justify-content: center; color: var(--lime); }
.arch-strip-title { margin: 0; font-size: 13px; font-weight: 650; letter-spacing: -.005em; display: flex; align-items: center; gap: 8px; }
.arch-strip-count { font: 700 10.5px/1 ui-monospace, SFMono-Regular, Menlo, monospace; background: #1a222b; color: #b8c4cf; border-radius: 6px; padding: 4px 7px; }
.arch-strip-sub { margin: 3px 0 0; font-size: 11.5px; color: var(--faint); }
.arch-strip-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin: 0; }
.arch-strip .btn { padding: 8px 12px; font-size: 12px; }
.arch-menu { position: relative; }
.arch-menu summary { list-style: none; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; color: #93a1ae; padding: 8px 10px; border-radius: 8px; border: 1px solid transparent; }
.arch-menu summary::-webkit-details-marker { display: none; }
.arch-menu summary:hover { color: #fff; border-color: var(--line2); }
.arch-menu[open] summary { color: #fff; border-color: var(--line2); background: #0f1418; }
.arch-menu-panel { position: absolute; right: 0; top: calc(100% + 8px); z-index: 20; width: min(320px, 80vw); padding: 14px; background: #0f1418; border: 1px solid var(--line2); border-radius: 12px; box-shadow: 0 18px 40px -18px rgba(0,0,0,.8); }
.arch-menu-panel p { margin: 0 0 9px; font-size: 11px; color: var(--muted); line-height: 1.45; }
.arch-menu-panel .field-label { display: block; margin-bottom: 6px; font-size: 10px; letter-spacing: .1em; text-transform: uppercase; color: var(--faint); font-weight: 700; }
.arch-menu-panel select { width: 100%; background: #0d1216; border: 1px solid var(--line2); border-radius: 8px; color: var(--text); padding: 8px 10px; margin-bottom: 9px; }
.arch-menu-panel .btn { width: 100%; }
.task-acts { margin: 7px 0 0 2px; }
.act-link { font-size: 11px; color: var(--muted); background: none; border: 0; padding: 0; cursor: pointer; text-decoration: underline; text-underline-offset: 2px; }
.act-link:hover { color: #dbe3ea; }
.confirm-panel { border-color: #3d2f1c; background: #14110c; padding: 18px; margin-bottom: 16px; }
.confirm-panel h2 { margin: 0 0 6px; font-size: 16px; color: #ffe2bd; }
.confirm-panel p { margin: 0 0 12px; font-size: 12.5px; line-height: 1.55; color: #d9c9b4; }
.confirm-actions { display: flex; gap: 8px; flex-wrap: wrap; margin: 0; }
.archive-search { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: 16px; }
.archive-search input[type=search] { flex: 1; min-width: 200px; background: #0c1216; border: 1px solid var(--line2); border-radius: 8px; color: var(--text); padding: 9px 11px; }
CSS;

const LOGIN_CSS = <<<'CSS'
body.login-page {
  color-scheme: dark;
  min-height: 100vh;
  background-color: #0a0d10;
  background-image:
    radial-gradient(760px 520px at 50% -12%, rgba(200,245,96,.12) 0%, rgba(200,245,96,0) 62%),
    radial-gradient(560px 460px at 100% 100%, rgba(110,231,249,.06) 0%, rgba(110,231,249,0) 60%),
    linear-gradient(rgba(255,255,255,.022) 1px, transparent 1px),
    linear-gradient(90deg, rgba(255,255,255,.022) 1px, transparent 1px);
  background-size: auto, auto, 34px 34px, 34px 34px;
}
body.login-page .shell {
  max-width: none;
  min-height: 100vh;
  padding: 28px 18px;
  display: grid;
  place-items: center;
}
body.login-page .auth {
  width: 100%;
  max-width: 418px;
  margin: 0;
  padding: 0;
}
body.login-page .auth-brand {
  display: flex;
  align-items: center;
  gap: 13px;
  margin: 0 0 20px;
  padding: 0 4px;
}
body.login-page .auth-mark {
  position: relative;
  width: 42px;
  height: 42px;
  flex: 0 0 42px;
  border-radius: 12px;
  background: linear-gradient(145deg, #d6fa75 0%, #c8f560 45%, #9fdf3d 100%);
  box-shadow: 0 0 30px rgba(200,245,96,.28), inset 0 1px 0 rgba(255,255,255,.45);
}
body.login-page .auth-mark::before,
body.login-page .auth-mark::after {
  content: "";
  position: absolute;
  background: #0b0f0c;
  border-radius: 2px;
}
body.login-page .auth-mark::before { left: 12px; right: 12px; top: 50%; height: 2px; margin-top: -1px; }
body.login-page .auth-mark::after { top: 12px; bottom: 12px; left: 50%; width: 2px; margin-left: -1px; }
body.login-page .auth-kicker {
  margin: 0 0 3px;
  font: 700 10px/1 ui-monospace, SFMono-Regular, Menlo, monospace;
  letter-spacing: .16em;
  text-transform: uppercase;
  color: #c8f560;
}
body.login-page .auth-brand h1 {
  margin: 0;
  font-size: 25px;
  line-height: 1.05;
  letter-spacing: -.03em;
  font-weight: 650;
  color: #e7edf2;
}
body.login-page .panel {
  position: relative;
  overflow: hidden;
  padding: 26px 24px 24px;
  border-radius: 18px;
  border: 1px solid #26323d;
  background: linear-gradient(180deg, #121920 0%, #0d1216 100%);
  box-shadow: 0 28px 70px -30px rgba(0,0,0,.95), inset 0 1px 0 rgba(255,255,255,.035);
}
body.login-page .panel::before {
  content: "";
  position: absolute;
  left: 0; right: 0; top: 0;
  height: 2px;
  background: linear-gradient(90deg, rgba(200,245,96,0), rgba(200,245,96,.85) 35%, rgba(110,231,249,.55) 70%, rgba(200,245,96,0));
}
body.login-page .auth-title {
  margin: 0 0 7px;
  font: 700 10px/1 ui-monospace, SFMono-Regular, Menlo, monospace;
  letter-spacing: .14em;
  text-transform: uppercase;
  color: #8794a1;
}
body.login-page .auth-hint {
  margin: 0 0 20px;
  font-size: 13px;
  line-height: 1.55;
  color: #98a5b6;
}
body.login-page .error-text {
  margin: 0 0 14px;
  padding: 10px 12px;
  border: 1px solid #3a201c;
  border-radius: 10px;
  background: #1c1110;
  color: #ff9c8a;
  font-size: 12.5px;
  font-weight: 550;
}
body.login-page .login-form { gap: 16px; }
body.login-page .field { gap: 7px; }
body.login-page .field-label {
  font: 700 10px/1 ui-monospace, SFMono-Regular, Menlo, monospace;
  letter-spacing: .12em;
  text-transform: uppercase;
  color: #6f7d8a;
}
body.login-page input[type=password] {
  width: 100%;
  min-height: 47px;
  padding: 12px 14px;
  border: 1px solid #26323d;
  border-radius: 11px;
  background: #090d11;
  color: #f2f6f9;
  font: inherit;
  font-size: 15px;
  box-shadow: inset 0 1px 2px rgba(0,0,0,.45);
  transition: border-color .15s ease, box-shadow .15s ease;
}
body.login-page input[type=password]:focus {
  outline: none;
  border-color: #c8f560;
  box-shadow: 0 0 0 3px rgba(200,245,96,.13), inset 0 1px 2px rgba(0,0,0,.45);
}
body.login-page .login-form .btn {
  width: 100%;
  min-height: 46px;
  margin-top: 2px;
  padding: 12px 16px;
  border: 1px solid #c8f560;
  border-radius: 11px;
  background: linear-gradient(180deg, #d2f96d 0%, #c8f560 100%);
  color: #0b0f0c;
  font-size: 13px;
  font-weight: 750;
  letter-spacing: .01em;
  box-shadow: 0 12px 26px -14px rgba(200,245,96,.55);
  transition: transform .12s ease, filter .12s ease, box-shadow .12s ease;
}
body.login-page .login-form .btn:hover {
  filter: brightness(1.04);
  transform: translateY(-1px);
  box-shadow: 0 16px 30px -14px rgba(200,245,96,.65);
}
body.login-page .login-form .btn:active { transform: translateY(0); }
@media (max-width: 440px) {
  body.login-page .auth-brand { justify-content: center; text-align: left; }
  body.login-page .panel { padding: 22px 18px 20px; }
}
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
<?= $extraCss ?>
</style>
<?php else: ?>
<style>
:root{--bg:#0a0d10;--panel:#0f1418;--panel2:#141a20;--line:#1c242c;--line2:#26323d;--text:#e7edf2;--muted:#8794a1;--faint:#6f7d8a;--lime:#c8f560;--cyan:#6ee7f9;--orange:#ffb35c;--accent:#c8f560;--accent-soft:#182129}
*{box-sizing:border-box}
html{color-scheme:dark}
body{margin:0;background:var(--bg);color:var(--text);font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Inter,Roboto,Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased}
a{color:inherit}
button,input,select,textarea{font:inherit;color:inherit}
.shell{max-width:1400px;margin:0 auto;padding:0 24px 56px}
.topbar{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:16px 0;border-bottom:1px solid var(--line);margin-bottom:20px;flex-wrap:wrap}
.brand{display:flex;align-items:center;gap:11px}
.brand-mark{width:34px;height:34px;border-radius:9px;background:var(--lime);color:#0b0f0c;font:800 14px/34px inherit;text-align:center;box-shadow:0 0 18px rgba(200,245,96,.18)}
.brand-text h1{font-size:17px;font-weight:700;letter-spacing:-.01em;margin:0;line-height:1.1}
.brand-sub{font-size:10px;letter-spacing:.14em;text-transform:uppercase;color:var(--faint);margin:3px 0 0;font-weight:600}
.btn{font:600 12px/1 inherit;background:var(--lime);color:#0b0f0c;border:1px solid var(--lime);border-radius:8px;padding:10px 14px;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:6px}
.btn:hover{filter:brightness(1.04)}
.btn-ghost{background:#0f1418;color:#b9c5cf;border-color:var(--line2)}
.btn-ghost:hover{border-color:#3b4c5b;color:#fff}
.panel{background:var(--panel);border:1px solid var(--line);border-radius:14px;padding:18px}
.saved-note{font-size:12px;color:var(--lime);background:#121a10;border:1px solid #2a3a1d;border-radius:9px;padding:9px 12px;margin:0 0 14px}
.error-text{font-size:12px;color:#ff9c8a;background:#1c1110;border:1px solid #3a201c;border-radius:8px;padding:9px 12px;margin:0 0 10px}
.error-box{font-size:13px;color:#ff9c8a}
.stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:16px}
.stat-card{background:var(--panel);border:1px solid var(--line);border-radius:12px;padding:14px 17px}
.stat-card small{display:block;font-size:10px;letter-spacing:.13em;text-transform:uppercase;color:var(--faint);font-weight:700;margin-bottom:7px}
.stat-card strong{font-size:26px;font-weight:600;letter-spacing:-.03em;line-height:1;font-variant-numeric:tabular-nums}
.stat-card.warn strong{color:var(--orange)}.stat-card.cy strong{color:var(--cyan)}.stat-card.ok strong{color:var(--lime)}
.queue-panel{background:#14110c;border-color:#3d2f1c;margin-bottom:16px}
.queue-title{font-size:15px;font-weight:600;margin:0 0 4px;display:flex;align-items:center;gap:8px;letter-spacing:-.01em}
.status-count{font:600 10px/1 ui-monospace,SFMono-Regular,Menlo,monospace;background:#1a222b;color:#b8c4cf;border-radius:6px;padding:4px 7px}
.queue-panel .status-count{background:#3a2a17;color:var(--orange)}
.queue-empty{font-size:12.5px;color:var(--muted);margin:8px 0 0}
.queue-list{display:grid;gap:10px;margin-top:12px}
.queue-item{background:#1b1610;border:1px solid #382b1a;border-radius:10px;padding:14px}
.queue-head{display:flex;flex-wrap:wrap;align-items:baseline;gap:8px 12px;margin-bottom:9px}
.queue-task{font-size:13.5px;font-weight:600;color:#ffe2bd;text-decoration:none}
.queue-task:hover{text-decoration:underline}
.queue-meta{font-size:11px;color:#a98d6d}
.queue-question{margin:0 0 11px;padding:0 0 0 12px;border-left:2px solid #5a3f1f;font-size:12.5px;line-height:1.55;color:#e7d4bb;white-space:pre-wrap}
.queue-form{display:grid;gap:7px}
.field-label{display:block;font-size:10px;letter-spacing:.1em;text-transform:uppercase;color:var(--faint);font-weight:700}
textarea,input[type=text],input[type=password],select{width:100%;background:#0d0b08;border:1px solid #3a2e1e;border-radius:8px;color:#efe7da;padding:9px 11px;outline:none}
textarea:focus,input:focus,select:focus{border-color:#7a5a2f;box-shadow:0 0 0 3px rgba(255,179,92,.1)}
.queue-form textarea{min-height:64px;resize:vertical}
.queue-form .btn{background:var(--orange);border-color:var(--orange);color:#1b1206;justify-self:start}
.toolbar{background:transparent;border:0;padding:0;margin-bottom:16px}
.project-bar{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:12px}
.project-bar .lab{font-size:10px;letter-spacing:.13em;text-transform:uppercase;color:var(--faint);font-weight:700;margin-right:2px}
.proj{display:inline-flex;align-items:center;gap:7px;font-size:12px;font-weight:600;padding:8px 12px;border-radius:9px;background:var(--panel);border:1px solid var(--line);color:#93a1ae;text-decoration:none}
.proj:hover{border-color:#33424f;color:#e7edf2}
.proj.on{background:#182129;border-color:#2c3a47;color:#fff}
.project-bar .sp{flex:1}
.summary{font-size:11px;color:var(--faint);margin:0}
.status-tabs{display:flex;gap:6px;flex-wrap:wrap}
.status-tab{display:inline-flex;align-items:center;gap:7px;font-size:12px;padding:8px 12px;border-radius:9px;border:1px solid transparent;color:var(--muted);text-decoration:none}
.status-tab:hover{color:#fff;background:#11171c}
.status-tab.active{background:#151b21;border-color:#252f3a;color:#fff}
.status-tab.active .status-count{background:var(--lime);color:#0b0f0c}
.empty{font-size:13px;color:var(--muted);border:1px dashed var(--line2);border-radius:12px;padding:22px;margin:0}
.empty strong{display:block;color:#dbe3ea;font-size:14px;margin-bottom:4px}
.workspace{display:grid;grid-template-columns:370px minmax(0,1fr);gap:16px;align-items:start}
.conv-panel{padding:12px;max-height:none}
.panel-title{font-size:10px;letter-spacing:.14em;text-transform:uppercase;color:var(--faint);margin:4px 6px 10px;font-weight:700}
.conv-list{list-style:none;margin:0;padding:0;display:grid;gap:6px}
.conv{display:flex;gap:10px;padding:12px;border-radius:10px;border:1px solid transparent;text-decoration:none;background:#0d1216}
.conv:hover{border-color:#27333e;background:#11181e}
.conv.unread{border-color:#2a3a1d}
.conv-avatar{width:32px;height:32px;flex:0 0 32px;border-radius:8px;background:#22303c;color:var(--lime);display:inline-flex;align-items:center;justify-content:center;font-size:12px;font-weight:700}
.conv.tone-1 .conv-avatar{background:#2b2438;color:#c7a6ff}.conv.tone-2 .conv-avatar{background:#12302c;color:#6ee7f9}.conv.tone-3 .conv-avatar{background:#33261a;color:#ffb35c}
.conv-main{min-width:0;flex:1;display:grid;gap:4px;overflow:hidden}
.conv-top{display:flex;justify-content:space-between;gap:10px;align-items:baseline;min-width:0}
.conv-title{font-size:13px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:#eef3f7;flex:1;min-width:0}
.conv-time{font-size:10px;color:var(--faint);white-space:nowrap;font-variant-numeric:tabular-nums;flex:0 0 auto;margin-left:auto}
.conv-preview{font-size:11.5px;color:#8a98a5;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;line-height:1.45}
.conv-meta{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:2px}
.badge{font:700 9.5px/1 inherit;letter-spacing:.06em;text-transform:uppercase;padding:4px 7px;border-radius:5px;background:#1a222b;color:#a9b6c2;white-space:nowrap}
.badge.st-open{background:#1a222b;color:#a9b6c2}
.badge.st-in_progress{background:#10262c;color:var(--cyan)}
.badge.st-waiting{background:#2e2011;color:var(--orange)}
.badge.st-done{background:#1b2811;color:var(--lime)}
.badge.st-failed{background:#331613;color:#ff8f7a}
.badge.st-cancelled{background:#1a1d20;color:#6f7d8a}
.stuck-tag{font:600 9.5px/1 inherit;color:#ffb35c;background:#2e2011;border-radius:5px;padding:4px 7px;text-transform:uppercase;letter-spacing:.05em}
.conv-project,.conv-new{font-size:9.5px;letter-spacing:.06em;text-transform:uppercase;color:#7f8d9a;background:#18212a;border-radius:5px;padding:4px 6px;font-weight:600}
.conv-new{background:var(--lime);color:#0b0f0c}
.threads{min-width:0}
.back-link{display:none;font-size:12px;color:var(--muted);text-decoration:none;margin-bottom:10px}
.thread{display:none;background:var(--panel);border:1px solid var(--line);border-radius:14px;margin-bottom:14px;overflow:hidden}
.thread:target{display:block}
body:not(:has(.thread:target)) .thread:first-of-type{display:block}
.thread-head{padding:18px 20px 14px;border-bottom:1px solid var(--line)}
.thread-title-row{display:flex;align-items:center;gap:9px;flex-wrap:wrap}
.task-id{font:600 10px/1 ui-monospace,SFMono-Regular,Menlo,monospace;color:var(--lime);background:#141c12;border:1px solid #28361e;padding:4px 7px;border-radius:5px}
.thread-title-row h2{font-size:17px;font-weight:600;letter-spacing:-.01em;margin:0;flex:1;min-width:180px}
.thread-meta{display:flex;flex-wrap:wrap;gap:5px 14px;font-size:11px;color:var(--faint);margin:9px 0 0}
.reply-hint{font-size:11.5px;color:#8a98a5;margin:10px 0 0}
.reply-hint.is-closed{color:#8f9ba6}
.thread-body{padding:18px 20px 22px;display:grid;gap:12px}
.result{background:#121a10;border:1px solid #2a3a1d;border-radius:10px;padding:12px 14px}
.result-label{display:block;font-size:10px;letter-spacing:.1em;text-transform:uppercase;color:var(--lime);font-weight:700;margin-bottom:5px}
.result .prose{margin:0;font-size:12.5px;line-height:1.55;color:#dbe6d2;white-space:pre-wrap}
.fold{border:1px solid var(--line);border-radius:10px;padding:10px 13px;background:#0c1115}
.fold summary{cursor:pointer;font-size:11.5px;font-weight:600;color:#a9b6c2}
.fold-body{margin-top:9px;font-size:12.5px;line-height:1.55;color:#9eacb7;white-space:pre-wrap}
.chat{list-style:none;margin:0;padding:0;display:grid;gap:10px}
/* Message delete controls (overview only) */
.btn-danger-ghost{background:transparent;color:#ff9c8a;border-color:var(--line2)}
.btn-danger-ghost:hover{background:#1c1110;border-color:#3a201c;filter:none}
.chat-delete{font-size:10px;color:var(--faint)}
.chat-delete>summary{display:inline-flex;padding:2px 6px;border-radius:6px;cursor:pointer;list-style:none;user-select:none}
.chat-delete>summary::-webkit-details-marker{display:none}
.chat-delete>summary:hover{color:#ff9c8a}
.chat-delete-form{display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin-top:4px;padding:7px 9px;border-radius:10px;background:#0f1418;border:1px solid var(--line2)}
.chat-delete-confirm{margin:0;font-size:11px;font-weight:600;color:var(--text)}
.chat-deleted{display:flex;justify-content:center;margin:8px 0;list-style:none}
.chat-deleted-note{display:inline-flex;padding:3px 12px;border-radius:999px;font-size:11px;font-style:italic;color:var(--faint);background:#0d1216;border:1px dashed var(--line2)}
.chat-system{display:flex;justify-content:center}
.chat-system-text{font-size:10.5px;color:#71808d;background:#0d1216;border:1px solid #1a222a;border-radius:999px;padding:5px 10px;display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap}
.chat-system-text strong{color:#94a2ae;font-weight:600}
.chat-system-time{color:#5e6c78}
.chat-turn{display:flex;gap:8px;align-items:flex-end}
.chat-turn.right{flex-direction:row-reverse}
.chat-avatar{width:26px;height:26px;flex:0 0 26px;border-radius:7px;background:#22303c;color:var(--lime);display:inline-flex;align-items:center;justify-content:center;font-size:10px;font-weight:700}
.chat-turn.tone-1 .chat-avatar{background:#2b2438;color:#c7a6ff}.chat-turn.tone-2 .chat-avatar{background:#12302c;color:#6ee7f9}.chat-turn.tone-3 .chat-avatar{background:#33261a;color:#ffb35c}
.chat-stack{display:flex;flex-direction:column;align-items:flex-start;max-width:84%;min-width:0}
.chat-turn.right .chat-stack{align-items:flex-end}
.chat-meta{display:flex;gap:7px;align-items:center;flex-wrap:wrap;margin-bottom:4px;font-size:10px;color:var(--faint);padding:0 2px}
.chat-name{font-weight:700;color:#aab7c3}
.chat-tag{font-size:9px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;border-radius:4px;padding:2px 5px}
.chat-tag-q{background:#2e2011;color:var(--orange)}.chat-tag-ok{background:#1b2811;color:var(--lime)}.chat-tag-a{background:#10262c;color:var(--cyan)}
.chat-latest{color:var(--lime);font-weight:600}
.chat-bubble{background:#141b21;border:1px solid #202b35;border-radius:12px;padding:10px 13px;min-width:60px}
.chat-turn.right .chat-bubble{background:#18241a;border-color:#2b3e23}
.chat-text{margin:0;font-size:13px;line-height:1.55;color:#e3eaf0;white-space:pre-wrap;overflow-wrap:anywhere}
.chat-text code{font:12px/1.4 ui-monospace,SFMono-Regular,Menlo,monospace;background:#0b1014;border-radius:4px;padding:1px 4px;color:#c8f560}
.chat-text a{color:#8fdcf2}
.chat-quote{border-left:2px solid #3a4a58;padding:2px 0 2px 9px;margin-bottom:8px;display:grid;gap:2px}
.chat-quote-label{font-size:9.5px;letter-spacing:.08em;text-transform:uppercase;color:var(--faint);font-weight:700}
.chat-quote-text{font-size:11.5px;color:#93a1ae;line-height:1.45}
.auth{max-width:390px;margin:11vh auto 0;padding:0 16px}
.auth-brand{display:flex;align-items:center;gap:11px;margin-bottom:18px}
.auth-brand .brand-mark{width:38px;height:38px;font-size:15px;line-height:38px}
.auth-brand h1{font-size:20px;font-weight:700;margin:0}
.auth-title{font-size:17px;font-weight:600;margin:0 0 6px}
.auth-hint{font-size:12.5px;color:var(--muted);margin:0 0 16px;line-height:1.55}
.login-form{display:grid;gap:12px}
.login-form .btn{width:100%;margin-top:2px}
.login-form input[type=password]{background:#0b1014;border-color:var(--line2);color:#fff;padding:11px 12px}
@media(max-width:960px){.workspace{grid-template-columns:1fr}.stats{grid-template-columns:repeat(2,1fr)}.thread{display:block;margin-bottom:16px}.back-link{display:none}}
@media(max-width:640px){.shell{padding:0 14px 40px}.topbar{padding:13px 0}.stats{grid-template-columns:repeat(2,1fr);gap:8px}.stat-card{padding:12px 13px}.stat-card strong{font-size:22px}.thread-head,.thread-body{padding:14px}.chat-stack{max-width:90%}}
<?= $extraCss ?>
.topbar-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.topbar-actions form { margin: 0; }
.arch-strip { display: flex; align-items: center; justify-content: space-between; gap: 12px 18px; flex-wrap: wrap; padding: 13px 16px; margin-bottom: 16px; background: var(--panel); border: 1px solid var(--line); border-radius: 14px; }
.arch-strip-main { display: flex; align-items: center; gap: 12px; min-width: 0; }
.arch-strip-icon { width: 34px; height: 34px; flex: none; border-radius: 9px; background: #151d26; border: 1px solid var(--line2); display: inline-flex; align-items: center; justify-content: center; color: var(--lime); }
.arch-strip-title { margin: 0; font-size: 13px; font-weight: 650; letter-spacing: -.005em; display: flex; align-items: center; gap: 8px; }
.arch-strip-count { font: 700 10.5px/1 ui-monospace, SFMono-Regular, Menlo, monospace; background: #1a222b; color: #b8c4cf; border-radius: 6px; padding: 4px 7px; }
.arch-strip-sub { margin: 3px 0 0; font-size: 11.5px; color: var(--faint); }
.arch-strip-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin: 0; }
.arch-strip .btn { padding: 8px 12px; font-size: 12px; }
.arch-menu { position: relative; }
.arch-menu summary { list-style: none; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; color: #93a1ae; padding: 8px 10px; border-radius: 8px; border: 1px solid transparent; }
.arch-menu summary::-webkit-details-marker { display: none; }
.arch-menu summary:hover { color: #fff; border-color: var(--line2); }
.arch-menu[open] summary { color: #fff; border-color: var(--line2); background: #0f1418; }
.arch-menu-panel { position: absolute; right: 0; top: calc(100% + 8px); z-index: 20; width: min(320px, 80vw); padding: 14px; background: #0f1418; border: 1px solid var(--line2); border-radius: 12px; box-shadow: 0 18px 40px -18px rgba(0,0,0,.8); }
.arch-menu-panel p { margin: 0 0 9px; font-size: 11px; color: var(--muted); line-height: 1.45; }
.arch-menu-panel .field-label { display: block; margin-bottom: 6px; font-size: 10px; letter-spacing: .1em; text-transform: uppercase; color: var(--faint); font-weight: 700; }
.arch-menu-panel select { width: 100%; background: #0d1216; border: 1px solid var(--line2); border-radius: 8px; color: var(--text); padding: 8px 10px; margin-bottom: 9px; }
.arch-menu-panel .btn { width: 100%; }
.task-acts { margin: 7px 0 0 2px; }
.act-link { font-size: 11px; color: var(--muted); background: none; border: 0; padding: 0; cursor: pointer; text-decoration: underline; text-underline-offset: 2px; }
.act-link:hover { color: #dbe3ea; }
.confirm-panel { border-color: #3d2f1c; background: #14110c; padding: 18px; margin-bottom: 16px; }
.confirm-panel h2 { margin: 0 0 6px; font-size: 16px; color: #ffe2bd; }
.confirm-panel p { margin: 0 0 12px; font-size: 12.5px; line-height: 1.55; color: #d9c9b4; }
.confirm-actions { display: flex; gap: 8px; flex-wrap: wrap; margin: 0; }
.archive-search { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: 16px; }
.archive-search input[type=search] { flex: 1; min-width: 200px; background: #0c1216; border: 1px solid var(--line2); border-radius: 8px; color: var(--text); padding: 9px 11px; }
/* File attachments */
.attachment-section{display:grid;gap:10px;margin:0}
.attachment-heading{font-size:10px;letter-spacing:.1em;text-transform:uppercase;color:var(--faint);font-weight:700;margin:0}
.attachment-list{list-style:none;margin:0;padding:0;display:grid;gap:8px}
.attachment-item{display:grid;grid-template-columns:auto minmax(0,1fr) auto;gap:12px;align-items:center;padding:12px;border:1px solid var(--line);border-radius:12px;background:#0c1115;transition:border-color .15s ease,background .15s ease}
.attachment-item:hover{border-color:#2b3742;background:#0d1419}
.attachment-preview{display:block;flex:0 0 auto;max-width:100%;border-radius:10px;overflow:hidden}
.attachment-thumb{display:block;width:64px;height:52px;border-radius:10px;border:1px solid var(--line2);background:#0b1014;object-fit:contain}
.attachment-icon{display:inline-flex;align-items:center;justify-content:center;width:44px;height:44px;border-radius:11px;border:1px solid #26323d;background:#121a21;color:#9fb0bf}
.attachment-icon svg{width:22px;height:22px;display:block}
.attachment-icon.kind-image{background:#12201a;border-color:#263a2b;color:#9fe08a}
.attachment-icon.kind-doc{background:#141d29;border-color:#27364a;color:#8fc4f5}
.attachment-icon.kind-sheet{background:#11231f;border-color:#22423a;color:#7ee0c0}
.attachment-icon.kind-slides{background:#241a14;border-color:#47301f;color:#ffb37a}
.attachment-icon.kind-code{background:#1d1a2a;border-color:#38305a;color:#c3a6ff}
.attachment-icon.kind-video{background:#221722;border-color:#452e45;color:#f0a4e8}
.attachment-icon.kind-audio{background:#1b1e2c;border-color:#333a5e;color:#9bb4ff}
.attachment-icon.kind-archive{background:#22201a;border-color:#423b27;color:#e6cf8a}
.attachment-main{display:grid;gap:4px;min-width:0}
.attachment-title-row{display:flex;align-items:center;gap:7px;flex-wrap:wrap;min-width:0}
.attachment-name{font-size:13px;font-weight:600;color:#eef3f7;overflow-wrap:anywhere;line-height:1.35}
.attachment-type{font-size:9.5px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#a9b6c2;background:#18212a;border-radius:5px;padding:3px 6px;white-space:nowrap}
.attachment-meta{display:flex;flex-wrap:wrap;align-items:center;gap:3px 7px;font-size:11px;color:var(--faint);overflow-wrap:anywhere;font-variant-numeric:tabular-nums}
.attachment-meta .sep{opacity:.55}
.attachment-actions{display:flex;flex-wrap:wrap;gap:6px;align-items:center;justify-content:flex-end}
.attachment-actions .btn{min-height:0;padding:8px 11px;font-size:11.5px;white-space:nowrap}
.attachment-upload{font-size:11px;color:var(--muted)}
.attachment-upload>summary{cursor:pointer;font-weight:600;color:#a9b6c2;width:max-content;list-style:none;display:inline-flex;align-items:center;gap:5px}
.attachment-upload>summary::-webkit-details-marker{display:none}
.attachment-upload>summary:hover{color:#e7edf2}
.attachment-upload-form{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-top:8px;padding:9px 10px;border:1px solid var(--line);border-radius:10px;background:#0c1115}
.attachment-upload-form input[type=file]{font-size:11px;color:#b9c5cf;max-width:100%}
.attachment-upload-hint{font-size:10px;color:var(--faint);flex-basis:100%;margin:0}
.attachment-upload-error{font-size:10px;color:#ff8f8f;flex-basis:100%;margin:0}
.attachment-delete{font-size:10px;color:var(--faint);margin:0}
.attachment-delete>summary{display:inline-flex;align-items:center;padding:8px 9px;border-radius:8px;cursor:pointer;list-style:none;border:1px solid transparent}
.attachment-delete>summary::-webkit-details-marker{display:none}
.attachment-delete>summary:hover{color:#ff9c8a;border-color:#3a201c;background:#1c1110}
.attachment-delete-form{display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin-top:4px;padding:8px 10px;border-radius:10px;background:#0f1418;border:1px solid var(--line2)}
.attachment-delete-confirm{margin:0;font-size:11px;font-weight:600;color:var(--text)}
.chat-attachments{display:grid;gap:6px;margin-top:8px;max-width:100%}
/* Direct replies and message actions */
.chat-actions{display:flex;flex-wrap:wrap;align-items:flex-start;gap:6px;margin-top:8px;padding:0 2px;max-width:100%}
.chat-turn.right .chat-actions{justify-content:flex-end}
.chat-actions>details{margin:0;max-width:100%}
.chat-actions>details>summary{cursor:pointer;list-style:none;display:inline-flex;align-items:center;gap:6px;min-height:31px;padding:6px 11px;border-radius:999px;border:1px solid var(--line2);background:#101820;color:#b9c5cf;font-size:11.5px;font-weight:600;line-height:1.2;user-select:none}
.chat-actions>details>summary::-webkit-details-marker{display:none}
.chat-actions>details>summary:hover{color:#fff;border-color:#3b4c5b;background:#131c24}
.chat-actions>details>summary:focus-visible{outline:2px solid var(--lime);outline-offset:2px}
.chat-reply>summary::before{content:"↩";font-size:13px;line-height:1;font-weight:700}
.chat-reply[open]>summary{color:#0b0f0c;background:var(--lime);border-color:var(--lime)}
.chat-reply[open]{flex:1 1 100%;width:min(100%,520px);max-width:520px}
.chat-turn.right .chat-reply[open]{margin-left:auto}
.chat-reply-form{display:grid;gap:8px;margin-top:8px;padding:11px;border:1px solid var(--line2);border-radius:12px;background:#0c1115;width:100%;max-width:100%}
.chat-reply-form textarea{min-height:68px;resize:vertical;background:#0b1014;border-color:var(--line2);color:var(--text);width:100%}
.chat-reply-row{display:flex;flex-wrap:wrap;align-items:flex-end;gap:8px}
.chat-reply-file{display:grid;gap:3px;font-size:10.5px;color:#a9b6c2;min-width:0;flex:1 1 190px}
.chat-reply-file input[type=file]{font-size:11px;color:#b9c5cf;max-width:100%}
.chat-reply-form .btn{min-height:0;padding:8px 13px;font-size:12px}
.chat-delete>summary:hover{color:#ff9c8a;border-color:#3a201c;background:#1c1110}
.chat-actions .attachment-upload-form{flex-basis:100%;width:min(100%,520px)}
.chat-actions .attachment-delete[open]{flex:1 1 100%}
.chat-actions .attachment-delete-form{flex-basis:100%;width:min(100%,420px)}
.chat-turn.right .chat-actions .attachment-upload-form,.chat-turn.right .chat-actions .attachment-delete-form{margin-left:auto}
.chat-replies-item{list-style:none;margin-top:-3px}
.chat-replies{list-style:none;margin:0 0 0 20px;padding:0 0 0 12px;border-left:2px solid #22303c;display:grid;gap:10px;min-width:0}
@media(max-width:640px){.chat-replies{margin-left:8px;padding-left:9px}.chat-actions{gap:6px}.chat-actions>details>summary{min-height:34px;padding:7px 12px}.chat-reply[open]{max-width:100%}.chat-reply-form{padding:9px}.attachment-item{grid-template-columns:auto minmax(0,1fr);align-items:start;padding:11px;gap:10px}.attachment-thumb{width:56px;height:48px}.attachment-icon{width:40px;height:40px;border-radius:10px}.attachment-actions{grid-column:1 / -1;justify-content:flex-start;padding-top:2px}.attachment-actions .btn{flex:1 1 auto;text-align:center}.attachment-delete{flex:0 0 auto}}
</style>
<?php endif; ?>
</head>
<body<?= $bodyClass !== '' ? ' class="' . e($bodyClass) . '"' : '' ?>>
<?php
}

$enabled = is_string($config['view_password_hash'] ?? null) && $config['view_password_hash'] !== '';
if (!$enabled) {
    http_response_code(503);
    page_head('Anmeldung', LOGIN_CSS, true, 'login-page');
    ?>
<main class="shell">
<div class="auth">
<div class="auth-brand">
<span class="auth-mark" aria-hidden="true"></span>
<div><p class="auth-kicker">Willkommen</p><h1>Anmeldung</h1></div>
</div>
<div class="panel">
<h2 class="auth-title">Zugang</h2>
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
$archiveError = '';
$deleteError = '';
$attachmentError = '';
$replyError = '';
$replyErrorTarget = 0;
$replyDraft = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string)($_GET['action'] ?? '') === 'upload_attachment_raw') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $rawRespond = static function (int $code, array $payload): never {
        http_response_code($code);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    };
    if (!$loggedIn) {
        $rawRespond(403, ['ok' => false, 'error' => 'Bitte zuerst anmelden.']);
    }
    $csrfRaw = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($csrfRaw === '' || !hash_equals((string)$_SESSION['csrf'], $csrfRaw)) {
        $rawRespond(400, ['ok' => false, 'error' => 'Ungültige Anfrage. Bitte die Seite neu laden.']);
    }
    $taskId = isset($_GET['task_id']) && ctype_digit((string)$_GET['task_id']) ? (int)$_GET['task_id'] : 0;
    $messageId = isset($_GET['message_id']) && ctype_digit((string)$_GET['message_id']) ? (int)$_GET['message_id'] : 0;
    $filename = isset($_GET['filename']) && is_string($_GET['filename']) ? (string)$_GET['filename'] : '';
    if ($taskId <= 0 || $filename === '') {
        $rawRespond(400, ['ok' => false, 'error' => 'Ungültige Anfrage.']);
    }
    $maxBytes = defined('ATTACHMENT_MAX_BYTES') ? ATTACHMENT_MAX_BYTES : 10485760;
    $declared = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
    if ($declared > $maxBytes) {
        $rawRespond(413, ['ok' => false, 'error' => 'Die Datei ist zu groß (maximal 10 MB).']);
    }
    $tmp = tempnam(sys_get_temp_dir(), 'att_');
    if ($tmp === false) {
        $rawRespond(500, ['ok' => false, 'error' => 'Die Datei konnte nicht hochgeladen werden.']);
    }
    $in = fopen('php://input', 'rb');
    $out = fopen($tmp, 'wb');
    if ($in === false || $out === false) {
        if (is_resource($in)) { fclose($in); }
        if (is_resource($out)) { fclose($out); }
        @unlink($tmp);
        $rawRespond(500, ['ok' => false, 'error' => 'Die Datei konnte nicht hochgeladen werden.']);
    }
    $total = 0;
    $tooBig = false;
    while (!feof($in)) {
        $chunk = fread($in, 8192);
        if ($chunk === false) {
            break;
        }
        $total += strlen($chunk);
        if ($total > $maxBytes) {
            $tooBig = true;
            break;
        }
        fwrite($out, $chunk);
    }
    fclose($in);
    fclose($out);
    if ($tooBig) {
        @unlink($tmp);
        $rawRespond(413, ['ok' => false, 'error' => 'Die Datei ist zu groß (maximal 10 MB).']);
    }
    if ($total <= 0) {
        @unlink($tmp);
        $rawRespond(400, ['ok' => false, 'error' => 'Bitte eine Datei wählen.']);
    }
    try {
        $pdoAtt = db($config);
        attachment_check_target($pdoAtt, $taskId, $messageId > 0 ? $messageId : null);
        $row = attachment_store_file($pdoAtt, $taskId, $messageId > 0 ? $messageId : null, $tmp, $filename, 'Dev', false);
        @unlink($tmp);
        $rawRespond(200, ['ok' => true, 'redirect' => 'uebersicht.php?attached=' . (int)$row['id'] . '&open=' . $taskId . '#task-' . $taskId]);
    } catch (ToolError $ex) {
        @unlink($tmp);
        $msg = $ex->getMessage();
        if (str_contains($msg, 'too large')) {
            $rawRespond(413, ['ok' => false, 'error' => 'Die Datei ist zu groß (maximal 10 MB).']);
        } elseif (str_contains($msg, 'type not allowed')) {
            $rawRespond(400, ['ok' => false, 'error' => 'Dateityp nicht erlaubt. Erlaubt: ' . attachment_allowed_list() . '.']);
        } elseif (str_contains($msg, 'does not match') || str_contains($msg, 'Invalid image')) {
            $rawRespond(400, ['ok' => false, 'error' => 'Der Dateiinhalt passt nicht zum Dateityp.']);
        } elseif (str_contains($msg, 'Unknown task') || str_contains($msg, 'Unknown message')) {
            $rawRespond(404, ['ok' => false, 'error' => 'Aufgabe oder Nachricht wurde nicht gefunden.']);
        } else {
            $rawRespond(400, ['ok' => false, 'error' => 'Anhang konnte nicht gespeichert werden.']);
        }
    } catch (Throwable $ex) {
        @unlink($tmp);
        error_log('agent-board: uebersicht raw upload attachment error: ' . $ex->getMessage());
        $rawRespond(500, ['ok' => false, 'error' => 'Anhang konnte nicht gespeichert werden.']);
    }
}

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
    } elseif ($action === 'reply_message') {
        if (!$loggedIn) {
            http_response_code(403);
            $loginError = 'Bitte zuerst anmelden.';
        } else {
            $taskId = isset($_POST['task_id']) && ctype_digit((string)$_POST['task_id']) ? (int)$_POST['task_id'] : 0;
            $replyTo = isset($_POST['reply_to']) && ctype_digit((string)$_POST['reply_to']) ? (int)$_POST['reply_to'] : 0;
            $text = is_string($_POST['text'] ?? null) ? trim((string)$_POST['text']) : '';
            $file = $_FILES['attachment'] ?? null;
            $hasFile = is_array($file) && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            $replyErrorTarget = $replyTo;
            $replyDraft = $text;
            if ($taskId <= 0 || $replyTo <= 0) {
                http_response_code(400);
                $replyError = 'Ungültige Anfrage.';
            } elseif ($text === '') {
                http_response_code(400);
                $replyError = 'Bitte eine Antwort eingeben.';
            } elseif (mcp_strlen($text) > (int)($config['max_text_length'] ?? 20000)) {
                http_response_code(400);
                $replyError = 'Die Antwort ist zu lang.';
            } else {
                $fileOk = true;
                if ($hasFile) {
                    if ((int)$file['error'] !== UPLOAD_ERR_OK) {
                        http_response_code(400);
                        $fileOk = false;
                        $replyError = in_array((int)$file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                            ? 'Die Datei ist zu groß (maximal 10 MB).'
                            : 'Die Datei konnte nicht hochgeladen werden.';
                    } elseif (!is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
                        http_response_code(400);
                        $fileOk = false;
                        $replyError = 'Die Datei konnte nicht hochgeladen werden.';
                    } else {
                        try {
                            $fileSize = (int)filesize((string)$file['tmp_name']);
                            attachment_validate_file((string)$file['tmp_name'], (string)($file['name'] ?? 'datei'), $fileSize);
                        } catch (ToolError $ex) {
                            http_response_code(400);
                            $fileOk = false;
                            $msg = $ex->getMessage();
                            if (str_contains($msg, 'too large')) {
                                $replyError = 'Die Datei ist zu groß (maximal 10 MB).';
                            } elseif (str_contains($msg, 'type not allowed')) {
                                $replyError = 'Dateityp nicht erlaubt. Erlaubt: ' . attachment_allowed_list() . '.';
                            } elseif (str_contains($msg, 'does not match') || str_contains($msg, 'Invalid image')) {
                                $replyError = 'Der Dateiinhalt passt nicht zum Dateityp.';
                            } else {
                                $replyError = 'Die Datei konnte nicht hochgeladen werden.';
                            }
                        } catch (Throwable $ex) {
                            http_response_code(400);
                            $fileOk = false;
                            $replyError = 'Die Datei konnte nicht hochgeladen werden.';
                        }
                    }
                }
                if ($fileOk) {
                    $pdoReply = null;
                    $storedAttachment = null;
                    try {
                        $pdoReply = db($config);
                        $pdoReply->beginTransaction();
                        $task = load_task($pdoReply, $taskId);
                        if ($task === null) {
                            throw new ToolError("Unknown task: {$taskId}");
                        }
                        $stTarget = $pdoReply->prepare('SELECT id, is_system, deleted_at FROM messages WHERE id = ? AND task_id = ?');
                        $stTarget->execute([$replyTo, $taskId]);
                        $target = $stTarget->fetch();
                        if (!$target || $target['deleted_at'] !== null || (int)$target['is_system'] === 1) {
                            throw new ToolError("Unknown message for task {$taskId}: {$replyTo}");
                        }
                        // Normal message from the overview: sender is Dev.
                        $pdoReply->prepare('INSERT INTO messages (task_id, agent, text, is_question, reply_to, is_system) VALUES (?, ?, ?, 0, ?, 0)')
                            ->execute([$taskId, 'Dev', $text, $replyTo]);
                        $newMessageId = (int)$pdoReply->lastInsertId();
                        if ($hasFile) {
                            attachment_check_target($pdoReply, $taskId, $newMessageId);
                            $storedAttachment = attachment_store_file($pdoReply, $taskId, $newMessageId, (string)$file['tmp_name'], (string)($file['name'] ?? 'datei'), 'Dev', true);
                        }
                        // Same status behavior as add_message without claim_id.
                        if (in_array((string)$task['status'], ['done', 'failed', 'cancelled'], true)) {
                            $pdoReply->prepare("UPDATE tasks SET status = 'open', claim_id = NULL, claim_token = NULL, lease_until = NULL, waiting_since = NULL, waiting_for = NULL, waiting_by = NULL, archived_at = NULL, attempts = 0 WHERE id = ?")
                                ->execute([$taskId]);
                        } elseif ((string)$task['status'] === 'waiting') {
                            $maxAttempts = (int)$config['max_attempts'];
                            if ((int)$task['attempts'] >= $maxAttempts) {
                                $reason = "Question answered, but the task already used all attempts ({$maxAttempts} of {$maxAttempts}). It cannot be claimed again; create a new task instead.";
                                $pdoReply->prepare("UPDATE tasks SET status = 'failed', result = ?, claim_id = NULL, claim_token = NULL, lease_until = NULL, waiting_since = NULL, waiting_for = NULL, waiting_by = NULL WHERE id = ?")
                                    ->execute([$reason, $taskId]);
                                add_system_message($pdoReply, $taskId, 'Dev', 'fehlgeschlagen');
                            } else {
                                $pdoReply->prepare("UPDATE tasks SET status = 'open', claim_id = NULL, claim_token = NULL, lease_until = NULL, waiting_since = NULL, waiting_for = NULL, waiting_by = NULL WHERE id = ?")
                                    ->execute([$taskId]);
                                add_system_message($pdoReply, $taskId, 'Dev', 'Antwort erhalten');
                            }
                        }
                        $pdoReply->commit();
                        header('Location: uebersicht.php?replied=' . $newMessageId . '&open=' . $taskId . '#task-' . $taskId, true, 303);
                        exit;
                    } catch (ToolError $ex) {
                        if ($pdoReply instanceof PDO && $pdoReply->inTransaction()) {
                            $pdoReply->rollBack();
                        }
                        if ($storedAttachment !== null) {
                            $attPath = attachment_file_path((string)$storedAttachment['token']);
                            if ($attPath !== '') {
                                @unlink($attPath);
                            }
                        }
                        http_response_code(400);
                        $msg = $ex->getMessage();
                        if (str_contains($msg, 'Unknown task') || str_contains($msg, 'Unknown message')) {
                            $replyError = 'Die Nachricht wurde nicht gefunden.';
                        } elseif (str_contains($msg, 'too large')) {
                            $replyError = 'Die Datei ist zu groß (maximal 10 MB).';
                        } elseif (str_contains($msg, 'type not allowed')) {
                            $replyError = 'Dateityp nicht erlaubt. Erlaubt: ' . attachment_allowed_list() . '.';
                        } elseif (str_contains($msg, 'does not match') || str_contains($msg, 'Invalid image')) {
                            $replyError = 'Der Dateiinhalt passt nicht zum Dateityp.';
                        } else {
                            $replyError = 'Antwort konnte nicht gespeichert werden.';
                        }
                    } catch (Throwable $ex) {
                        if ($pdoReply instanceof PDO && $pdoReply->inTransaction()) {
                            $pdoReply->rollBack();
                        }
                        if ($storedAttachment !== null) {
                            $attPath = attachment_file_path((string)$storedAttachment['token']);
                            if ($attPath !== '') {
                                @unlink($attPath);
                            }
                        }
                        http_response_code(500);
                        $replyError = 'Antwort konnte nicht gespeichert werden.';
                        error_log('agent-board: uebersicht reply message error: ' . $ex->getMessage());
                    }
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
    } elseif ($action === 'upload_attachment') {
        if (!$loggedIn) {
            http_response_code(403);
            $loginError = 'Bitte zuerst anmelden.';
        } else {
            $taskId = isset($_POST['task_id']) && ctype_digit((string)$_POST['task_id']) ? (int)$_POST['task_id'] : 0;
            $messageId = isset($_POST['message_id']) && ctype_digit((string)$_POST['message_id']) ? (int)$_POST['message_id'] : 0;
            $file = $_FILES['attachment'] ?? null;
            if ($taskId <= 0) {
                http_response_code(400);
                $attachmentError = 'Ungültige Anfrage.';
            } elseif (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                http_response_code(400);
                $attachmentError = 'Bitte eine Datei wählen.';
            } elseif ((int)$file['error'] !== UPLOAD_ERR_OK) {
                http_response_code(400);
                if (in_array((int)$file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                    $attachmentError = 'Die Datei ist zu groß (maximal 10 MB).';
                } else {
                    $attachmentError = 'Die Datei konnte nicht hochgeladen werden.';
                }
            } elseif (!is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
                http_response_code(400);
                $attachmentError = 'Die Datei konnte nicht hochgeladen werden.';
            } else {
                try {
                    $pdoAtt = db($config);
                    attachment_check_target($pdoAtt, $taskId, $messageId > 0 ? $messageId : null);
                    $row = attachment_store_file($pdoAtt, $taskId, $messageId > 0 ? $messageId : null, (string)$file['tmp_name'], (string)($file['name'] ?? 'datei'), 'Dev', true);
                    header('Location: uebersicht.php?attached=' . (int)$row['id'] . '&open=' . $taskId . '#task-' . $taskId, true, 303);
                    exit;
                } catch (ToolError $ex) {
                    http_response_code(400);
                    $msg = $ex->getMessage();
                    if (str_contains($msg, 'too large')) {
                        $attachmentError = 'Die Datei ist zu groß (maximal 10 MB).';
                    } elseif (str_contains($msg, 'type not allowed')) {
                        $attachmentError = 'Dateityp nicht erlaubt. Erlaubt: ' . attachment_allowed_list() . '.';
                    } elseif (str_contains($msg, 'does not match') || str_contains($msg, 'Invalid image')) {
                        $attachmentError = 'Der Dateiinhalt passt nicht zum Dateityp.';
                    } elseif (str_contains($msg, 'Unknown task') || str_contains($msg, 'Unknown message')) {
                        $attachmentError = 'Aufgabe oder Nachricht wurde nicht gefunden.';
                    } else {
                        $attachmentError = 'Anhang konnte nicht gespeichert werden.';
                    }
                } catch (Throwable $ex) {
                    http_response_code(500);
                    $attachmentError = 'Anhang konnte nicht gespeichert werden.';
                    error_log('agent-board: uebersicht upload attachment error: ' . $ex->getMessage());
                }
            }
        }
    } elseif ($action === 'delete_attachment') {
        if (!$loggedIn) {
            http_response_code(403);
            $loginError = 'Bitte zuerst anmelden.';
        } else {
            $attachmentId = isset($_POST['attachment_id']) && ctype_digit((string)$_POST['attachment_id']) ? (int)$_POST['attachment_id'] : 0;
            $taskId = isset($_POST['task_id']) && ctype_digit((string)$_POST['task_id']) ? (int)$_POST['task_id'] : 0;
            $confirmed = (string)($_POST['confirm'] ?? '') === '1';
            if ($attachmentId <= 0 || $taskId <= 0) {
                http_response_code(400);
                $attachmentError = 'Ungültige Anfrage.';
            } elseif (!$confirmed) {
                http_response_code(400);
                $attachmentError = 'Bitte das Löschen bestätigen.';
            } else {
                try {
                    attachment_delete_row(db($config), $config, null, $attachmentId, $taskId, true);
                    header('Location: uebersicht.php?attachment_deleted=' . $attachmentId . '&open=' . $taskId . '#task-' . $taskId, true, 303);
                    exit;
                } catch (ToolError $ex) {
                    http_response_code(400);
                    $msg = $ex->getMessage();
                    if (str_contains($msg, 'Unknown attachment')) {
                        $attachmentError = 'Der Anhang wurde nicht gefunden.';
                    } elseif (str_contains($msg, 'does not belong')) {
                        $attachmentError = 'Der Anhang gehört nicht zu dieser Aufgabe.';
                    } else {
                        $attachmentError = 'Anhang konnte nicht gelöscht werden.';
                    }
                } catch (Throwable $ex) {
                    http_response_code(500);
                    $attachmentError = 'Anhang konnte nicht gelöscht werden.';
                    error_log('agent-board: uebersicht delete attachment error: ' . $ex->getMessage());
                }
            }
        }
    } elseif ($action === 'archive_task' || $action === 'restore_task') {
        if (!$loggedIn) {
            http_response_code(403);
            $loginError = 'Bitte zuerst anmelden.';
        } else {
            $taskId = isset($_POST['task_id']) && ctype_digit((string)$_POST['task_id']) ? (int)$_POST['task_id'] : 0;
            if ($taskId <= 0) {
                http_response_code(400);
                $archiveError = 'Ungültige Anfrage.';
            } else {
                try {
                    $pdoArch = db($config);
                    if ($action === 'archive_task') {
                        $st = $pdoArch->prepare(
                            "UPDATE tasks SET archived_at = NOW(), updated_at = updated_at
                             WHERE id = ? AND archived_at IS NULL AND status IN ('done', 'failed', 'cancelled')"
                        );
                        $st->execute([$taskId]);
                        if ($st->rowCount() === 0) {
                            http_response_code(409);
                            $archiveError = 'Diese Aufgabe lässt sich nicht archivieren. Archiviere nur erledigte, fehlgeschlagene oder stornierte Aufgaben.';
                        } else {
                            header('Location: uebersicht.php?arch=task#liste', true, 303);
                            exit;
                        }
                    } else {
                        $st = $pdoArch->prepare('UPDATE tasks SET archived_at = NULL WHERE id = ? AND archived_at IS NOT NULL');
                        $st->execute([$taskId]);
                        if ($st->rowCount() === 0) {
                            http_response_code(409);
                            $archiveError = 'Diese Aufgabe liegt nicht im Archiv.';
                        } else {
                            header('Location: uebersicht.php?archiv=1&restored=1', true, 303);
                            exit;
                        }
                    }
                } catch (Throwable $ex) {
                    http_response_code(500);
                    $archiveError = 'Archiv-Aktion konnte nicht gespeichert werden.';
                    error_log('agent-board: uebersicht archive action error: ' . $ex->getMessage());
                }
            }
        }
    } elseif ($action === 'archive_project') {
        if (!$loggedIn) {
            http_response_code(403);
            $loginError = 'Bitte zuerst anmelden.';
        } else {
            $projectId = isset($_POST['project_id']) && ctype_digit((string)$_POST['project_id']) ? (int)$_POST['project_id'] : 0;
            if ($projectId <= 0) {
                http_response_code(400);
                $archiveError = 'Ungültige Anfrage.';
            } else {
                try {
                    $pdoArch = db($config);
                    $st = $pdoArch->prepare(
                        "UPDATE tasks SET archived_at = NOW(), updated_at = updated_at
                         WHERE project_id = ? AND archived_at IS NULL AND status IN ('done', 'failed', 'cancelled')"
                    );
                    $st->execute([$projectId]);
                    header('Location: uebersicht.php?arch=project&n=' . (int)$st->rowCount() . '#liste', true, 303);
                    exit;
                } catch (Throwable $ex) {
                    http_response_code(500);
                    $archiveError = 'Projekt konnte nicht aufgeräumt werden.';
                    error_log('agent-board: uebersicht archive project error: ' . $ex->getMessage());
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
    page_head('Anmeldung', LOGIN_CSS, true, 'login-page');
    ?>
<main class="shell">
<div class="auth">
<div class="auth-brand">
<span class="auth-mark" aria-hidden="true"></span>
<div><p class="auth-kicker">Willkommen</p><h1>Anmeldung</h1></div>
</div>
<div class="panel">
<h2 class="auth-title">Zugang</h2>
<p class="auth-hint">Bitte gib das Passwort ein.</p>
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
function attachment_size_label(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1, ',', '.') . ' KB';
    }
    return $bytes . ' B';
}

function attachment_type_meta(string $filename, string $mime): array
{
    $ext = strtolower((string)pathinfo($filename, PATHINFO_EXTENSION));
    $map = [
        'png' => ['Bild', 'image'], 'jpg' => ['Bild', 'image'], 'jpeg' => ['Bild', 'image'],
        'gif' => ['Bild', 'image'], 'webp' => ['Bild', 'image'], 'svg' => ['SVG', 'image'],
        'pdf' => ['PDF', 'doc'], 'txt' => ['Text', 'doc'], 'md' => ['Markdown', 'doc'],
        'csv' => ['CSV', 'sheet'], 'html' => ['HTML', 'code'], 'htm' => ['HTML', 'code'],
        'css' => ['CSS', 'code'], 'js' => ['JS', 'code'], 'json' => ['JSON', 'code'],
        'xml' => ['XML', 'code'], 'yml' => ['YAML', 'code'], 'yaml' => ['YAML', 'code'],
        'docx' => ['Word', 'doc'], 'xlsx' => ['Excel', 'sheet'], 'pptx' => ['PowerPoint', 'slides'],
        'mp4' => ['Video', 'video'], 'webm' => ['Video', 'video'], 'mp3' => ['Audio', 'audio'],
        'zip' => ['ZIP', 'archive'],
    ];
    if (isset($map[$ext])) {
        return ['label' => $map[$ext][0], 'kind' => $map[$ext][1]];
    }
    if (str_starts_with($mime, 'image/')) {
        return ['label' => 'Bild', 'kind' => 'image'];
    }
    if (str_starts_with($mime, 'video/')) {
        return ['label' => 'Video', 'kind' => 'video'];
    }
    if (str_starts_with($mime, 'audio/')) {
        return ['label' => 'Audio', 'kind' => 'audio'];
    }
    return ['label' => $ext !== '' ? strtoupper($ext) : 'Datei', 'kind' => 'file'];
}

function attachment_icon_svg(string $kind): string
{
    $icons = [
        'image' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9.5" r="1.5"/><path d="M21 15l-5-5L5 20"/>',
        'sheet' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M3 15h18M9 4v16M15 4v16"/>',
        'slides' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
        'code' => '<path d="M8 7l-5 5 5 5M16 7l5 5-5 5M13 5l-2 14"/>',
        'video' => '<rect x="3" y="5" width="13" height="14" rx="2"/><path d="M16 10l5-3v10l-5-3z"/>',
        'audio' => '<path d="M9 18V5l10-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="16" cy="16" r="3"/>',
        'archive' => '<path d="M4 7h16v13H4z"/><path d="M3 4h18v3H3zM10 11h4"/>',
        'doc' => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h6"/>',
    ];
    $body = $icons[$kind] ?? $icons['doc'];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $body . '</svg>';
}

function attachment_date_label(string $value): string
{
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);
    if ($dt === false) {
        return $value === '' ? '–' : $value;
    }
    return $dt->format('d.m.Y H:i');
}

/** Render the attachment list with type, preview, size, date and controls. */
function render_attachment_list(array $rows, int $taskId, bool $readOnly): void
{
    if ($rows === []) {
        return;
    }
    ?>
<ul class="attachment-list">
<?php foreach ($rows as $att): ?>
<?php
    $attachmentId = (int)$att['id'];
    $token = (string)$att['token'];
    $mime = (string)$att['mime_type'];
    $filename = (string)$att['filename'];
    $isImage = attachment_is_previewable_mime($mime);
    $meta = attachment_type_meta($filename, $mime);
    $downloadUrl = 'download.php?token=' . rawurlencode($token);
    $previewUrl = $downloadUrl . '&preview=1';
?>
<li class="attachment-item" id="attachment-<?= $attachmentId ?>">
<?php if ($isImage): ?>
<a class="attachment-preview" href="<?= e($previewUrl) ?>" target="_blank" rel="noopener" title="Vorschau öffnen"><img class="attachment-thumb" src="<?= e($previewUrl) ?>" alt="Vorschau: <?= e($filename) ?>" loading="lazy"></a>
<?php else: ?>
<span class="attachment-icon kind-<?= e($meta['kind']) ?>" aria-hidden="true"><?= attachment_icon_svg($meta['kind']) ?></span>
<?php endif; ?>
<div class="attachment-main">
<div class="attachment-title-row">
<span class="attachment-name" title="<?= e($filename) ?>"><?= e($filename) ?></span>
<span class="attachment-type"><?= e($meta['label']) ?></span>
</div>
<span class="attachment-meta">
<span><?= e(attachment_size_label((int)$att['size_bytes'])) ?></span>
<span class="sep" aria-hidden="true">·</span>
<span><?= e(attachment_date_label((string)$att['created_at'])) ?></span>
<span class="sep" aria-hidden="true">·</span>
<span>von <?= e((string)$att['uploaded_by']) ?></span>
</span>
</div>
<div class="attachment-actions">
<?php if ($isImage): ?><a class="btn btn-ghost" href="<?= e($previewUrl) ?>" target="_blank" rel="noopener">Öffnen</a><?php endif; ?>
<a class="btn btn-ghost" href="<?= e($downloadUrl) ?>" download>Herunterladen</a>
<?php if (!$readOnly): ?>
<details class="attachment-delete">
<summary>Löschen</summary>
<form class="attachment-delete-form" method="post" action="uebersicht.php">
<input type="hidden" name="action" value="delete_attachment">
<input type="hidden" name="csrf" value="<?= e((string)$_SESSION['csrf']) ?>">
<input type="hidden" name="task_id" value="<?= $taskId ?>">
<input type="hidden" name="attachment_id" value="<?= $attachmentId ?>">
<input type="hidden" name="confirm" value="1">
<p class="attachment-delete-confirm">Anhang wirklich löschen?</p>
<button class="btn btn-danger-ghost" type="submit">Ja, löschen</button>
</form>
</details>
<?php endif; ?>
</div>
</li>
<?php endforeach; ?>
</ul>
<?php
}

/** Upload form for one task (messageId 0) or one message. */
function render_attachment_upload(int $taskId, int $messageId, string $label): void
{
    ?>
<details class="attachment-upload">
<summary><?= e($label) ?></summary>
<form class="attachment-upload-form" method="post" action="uebersicht.php" enctype="multipart/form-data">
<input type="hidden" name="action" value="upload_attachment">
<input type="hidden" name="csrf" value="<?= e((string)$_SESSION['csrf']) ?>">
<input type="hidden" name="task_id" value="<?= $taskId ?>">
<?php if ($messageId > 0): ?><input type="hidden" name="message_id" value="<?= $messageId ?>"><?php endif; ?>
<input type="file" name="attachment" accept="<?= e(attachment_accept_list()) ?>" required>
<button class="btn btn-ghost" type="submit">Hochladen</button>
<p class="attachment-upload-hint">Erlaubt: <?= e(attachment_allowed_list()) ?>. Maximal 10 MB.</p>
<span class="attachment-upload-error" role="alert"></span>
</form>
</details>
<?php
}

function render_task_thread(array $task, array $msgs, string $dbNow, bool $archiveReadOnly = false, array $attachments = [], int $replyErrorTarget = 0, string $replyDraft = ''): void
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
<?php
    $taskLevelAttachments = [];
    $messageAttachments = [];
    foreach ($attachments as $attRow) {
        $attMessageId = $attRow['message_id'] === null ? 0 : (int)$attRow['message_id'];
        if ($attMessageId === 0) {
            $taskLevelAttachments[] = $attRow;
        } else {
            $messageAttachments[$attMessageId][] = $attRow;
        }
    }
?>
<?php if ($taskLevelAttachments !== [] || !$archiveReadOnly): ?>
<div class="attachment-section task-attachments">
<?php if ($taskLevelAttachments !== []): ?>
<h3 class="attachment-heading">Anhänge am Auftrag</h3>
<?php render_attachment_list($taskLevelAttachments, $tid, $archiveReadOnly); ?>
<?php endif; ?>
<?php if (!$archiveReadOnly): ?><?php render_attachment_upload($tid, 0, 'Datei an Auftrag anhängen'); ?><?php endif; ?>
</div>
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
    // Replies appear directly under the message they answer. A reply to a
    // deleted, hidden or foreign message stays at the top level.
    $parentOf = [];
    $childrenByParent = [];
    foreach ($msgs as $msg) {
        if (!empty($msg['is_system']) || !empty($msg['deleted_at'])) {
            continue;
        }
        $mid = (int)$msg['id'];
        $pid = (int)($msg['reply_to'] ?? 0);
        if ($pid <= 0 || $pid === $mid || !isset($msgById[$pid])) {
            $pid = 0;
        } else {
            $seen = [$mid => true];
            $walk = $pid;
            while ($walk > 0 && isset($msgById[$walk])) {
                if (isset($seen[$walk])) {
                    $pid = 0;
                    break;
                }
                $seen[$walk] = true;
                $walk = (int)($msgById[$walk]['reply_to'] ?? 0);
            }
        }
        $parentOf[$mid] = $pid;
        $childrenByParent[$pid][] = $mid;
    }
    $prevAgent = null;
    $renderMessage = function (array $msg) use (&$renderMessage, &$prevAgent, $senders, $msgById, $answeredIds, $lastRegularId, $messageAttachments, $tid, $archiveReadOnly, $childrenByParent, $replyErrorTarget, $replyDraft): void {
        $agent = trim((string)$msg['agent']);
        if ($agent === '') {
            $agent = 'Unbekannt';
        }
        $senderIndex = (int)array_search($agent, $senders, true);
        $side = (count($senders) > 1 && $senderIndex > 0) ? 'right' : 'left';
        $tone = $senderIndex % 4;
        $groupStart = ($agent !== $prevAgent);
        $isLast = ((int)$msg['id'] === $lastRegularId);
        $initial = sender_initial($agent);
        $isQuestionMsg = !empty($msg['is_question']);
        $isAnswered = isset($answeredIds[(int)$msg['id']]);
        $msgId = (int)$msg['id'];
        $replyTo = isset($msg['reply_to']) ? (int)$msg['reply_to'] : 0;
        $replyTarget = $replyTo > 0 ? ($msgById[$replyTo] ?? null) : null;
        $targetIsQuestion = $replyTarget !== null && !empty($replyTarget['is_question']);
        $targetAgent = $replyTarget !== null ? trim((string)$replyTarget['agent']) : '';
        if ($targetAgent === '') {
            $targetAgent = 'Unbekannt';
        }
        $quoteText = $replyTarget !== null ? chat_excerpt((string)$replyTarget['text'], 240) : '';
        $turnClass = 'chat-turn ' . $side . ' tone-' . $tone . ($groupStart ? ' group-start' : '') . ($isLast ? ' latest' : '');
        $isReplyError = $replyErrorTarget === $msgId;
        ?>
<li class="<?= e($turnClass) ?>" id="message-<?= $msgId ?>">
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
<?php $msgAttachments = $messageAttachments[$msgId] ?? []; ?>
<?php if ($msgAttachments !== []): ?>
<div class="chat-attachments"><?php render_attachment_list($msgAttachments, $tid, $archiveReadOnly); ?></div>
<?php endif; ?>
<?php if (!$archiveReadOnly): ?>
<div class="chat-actions">
<details class="chat-reply"<?= $isReplyError ? ' open' : '' ?>>
<summary>Antworten</summary>
<form class="chat-reply-form" method="post" action="uebersicht.php" enctype="multipart/form-data">
<input type="hidden" name="action" value="reply_message">
<input type="hidden" name="csrf" value="<?= e((string)$_SESSION['csrf']) ?>">
<input type="hidden" name="task_id" value="<?= $tid ?>">
<input type="hidden" name="reply_to" value="<?= $msgId ?>">
<textarea name="text" rows="2" required placeholder="Antwort an <?= e($agent) ?> …"><?= $isReplyError ? e($replyDraft) : '' ?></textarea>
<div class="chat-reply-row">
<label class="chat-reply-file"><span>Bild oder Datei (optional)</span><input type="file" name="attachment" accept="<?= e(attachment_accept_list()) ?>"></label>
<button class="btn" type="submit">Antwort senden</button>
</div>
<p class="attachment-upload-hint">Erlaubt: <?= e(attachment_allowed_list()) ?>. Maximal 10 MB.</p>
</form>
</details>
<?php render_attachment_upload($tid, $msgId, 'Datei an Nachricht anhängen'); ?>
<details class="chat-delete">
<summary>Löschen</summary>
<form class="chat-delete-form" method="post" action="uebersicht.php">
<input type="hidden" name="action" value="delete_message">
<input type="hidden" name="csrf" value="<?= e((string)$_SESSION['csrf']) ?>">
<input type="hidden" name="task_id" value="<?= $tid ?>">
<input type="hidden" name="message_id" value="<?= $msgId ?>">
<input type="hidden" name="confirm" value="1">
<p class="chat-delete-confirm">Nachricht wirklich löschen?</p>
<button class="btn btn-danger-ghost" type="submit">Ja, löschen</button>
</form>
</details>
</div>
<?php endif; ?>
</div>
<?php if ($side === 'right'): ?><span class="chat-avatar" aria-hidden="true"><?= e($initial) ?></span><?php endif; ?>
</li>
<?php
        $prevAgent = $agent;
        $children = $childrenByParent[$msgId] ?? [];
        if ($children !== []) {
            echo '<li class="chat-replies-item"><ol class="chat-replies" aria-label="Antworten">';
            foreach ($children as $childId) {
                if (isset($msgById[$childId])) {
                    $renderMessage($msgById[$childId]);
                }
            }
            echo '</ol></li>';
        }
    };
?>
<ol class="chat" aria-label="Nachrichten">
<?php foreach ($msgs as $msg): ?>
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
    $mid = (int)$msg['id'];
    if (($parentOf[$mid] ?? 0) > 0) {
        continue;
    }
    $renderMessage($msg);
endforeach;
?>
</ol>
<?php else: ?>
<p class="empty"><strong>Noch keine Nachrichten</strong>Der Thread ist leer. Die erste Nachricht startet die Unterhaltung.</p>
<?php endif; ?>
</div>
</article>
<?php
}

// ---------------------------------------------------------------------------
// Archive view (?archiv=1): archived final tasks, grouped by last update date
// ---------------------------------------------------------------------------

$archiveMode = isset($_GET['archiv']);
if ($archiveMode) {
    $archivedTasks = [];
    $archivedMessages = [];
    $archivedAttachments = [];
    $archDbNow = '';
    $openArchived = null;
    $archQuery = is_string($_GET['q'] ?? null) ? trim((string)$_GET['q']) : '';
    $restoreAsk = null;

    try {
        $pdoArchive = db($config);
        archive_done_tasks($pdoArchive);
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
            $archivedAttachments = attachments_for_tasks($pdoArchive, $archIds);
        }
        if ($archQuery !== '') {
            $archLower = function_exists('mb_strtolower') ? mb_strtolower($archQuery, 'UTF-8') : strtolower($archQuery);
            $archivedTasks = array_values(array_filter($archivedTasks, static function (array $t) use ($archLower): bool {
                $hay = (string)$t['title'] . ' ' . (string)$t['project_name'] . ' #' . (string)$t['id'];
                $hay = function_exists('mb_strtolower') ? mb_strtolower($hay, 'UTF-8') : strtolower($hay);
                return str_contains($hay, $archLower);
            }));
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
        if (isset($_GET['ask']) && $_GET['ask'] === 'restore' && isset($_GET['task']) && ctype_digit((string)$_GET['task'])) {
            $restoreId = (int)$_GET['task'];
            foreach ($archivedTasks as $at) {
                if ((int)$at['id'] === $restoreId) {
                    $restoreAsk = $at;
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

    $archiveCounts = ['done' => 0, 'failed' => 0, 'cancelled' => 0];
    foreach ($archivedTasks as $at) {
        $archiveStatus = (string)$at['status'];
        if (isset($archiveCounts[$archiveStatus])) {
            $archiveCounts[$archiveStatus]++;
        }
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
<?php if (isset($_GET['restored'])): ?><p class="saved-note" role="status">Aufgabe wiederhergestellt. Sie steht wieder in der Übersicht.</p><?php endif; ?>
<?php if ($restoreAsk !== null): ?>
<section class="panel confirm-panel" aria-labelledby="restore-title">
<h2 id="restore-title">Aufgabe wiederherstellen?</h2>
<p>#<?= (int)$restoreAsk['id'] ?> <?= e((string)$restoreAsk['title']) ?> (<?= e((string)$restoreAsk['project_name']) ?>) kommt zurück in die Übersicht und verschwindet aus dem Archiv.</p>
<form class="confirm-actions" method="post" action="uebersicht.php">
<input type="hidden" name="action" value="restore_task">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<input type="hidden" name="task_id" value="<?= (int)$restoreAsk['id'] ?>">
<button class="btn" type="submit">Wiederherstellen</button>
<a class="btn btn-ghost" href="uebersicht.php?archiv=1">Abbrechen</a>
</form>
</section>
<?php endif; ?>
<?php if ($openArchived !== null): ?>
<a class="back-link archive-back" href="uebersicht.php?archiv=1">← Zurück zum Archiv</a>
<?php render_task_thread($openArchived, $archivedMessages[(int)$openArchived['id']] ?? [], $archDbNow, true, $archivedAttachments[(int)$openArchived['id']] ?? []); ?>
<?php endif; ?>
<section class="panel archive-panel" aria-labelledby="archive-title">
<div class="archive-hero">
<p class="archive-kicker">Abgelegt &amp; abgeschlossen</p>
<h2 id="archive-title">Archiv</h2>
<p class="archive-intro">Alte Aufgaben, sauber verstaut. Ergebnisse und Verläufe bleiben vollständig lesbar.</p>
<div class="archive-stats">
<span class="archive-stat"><strong><?= count($archivedTasks) ?></strong> gesamt</span>
<span class="archive-stat"><strong><?= (int)$archiveCounts['done'] ?></strong> erledigt</span>
<span class="archive-stat"><strong><?= (int)$archiveCounts['cancelled'] ?></strong> storniert</span>
<?php if ((int)$archiveCounts['failed'] > 0): ?><span class="archive-stat"><strong><?= (int)$archiveCounts['failed'] ?></strong> fehlgeschlagen</span><?php endif; ?>
</div>
<form class="archive-search" method="get" action="uebersicht.php">
<input type="hidden" name="archiv" value="1">
<label class="field-label" for="arch-q">Archiv durchsuchen</label>
<input type="search" id="arch-q" name="q" value="<?= e($archQuery) ?>" placeholder="Titel, Projekt oder #ID">
<button class="btn btn-ghost" type="submit">Suchen</button>
<?php if ($archQuery !== ''): ?><a class="btn btn-ghost" href="uebersicht.php?archiv=1">Zurücksetzen</a><?php endif; ?>
</form>
</div>
<?php if ($archivedTasks === []): ?>
<p class="archive-empty"><?= $archQuery !== '' ? 'Keine Treffer für „' . e($archQuery) . '“. Andere Suche versuchen oder zurücksetzen.' : 'Noch keine archivierten Aufgaben. Erledigte und fehlgeschlagene Aufgaben wandern 2 Stunden nach dem letzten Update ins Archiv, stornierte sofort.' ?></p>
<?php else: ?>
<div class="archive-groups">
<?php foreach ($groups as $group): ?>
<details class="archive-group" open>
<summary><span><?= e($group['label']) ?></span> <span class="status-count"><?= count($group['tasks']) ?></span></summary>
<ol class="archive-list">
<?php foreach ($group['tasks'] as $at): ?>
<?php
    $atid = (int)$at['id'];
    $astatus = (string)$at['status'];
    $astatusLabel = VIEW_STATUSES[$astatus] ?? $astatus;
    $astatusClass = isset(VIEW_STATUSES[$astatus]) ? 'st-' . $astatus : 'st-cancelled';
?>
<li><a class="archive-item" href="uebersicht.php?archiv=1&amp;open=<?= $atid ?>#task-<?= $atid ?>">
<span class="archive-item-main">
<span class="archive-item-title"><?= e((string)$at['title']) ?></span>
<span class="archive-item-meta">#<?= $atid ?> · <?= e((string)$at['project_name']) ?> · <?= e($astatusLabel) ?> <?= e((string)$at['updated_at']) ?><?= $at['archived_at'] !== null ? ' · archiviert ' . e((string)$at['archived_at']) : '' ?></span>
</span>
<span class="badge <?= e($astatusClass) ?>"><?= e($astatusLabel) ?></span>
</a>
<div class="task-acts"><a class="act-link" href="uebersicht.php?archiv=1&amp;ask=restore&amp;task=<?= $atid ?>">Wiederherstellen</a></div>
</li>
<?php endforeach; ?>
</ol>
</details>
<?php endforeach; ?>
</div>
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
$attachmentsByTask = [];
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
    // Archive run: final tasks whose last update is older than 2 hours.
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
        $attachmentsByTask = attachments_for_tasks($pdo, $taskIds);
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

// Confirmation view for archive actions (?ask=...). No JavaScript on this page.
$askMode = is_string($_GET['ask'] ?? null) ? (string)$_GET['ask'] : '';
$askTask = null;
$askProject = null;
$askCount = 0;
if ($askMode === 'archive' && isset($_GET['task']) && ctype_digit((string)$_GET['task'])) {
    $askId = (int)$_GET['task'];
    foreach ($tasks as $task) {
        if ((int)$task['id'] === $askId && in_array((string)$task['status'], ['done', 'failed', 'cancelled'], true)) {
            $askTask = $task;
            break;
        }
    }
    if ($askTask === null) {
        $archiveError = 'Diese Aufgabe lässt sich nicht archivieren.';
    }
} elseif ($askMode === 'archive_project' && isset($_GET['project']) && ctype_digit((string)$_GET['project'])) {
    $askProjectId = (int)$_GET['project'];
    foreach ($projects as $project) {
        if ((int)$project['id'] === $askProjectId) {
            $askProject = $project;
            break;
        }
    }
    if ($askProject !== null) {
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM tasks WHERE project_id = ? AND archived_at IS NULL AND status IN ('done', 'failed', 'cancelled')");
            $st->execute([$askProjectId]);
            $askCount = (int)$st->fetchColumn();
        } catch (Throwable $ex) {
            $askCount = 0;
        }
    } else {
        $archiveError = 'Projekt nicht gefunden.';
    }
}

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
<?php if ($archiveError !== ''): ?><p class="error-text" role="alert"><?= e($archiveError) ?></p><?php endif; ?>
<?php if (isset($_GET['arch']) && is_string($_GET['arch'])): ?>
<?php if ($_GET['arch'] === 'task'): ?><p class="saved-note" role="status">Aufgabe ins Archiv gelegt. Wiederherstellen geht im Archiv.</p><?php endif; ?>
<?php if ($_GET['arch'] === 'project'): ?><p class="saved-note" role="status"><?= isset($_GET['n']) && ctype_digit((string)$_GET['n']) ? (int)$_GET['n'] : 0 ?> Aufgaben ins Archiv gelegt.</p><?php endif; ?>
<?php endif; ?>
<?php if ($askTask !== null): ?>
<section class="panel confirm-panel" aria-labelledby="confirm-title">
<h2 id="confirm-title">Aufgabe archivieren?</h2>
<p>#<?= (int)$askTask['id'] ?> <?= e((string)$askTask['title']) ?> (<?= e((string)$askTask['project_name']) ?>) wandert ins Archiv. Der Verlauf bleibt lesbar, du kannst die Aufgabe jederzeit wiederherstellen.</p>
<form class="confirm-actions" method="post" action="uebersicht.php">
<input type="hidden" name="action" value="archive_task">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<input type="hidden" name="task_id" value="<?= (int)$askTask['id'] ?>">
<button class="btn" type="submit">Archivieren</button>
<a class="btn btn-ghost" href="uebersicht.php#liste">Abbrechen</a>
</form>
</section>
<?php endif; ?>
<?php if ($askProject !== null): ?>
<section class="panel confirm-panel" aria-labelledby="confirm-title">
<h2 id="confirm-title">Projekt archivieren?</h2>
<p>Aus <?= e((string)$askProject['name']) ?> wandern <?= $askCount ?> erledigte, fehlgeschlagene oder stornierte Aufgaben ins Archiv. Der Verlauf bleibt lesbar, du kannst jede Aufgabe einzeln wiederherstellen.</p>
<form class="confirm-actions" method="post" action="uebersicht.php">
<input type="hidden" name="action" value="archive_project">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<input type="hidden" name="project_id" value="<?= (int)$askProject['id'] ?>">
<button class="btn" type="submit"><?= $askCount === 1 ? '1 Aufgabe archivieren' : $askCount . ' Aufgaben archivieren' ?></button>
<a class="btn btn-ghost" href="uebersicht.php#liste">Abbrechen</a>
</form>
</section>
<?php endif; ?>
<section class="arch-strip" aria-label="Archiv">
<div class="arch-strip-main">
<span class="arch-strip-icon" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="4" rx="1"/><path d="M5 8v11a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8"/><path d="M10 12h4"/></svg></span>
<div class="arch-strip-text">
<p class="arch-strip-title">Archiv <span class="arch-strip-count"><?= $archiveCount ?></span></p>
<p class="arch-strip-sub">Erledigte und stornierte Aufgaben bleiben hier vollständig lesbar.</p>
</div>
</div>
<div class="arch-strip-actions">
<a class="btn btn-ghost" href="uebersicht.php?archiv=1">Archiv öffnen</a>
<?php if ($projects !== []): ?>
<details class="arch-menu">
<summary>Projekt archivieren <span aria-hidden="true">▾</span></summary>
<div class="arch-menu-panel">
<form method="get" action="uebersicht.php">
<input type="hidden" name="ask" value="archive_project">
<label class="field-label" for="clean-project">Nur erledigte und stornierte Aufgaben</label>
<select id="clean-project" name="project" required>
<?php foreach ($projects as $project): ?><option value="<?= (int)$project['id'] ?>"><?= e((string)$project['name']) ?></option><?php endforeach; ?>
</select>
<button class="btn btn-ghost" type="submit">Weiter</button>
</form>
</div>
</details>
<?php endif; ?>
</div>
</section>
<section class="stats" aria-label="Kennzahlen">
<div class="stat-card"><small>Offen</small><strong><?= (int)($statusCounts['open'] ?? 0) ?></strong></div>
<div class="stat-card cy"><small>In Arbeit</small><strong><?= (int)($statusCounts['in_progress'] ?? 0) ?></strong></div>
<div class="stat-card warn"><small>Wartet auf Antwort</small><strong><?= (int)($statusCounts['waiting'] ?? 0) ?></strong></div>
<div class="stat-card ok"><small>Erledigt</small><strong><?= (int)($statusCounts['done'] ?? 0) ?></strong></div>
</section>
<?php if (isset($_GET['answered']) && ctype_digit((string)$_GET['answered'])): ?>
<p class="saved-note" role="status">Antwort gespeichert.</p>
<?php endif; ?>
<?php if (isset($_GET['deleted']) && ctype_digit((string)$_GET['deleted'])): ?>
<p class="saved-note" role="status">Nachricht gelöscht.</p>
<?php endif; ?>
<?php if (isset($_GET['replied']) && ctype_digit((string)$_GET['replied'])): ?>
<p class="saved-note" role="status">Antwort gespeichert.</p>
<?php endif; ?>
<?php if (isset($_GET['attached']) && ctype_digit((string)$_GET['attached'])): ?>
<p class="saved-note" role="status">Anhang hochgeladen.</p>
<?php endif; ?>
<?php if (isset($_GET['attachment_deleted']) && ctype_digit((string)$_GET['attachment_deleted'])): ?>
<p class="saved-note" role="status">Anhang gelöscht.</p>
<?php endif; ?>
<?php if ($deleteError !== ''): ?>
<p class="error-box" role="alert"><?= e($deleteError) ?></p>
<?php endif; ?>
<?php if ($attachmentError !== ''): ?>
<p class="error-box" role="alert"><?= e($attachmentError) ?></p>
<?php endif; ?>
<?php if ($replyError !== ''): ?>
<p class="error-box" role="alert"><?= e($replyError) ?></p>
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

<section class="toolbar" aria-label="Filter">
<div class="project-bar">
<span class="lab">Projekte</span>
<a class="proj<?= $filterProject === 0 ? ' on' : '' ?>" href="<?= e('uebersicht.php' . ($filterStatus !== '' ? '?status=' . $filterStatus : '') . '#liste') ?>">Alle Projekte</a>
<?php foreach ($projects as $project): $pParams = ['project' => (int)$project['id']]; if ($filterStatus !== '') { $pParams['status'] = $filterStatus; } ?>
<a class="proj<?= $filterProject === (int)$project['id'] ? ' on' : '' ?>" href="<?= e('uebersicht.php?' . http_build_query($pParams) . '#liste') ?>"><?= e($project['name']) ?></a>
<?php endforeach; ?>
<span class="sp"></span>
<p class="summary"><?= $shownTaskCount ?> <?= $shownTaskCount === 1 ? 'Unterhaltung' : 'Unterhaltungen' ?></p>
</div>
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
<?php if (in_array($status, ['done', 'failed', 'cancelled'], true)): ?>
<div class="task-acts"><a class="act-link" href="uebersicht.php?ask=archive&amp;task=<?= $tid ?>#liste">Archivieren</a></div>
<?php endif; ?>
</li>
<?php endforeach; ?>
</ol>
</aside>

<section class="threads" aria-label="Verlauf">
<a class="back-link" href="#liste">← Alle Unterhaltungen</a>
<?php foreach ($tasks as $task): ?>
<?php render_task_thread($task, $messagesByTask[(int)$task['id']] ?? [], $dbNow, false, $attachmentsByTask[(int)$task['id']] ?? [], $replyErrorTarget, $replyDraft); ?>
<?php endforeach; ?>
</section>
</div>

<?php endif; ?>

<?php endif; ?>
</main>
<script>
(function () {
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!form || !form.classList || !form.classList.contains('attachment-upload-form')) return;
    if (!window.fetch || !window.URLSearchParams) return;
    var input = form.querySelector('input[type=file]');
    if (!input || !input.files || !input.files.length) return;
    ev.preventDefault();
    var file = input.files[0];
    var hint = form.querySelector('.attachment-upload-error');
    var btn = form.querySelector('button[type=submit]');
    if (hint) hint.textContent = '';
    if (btn) btn.disabled = true;
    var params = new URLSearchParams();
    params.set('action', 'upload_attachment_raw');
    params.set('task_id', form.querySelector('input[name=task_id]').value);
    var mid = form.querySelector('input[name=message_id]');
    if (mid) params.set('message_id', mid.value);
    params.set('filename', file.name);
    fetch('uebersicht.php?' + params.toString(), {
      method: 'POST',
      credentials: 'same-origin',
      headers: {'Content-Type': 'application/octet-stream', 'X-CSRF-Token': form.querySelector('input[name=csrf]').value},
      body: file
    }).then(function (r) {
      return r.json().catch(function () { return {ok: false, error: 'Anhang konnte nicht gespeichert werden.'}; });
    }).then(function (j) {
      if (j && j.ok && j.redirect) { window.location.href = j.redirect; return; }
      if (hint) hint.textContent = (j && j.error) ? j.error : 'Anhang konnte nicht gespeichert werden.';
      if (btn) btn.disabled = false;
    }).catch(function () {
      if (hint) hint.textContent = 'Anhang konnte nicht gespeichert werden.';
      if (btn) btn.disabled = false;
    });
  });
})();
</script>
</body>
</html>
