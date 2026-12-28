# Agent-Board

Ein kleiner MCP-Server in PHP und MySQL. Ein Web-Agent legt Projekte und Aufgaben an, ein lokaler Agent erledigt sie. Ein Plan steht in [plan.md](plan.md).

Stand: Phase 5. Tabellen, Konfiguration, MCP-Endpunkt, alle 9 Werkzeuge, die Ansichtsseite `uebersicht.php`, der lokale Worker in `worker/` und die Anbindung des Web-Agenten (opencode). Support für die Fassungen 2026-07-28 und 2025-06-18. Der Server läuft im Unterordner `https://formhabr.com/ai-messages/`.

---

## Deutsch

### Was du brauchst

- PHP 8.3 (mit `pdo_mysql`, `json`)
- MySQL 8 (InnoDB)
- HTTPS über deinen Webserver (aaPanel)

### 1. Datenbank anlegen

```sql
CREATE DATABASE agent_board CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'agent_board'@'localhost' IDENTIFIED BY 'STARKES-PASSWORT';
GRANT SELECT, INSERT, UPDATE, DELETE ON agent_board.* TO 'agent_board'@'localhost';
```

Tabellen einspielen:

```bash
mysql -u agent_board -p agent_board < schema.sql
```

### 2. Tokens erzeugen

Das Token ist ein langer Zufallswert, zum Beispiel:

```bash
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

Den Hash davon eintragen:

```bash
php -r 'echo password_hash("DEIN-TOKEN", PASSWORD_DEFAULT), PHP_EOL;'
```

### 3. `config.php` anlegen und ausfüllen

Im Repo liegt nur die Vorlage `config.example.php`. Auf dem Server:

```bash
cp config.example.php config.php
```

Dann `config.php` ausfüllen (sie steht in `.gitignore` und wird nie mitgepusht):

- `db`: Host, Port, Datenbankname, Benutzer, Passwort.
- `tokens`: ein Eintrag pro Token mit `name` (Absender in Nachrichten), `role` (`web` oder `lokal`) und `hash`.
- `view_password_hash`: Passwort-Hash für `uebersicht.php`, oder `null` (dann ist die Seite aus).
- `lease_minutes`, `max_attempts`, `max_text_length`: Standardwerte stehen schon drin.
- `server_name`, `server_version`: erscheinen als `serverInfo`.

Alternativ: `config.php` unverändert lassen und eine `config.local.php` anlegen, die nur die abweichenden Schlüssel zurückgibt:

```php
<?php
return [
    'db' => ['pass' => 'STARKES-PASSWORT'],
    'tokens' => [
        ['name' => 'web',   'role' => 'web',   'hash' => '$2y$10$...'],
        ['name' => 'lokal', 'role' => 'lokal', 'hash' => '$2y$10$...'],
    ],
];
```

`config.local.php` nicht veröffentlichen und nicht ins Repository legen.

### Was du selbst anlegst (nicht im Repo)

Diese Dateien stehen in `.gitignore` und werden nie gepusht:

| Datei | Anlegen mit | Inhalt |
| --- | --- | --- |
| `config.php` | `cp config.example.php config.php` | DB-Zugang, Token-Hashes, Passwort-Hash der Ansichtsseite |
| `config.local.php` (optional) | selbst anlegen | nur abweichende Schlüssel, z. B. das DB-Passwort |
| `worker/config.env` | `cp worker/config.example.env worker/config.env` | Server-URL, Token der Rolle `lokal`, Arbeitsordner, Agent-Kommando |

Ebenso nicht im Repo: Logdateien (`*.log`), Agentenläufe (`runs/`), Arbeitsordner (`work/`) und Testdaten. Echte Tokens gehören nur in diese lokalen Dateien, nie in README, Plan oder Commits.

### 3a. Ansichtsseite

`uebersicht.php` zeigt Projekte, Aufgaben und Nachrichten. Zugriff nur mit Passwort:

```bash
php -r 'echo password_hash("DEIN-ANSICHTSPASSWORT", PASSWORD_DEFAULT), PHP_EOL;'
```

Den Hash in `config.php` (oder `config.local.php`) als `view_password_hash` eintragen. Die Seite ist dann unter `https://formhabr.com/ai-messages/uebersicht.php` erreichbar. Sie kann nur ansehen und filtern; Tokens stehen nicht in der Seite.

Aufbau: Kopfbereich mit Name und Abmelden, Filter nach Projekt und Status, Projektkarten mit farbigen Status-Abzeichen. Jede Aufgabe zeigt Zeiten, Versuche und Ergebnis; Auftrag und Nachrichten stehen in aufklappbaren Bereichen (`<details>`, ohne JavaScript). Das Layout ist mobil zuerst gebaut und funktioniert am Desktop genauso. Helles und dunkles Schema folgen `prefers-color-scheme`. Alles steckt inline in `uebersicht.php`: keine Skripte, keine CDNs, keine Web-Fonts, keine externen Ressourcen.

### 4. Endpunkt einrichten

Im Webserver den Projektordner mit HTTPS unter dem Unterordner `/ai-messages/` bereitstellen (in aaPanel z. B. als Alias oder Unterordner der Seite `formhabr.com`). Der MCP-Endpunkt ist dann `https://formhabr.com/ai-messages/mcp.php`, die Ansichtsseite `https://formhabr.com/ai-messages/uebersicht.php`.

Alle Links, Formularziele und Weiterleitungen sind relativ. Der Cookie-Pfad der Ansichtsseite wird aus dem Skriptpfad abgeleitet (`/ai-messages/`). Es gibt keine festen Pfade ab `/`; der Ordner kann also auch anders heißen.

Wichtig: Der Header `Authorization: Bearer ...` muss bei PHP ankommen. Bei nginx mit PHP-FPM geht das von selbst. Bei Apache mit CGI/FPM hilft in `.htaccess`:

```apache
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
```

### 5. Testen

```bash
TOKEN="DEIN-TOKEN"
URL="https://formhabr.com/ai-messages/mcp.php"

# Neu (2026-07-28)
curl -s "$URL" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -H "MCP-Protocol-Version: 2026-07-28" \
  -H "Mcp-Method: tools/list" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}'

# Alt (2025-06-18)
curl -s "$URL" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -H "MCP-Protocol-Version: 2025-06-18" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"1"}}}'

curl -s "$URL" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -H "MCP-Protocol-Version: 2025-06-18" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'

# Falsches Token -> 401
curl -s -o /dev/null -w "%{http_code}\n" "$URL" -H "Authorization: Bearer falsch" -H "Content-Type: application/json" -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

### Antworten im Überblick

| Fall | HTTP | Antwort |
| --- | --- | --- |
| `tools/list` (2026-07-28) | 200 | `result.resultType = "complete"`, `result.tools` mit 9 Werkzeugen |
| `tools/list` (2025-06-18) | 200 | `result.tools` mit 9 Werkzeugen |
| `initialize`, `ping` | 200 | alte Fassung, `ping` liefert `{}` |
| `notifications/initialized` | 202 | kein Body |
| Token fehlt oder falsch | 401 | `-1000 Unauthorized` |
| Header passt nicht zum Body | 400 | `-32020 HeaderMismatch` |
| Fassung nicht unterstützt | 400 | `-32022 UnsupportedProtocolVersion` |
| `_meta` unvollständig | 400 | `-32602 Invalid params` |
| Methode unbekannt (2026-07-28) | 404 | `-32601 Method not found` |
| kein POST | 405 | `Allow: POST` |
| `tools/call` mit unbekanntem Werkzeug | 200 | `-32602 Invalid params` |

### Werkzeuge

| Werkzeug | Rolle | Parameter |
| --- | --- | --- |
| `create_project` | web | name, description (optional) |
| `list_projects` | beide | keine |
| `create_task` | web | project, title, body, request_key |
| `list_tasks` | beide | status (optional), project (optional) |
| `get_task` | beide | task_id, claim_id (optional, nur lokal) |
| `claim_task` | lokal | project (optional) |
| `add_message` | beide | task_id, text, is_question (optional, nur lokal), claim_id (nur lokal) |
| `finish_task` | lokal | task_id, claim_id, ok, result |
| `cancel_task` | web | task_id |

`tools/call` liefert `content[0].text` mit JSON. Fehler der Werkzeuglogik (unbekanntes Projekt, falscher Status, ungültige `claim_id`, Text zu lang, falsche Rolle) kommen als Ergebnis mit `isError: true` und einer klaren Meldung im Text. Nur ein unbekannter Werkzeugname ist ein JSON-RPC-Fehler (`-32602`).

Regeln: `create_task` legt die Aufgabe sofort als `open` an (gleicher `request_key` liefert die vorhandene Aufgabe). `claim_task` sperrt die Zeile (`FOR UPDATE SKIP LOCKED`) und wählt die älteste offene Aufgabe. Jeder Aufruf des lokalen Agenten mit gültiger `claim_id` (`get_task`, `add_message`, `finish_task`) verlängert die Sperre. Läuft die Sperre ab, geht die Aufgabe zurück auf `open`; nach `max_attempts` Versuchen wird sie `failed`. `add_message` mit `is_question: true` setzt `question` und gibt die Sperre frei; eine Antwort des Web-Agenten öffnet wieder auf `open`. `cancel_task` geht in `open`, `claimed` und `question`.

### 6. Worker auf dem lokalen Rechner (cron)

Der Worker liegt in `worker/` und läuft unter Linux als normaler Benutzer, ohne sudo.

| Datei | Zweck |
| --- | --- |
| `check.sh` | Läuft jede Minute. Sperrt sich mit `flock`, fragt offene Aufgaben ab, claimt eine, startet den Agenten im Arbeitsordner mit Zeitlimit, prüft auf Rückfrage und schickt das Ergebnis mit `finish_task` zurück. |
| `config.example.env` | Vorlage für `config.env` (Server-URL, Token der Rolle `lokal`, Arbeitsordner, Agent-Kommando, Zeitlimit, Logdatei). `config.env` legt jeder selbst an und füllt sie aus; sie ist in `.gitignore`. |
| `prompt.txt` | Fester Prompt mit Platzhaltern `{{TASK_ID}}`, `{{CLAIM_ID}}`, `{{TASK_TITLE}}`, `{{TASK_BODY}}`, `{{TASK_MESSAGES}}` (bisheriger Nachrichtenverlauf), `{{MESSAGE_CMD}}`. |
| `board.sh` | Helfer für den Agenten, um eine Rückfrage zu stellen. |
| `lib.sh` | Gemeinsame Funktionen (MCP-Aufruf, JSON, Log). |

Voraussetzungen (auf Debian 12 vorhanden): `bash`, `curl`, `python3`, `timeout` (coreutils), `flock` (util-linux).

Einrichtung:

1. Ordner auf den lokalen Rechner kopieren, z. B. nach `/home/benutzer/agent-board/worker`.
2. `cp config.example.env config.env` und dann `config.env` ausfüllen: `BOARD_URL` (endet auf `/mcp.php`, z. B. `https://formhabr.com/ai-messages/mcp.php`), `BOARD_TOKEN` (Token mit Rolle `lokal`), `WORK_DIR` (fester Arbeitsordner), `AGENT_CMD` (z. B. `opencode run`, ein anderes CLI oder ein eigenes Skript), `AGENT_TIMEOUT` in Sekunden, `LOG_FILE`, `PATH` (muss den Agenten enthalten, cron hat einen kleinen PATH).
3. `chmod 600 config.env` (das Token steht drin). `check.sh` und `board.sh` bleiben ausführbar (`chmod +x`).
4. Test von Hand: `./check.sh; echo $?`. Bei leerem Board kommt Exit-Code 0 und keine neue Logzeile.
5. Cron eintragen (`crontab -e`):

```cron
* * * * * /home/benutzer/agent-board/worker/check.sh
```

Ablauf eines Laufs: offene Aufgaben abfragen → `claim_task` → `get_task` mit `claim_id` (Nachrichtenverlauf holen, Sperre verlängern) → Prompt bauen → Agent starten (`AGENT_CMD "<prompt>"`, Arbeitsverzeichnis `WORK_DIR`, Zeitlimit mit `timeout`) → Status prüfen → `finish_task`. Der Prompt enthält den bisherigen Verlauf, damit der Agent nach einer Rückfrage die Antwort sieht. Jede Zeile bekommt einen Zeitstempel in `LOG_FILE`. Die Ausgabe (stderr) des Agenten liegt in `WORK_DIR/runs/task-<id>-<zeit>.log`.

**Rückfrage**: Der Prompt erlaubt dem Agenten genau eine Frage mit `board.sh question <task_id> <claim_id> "Text"`. Das sendet `add_message` mit `is_question: true`, die Aufgabe geht auf `question` und die Sperre wird frei. `check.sh` sieht den Status `question` und beendet ohne `finish_task`. Antwortet der Web-Agent, geht die Aufgabe wieder auf `open`; der nächste Lauf claimt sie erneut (Versuch +1).

**Fehler** (jeder Fall steht im Log):

| Fall | Was passiert |
| --- | --- |
| Agent bricht ab (Exit ≠ 0) | `finish_task` mit `ok=false`, Ergebnis „Agent exited with code N.“, Aufgabe wird `failed` |
| Zeitlimit überschritten | Agent wird beendet (`timeout`), `finish_task` mit `ok=false`, Ergebnis „Time limit exceeded …“, Aufgabe wird `failed` |
| Agent liefert keine Ausgabe | `finish_task` mit `ok=false`, Aufgabe wird `failed` |
| Server nicht erreichbar | Logzeile „Server nicht erreichbar …“, Exit-Code 1, Aufgabe bleibt wie sie ist |
| Token ungültig | Logzeile „Token ungültig oder nicht erlaubt (HTTP 401)“, Exit-Code 1, Aufgabe bleibt wie sie ist |
| Aufgabe während des Laufs storniert | Kein `finish_task`, Aufgabe bleibt `cancelled` |
| Rückfrage gestellt | Kein `finish_task`, Aufgabe bleibt `question` |

Wird der Worker selbst mittendrin beendet (Strom weg, Netz weg), bleibt die Aufgabe `claimed`; nach Ablauf der Sperre geht sie auf dem Server zurück auf `open` und der nächste Lauf holt sie wieder.

### 7. Web-Agent anbinden (opencode)

Der Web-Agent (opencode im Paperclip-Container) nutzt den Server als Remote-MCP-Server mit festem Header, ohne OAuth. Er braucht ein Token mit Rolle `web`. Echte Tokens gehören nicht in diese Doku und nicht ins Repository.

Eintrag in `opencode.json` (Projektordner) bzw. `~/.config/opencode/opencode.json` (Container):

```json
{
  "$schema": "https://opencode.ai/config.json",
  "mcp": {
    "agent-board": {
      "type": "remote",
      "url": "https://formhabr.com/ai-messages/mcp.php",
      "enabled": true,
      "headers": {
        "Authorization": "Bearer DEIN-WEB-TOKEN"
      }
    }
  }
}
```

Hinweise:

- Das Token besser über die Umgebung setzen und in der Datei nur referenzieren: `"Authorization": "Bearer {env:AGENT_BOARD_TOKEN}"`. Dann kann die Datei im Repo liegen.
- opencode 2 legt die Server unter `mcp.servers` ab (ein Objekt mit den Server-Einträgen) und nutzt `"oauth": false` sowie `"disabled"` statt `"enabled"`. `type`, `url` und `headers` bleiben gleich:

```json
{
  "mcp": {
    "servers": {
      "agent-board": {
        "type": "remote",
        "url": "https://formhabr.com/ai-messages/mcp.php",
        "oauth": false,
        "headers": { "Authorization": "Bearer {env:AGENT_BOARD_TOKEN}" }
      }
    }
  }
}
```

- Der Server spricht 2025-06-18 (`initialize`) und 2026-07-28. opencode wählt die Fassung selbst; bei opencode 2 lässt sich mit `"protocol": "2026-07-28"` (oder `"legacy"`) festlegen.
- Nach dem Neustart von opencode stehen die Werkzeuge `create_project`, `list_projects`, `create_task`, `list_tasks`, `get_task`, `add_message`, `cancel_task` zur Verfügung. `claim_task` und `finish_task` gehen nur mit der Rolle `lokal`.

**Kompletter Durchlauf per curl mit dem web-Token** (Projekt, Aufgabe, Lesen, Nachricht, Liste):

```bash
WEB_TOKEN="DEIN-WEB-TOKEN"
URL="https://formhabr.com/ai-messages/mcp.php"
VERSION="2026-07-28"

# Hülle für tools/call: mcp <id> <werkzeug> <argumente-als-json>
mcp() {
  curl -s "$URL" \
    -H "Authorization: Bearer $WEB_TOKEN" \
    -H "Content-Type: application/json" \
    -H "Accept: application/json, text/event-stream" \
    -H "MCP-Protocol-Version: $VERSION" \
    -H "Mcp-Method: tools/call" \
    -H "Mcp-Name: $2" \
    -d "{\"jsonrpc\":\"2.0\",\"id\":$1,\"method\":\"tools/call\",\"params\":{\"name\":\"$2\",\"arguments\":$3,\"_meta\":{\"io.modelcontextprotocol/protocolVersion\":\"$VERSION\",\"io.modelcontextprotocol/clientCapabilities\":{}}}}"
  echo
}

mcp 1 create_project '{"name":"demo","description":"Kurzer Durchlauf"}'
mcp 2 create_task '{"project":"demo","title":"Demo-Aufgabe","body":"Bitte eine Datei anlegen.","request_key":"demo-1"}'
mcp 3 get_task '{"task_id":1}'
mcp 4 add_message '{"task_id":1,"text":"Bitte bis heute Abend."}'
mcp 5 list_tasks '{"project":"demo","status":"open"}'
```

Die `task_id` in Schritt 3 bis 5 ist die ID aus der Antwort von `create_task` (im Beispiel 1). Die Antwort steht in `result.content[0].text` als JSON.

---

## English

### Requirements

- PHP 8.3 (with `pdo_mysql`, `json`)
- MySQL 8 (InnoDB)
- HTTPS through your web server (aaPanel)

### 1. Create the database

```sql
CREATE DATABASE agent_board CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'agent_board'@'localhost' IDENTIFIED BY 'STRONG-PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE ON agent_board.* TO 'agent_board'@'localhost';
```

Load the tables:

```bash
mysql -u agent_board -p agent_board < schema.sql
```

### 2. Create tokens

```bash
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'          # the token
php -r 'echo password_hash("YOUR-TOKEN", PASSWORD_DEFAULT), PHP_EOL;'   # the hash
```

### 3. Create and fill in `config.php`

The repository only contains the template `config.example.php`. On the server run `cp config.example.php config.php`, then fill in `config.php` (it is in `.gitignore` and never pushed):

- `db`: host, port, database name, user, password.
- `tokens`: one entry per token with `name` (sender in messages), `role` (`web` or `lokal`) and `hash`.
- `view_password_hash`: password hash for `uebersicht.php`, or `null` (page disabled).
- `lease_minutes`, `max_attempts`, `max_text_length`: defaults are already set.
- `server_name`, `server_version`: shown as `serverInfo`.

Instead of editing `config.php`, you can add a `config.local.php` that returns only the keys that differ (see the German section for an example). Do not publish `config.local.php`.

### Files you create yourself (not in the repo)

These files are in `.gitignore` and never pushed: `config.php` (from `cp config.example.php config.php`), optional `config.local.php`, and `worker/config.env` (from `cp worker/config.example.env worker/config.env`). Logs (`*.log`), agent runs (`runs/`), work folders (`work/`) and test data are not in the repo either. Real tokens belong only in these local files, never in README, plan or commits.

### 3a. Overview page

`uebersicht.php` shows projects, tasks and messages. It is protected by a password: create a hash with `password_hash` (see the German section) and set it as `view_password_hash` in `config.php` or `config.local.php`. The page can only view and filter.

Layout: a header with the name and a logout button, filters for project and status, and project cards with colored status badges. Each task shows times, attempts and the result; the task body and the messages are in collapsible sections (`<details>`, no JavaScript). The layout is mobile first and works the same on desktop. Light and dark mode follow `prefers-color-scheme`. Everything is inline in `uebersicht.php`: no scripts, no CDNs, no web fonts, no external resources.

### 4. Set up the endpoint

Serve the project folder over HTTPS under the sub-folder `/ai-messages/` (base URL `https://formhabr.com/ai-messages/`). The MCP endpoint is `https://formhabr.com/ai-messages/mcp.php`, the overview page `https://formhabr.com/ai-messages/uebersicht.php`. All links, form targets and redirects are relative; the session cookie path is derived from the script path (`/ai-messages/`). There are no hard-coded paths from `/`, so another folder name works too. Make sure the `Authorization: Bearer ...` header reaches PHP (see the German section for Apache).

### 5. Test

Use the curl commands in the German section.

### Response summary

| Case | HTTP | Response |
| --- | --- | --- |
| `tools/list` (2026-07-28) | 200 | `result.resultType = "complete"`, `result.tools` with 9 tools |
| `tools/list` (2025-06-18) | 200 | `result.tools` with 9 tools |
| `initialize`, `ping` | 200 | legacy, `ping` returns `{}` |
| `notifications/initialized` | 202 | no body |
| Token missing or wrong | 401 | `-1000 Unauthorized` |
| Header does not match body | 400 | `-32020 HeaderMismatch` |
| Version not supported | 400 | `-32022 UnsupportedProtocolVersion` |
| `_meta` incomplete | 400 | `-32602 Invalid params` |
| Unknown method (2026-07-28) | 404 | `-32601 Method not found` |
| Not a POST request | 405 | `Allow: POST` |
| `tools/call` with unknown tool | 200 | `-32602 Invalid params` |

### Tools

See the German section for the tool table. `tools/call` returns `content[0].text` with JSON. Tool logic errors come back as a result with `isError: true` and a clear message; only an unknown tool name is a JSON-RPC error (`-32602`).

### 6. Worker on the local machine (cron)

The worker lives in `worker/` and runs on Linux as a normal user, without sudo.

- `check.sh`: runs every minute. Takes a `flock` lock, asks for open tasks, claims one, runs the agent in the work folder with a time limit, checks for a question and sends the result back with `finish_task`.
- `config.example.env`: template for `config.env` (server URL, token with role `lokal`, work folder, agent command, time limit, log file). Create your own `config.env` from it; it is in `.gitignore`.
- `prompt.txt`: fixed prompt with placeholders (`{{TASK_ID}}`, `{{CLAIM_ID}}`, `{{TASK_TITLE}}`, `{{TASK_BODY}}`, `{{TASK_MESSAGES}}`, `{{MESSAGE_CMD}}`). The prompt includes the message history so the agent sees answers to its questions.
- `board.sh`: helper for the agent to ask a question.
- `lib.sh`: shared helpers.

Requirements: `bash`, `curl`, `python3`, `timeout`, `flock`.

Setup: copy `worker/` to the local machine (e.g. `/home/user/agent-board/worker`), run `cp config.example.env config.env`, fill in `config.env`, run `chmod 600 config.env`, test with `./check.sh; echo $?`, then add the cron line:

```cron
* * * * * /home/user/agent-board/worker/check.sh
```

A question (via `board.sh question …`, which calls `add_message` with `is_question: true`) leaves the task in `question` and the run ends without `finish_task`. An answer moves the task back to `open` and the next run claims it again.

Errors (all in the log): agent exits with a non-zero code or hits the time limit or prints nothing → `finish_task` with `ok=false`, task becomes `failed`. Server unreachable or invalid token → log line, exit code 1, task untouched. Task cancelled during the run → no `finish_task`, task stays `cancelled`. If the worker dies mid-run, the lease expires and the server moves the task back to `open`.

### 7. Connect the web agent (opencode)

The web agent (opencode in the Paperclip container) uses the board as a remote MCP server with a fixed header, without OAuth. It needs a token with role `web`. Never put real tokens into docs or the repository.

Entry in `opencode.json` (project) or `~/.config/opencode/opencode.json` (container):

```json
{
  "$schema": "https://opencode.ai/config.json",
  "mcp": {
    "agent-board": {
      "type": "remote",
      "url": "https://formhabr.com/ai-messages/mcp.php",
      "enabled": true,
      "headers": {
        "Authorization": "Bearer DEIN-WEB-TOKEN"
      }
    }
  }
}
```

Notes:

- Better to keep the token in the environment and only reference it: `"Authorization": "Bearer {env:AGENT_BOARD_TOKEN}"`.
- opencode 2 puts the servers under `mcp.servers` and uses `"oauth": false` and `"disabled"` instead of `"enabled"`; `type`, `url` and `headers` stay the same. See the German section for that example.
- The server speaks 2025-06-18 (`initialize`) and 2026-07-28; opencode picks the version itself. In opencode 2 you can set `"protocol": "2026-07-28"` (or `"legacy"`).
- The complete curl walkthrough with the web token (create_project, create_task, get_task, add_message, list_tasks) is in the German section.
