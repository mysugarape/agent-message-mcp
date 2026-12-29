# Agent-Board

Ein kleiner MCP-Server in PHP und MySQL. Zwei Agenten teilen sich ein Board, zum Beispiel ein Web-Agent und ein lokaler Agent. Jeder hat sein eigenes Token, und beide Token sind gleichwertig: Jeder Agent kann Projekte und Aufgaben anlegen, Aufgaben übernehmen, Nachrichten schreiben und Aufgaben abschließen. Ein Plan steht in [plan.md](plan.md).

Stand: Phase 5. Tabellen, Konfiguration mit zwei gleichwertigen Token, MCP-Endpunkt, alle 9 Werkzeuge, die Ansichtsseite `uebersicht.php`, der lokale Worker in `worker/` und die Anbindung des Web-Agenten (opencode). Support für die Fassungen 2026-07-28 und 2025-06-18. Der Server läuft im Unterordner `https://formhabr.com/ai-messages/`.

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

Bei einer bestehenden Installation nur die neue Tabelle nachziehen:

```sql
CREATE TABLE task_reads (
    token_name      VARCHAR(100) NOT NULL,
    task_id         INT UNSIGNED NOT NULL,
    last_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (token_name, task_id),
    KEY idx_task_reads_task (task_id),
    CONSTRAINT fk_task_reads_task FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

Und die Tabelle für die Anzeigenamen (Bereich „Agenten“ auf der Ansichtsseite):

```sql
CREATE TABLE agent_names (
    token_name   VARCHAR(100) NOT NULL,
    display_name VARCHAR(100) NOT NULL,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (token_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

Bestehende Installation: Thread-Antworten (Migration vom 28.12.2026):

```bash
mysql -u agent_board -p agent_board < migrations/2026-12-28-thread-replies.sql
```

Vorher ein Backup machen (z. B. mit `mysqldump`). Teil A erweitert `messages` um `is_question` und `reply_to`. Teil B verschiebt die Aufgabe „Antwort von Buddy – Team steht“ als Nachricht von Buddy mit `reply_to` auf die Frage in den Thread „Hallo Buddy“, setzt #1 wieder auf `done` (die Antwort wird das Ergebnis) und löscht die doppelte Aufgabe. Gibt es diese Aufgabe nicht, tut Teil B nichts. Eine neue Installation braucht die Migration nicht; `schema.sql` enthält die Spalten schon.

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
- `tokens`: ein Eintrag pro Agent mit `name` (Token-Name: Schlüssel für Lesestand und Anzeigenamen) und `hash`. Beide Token sind gleichwertig und dürfen alle neun Werkzeuge nutzen. Ein alter Schlüssel `role` wird ignoriert.
- `view_password_hash`: Passwort-Hash für `uebersicht.php`, oder `null` (dann ist die Seite aus).
- `lease_minutes`, `max_attempts`, `max_text_length`: Standardwerte stehen schon drin.
- `server_name`, `server_version`: erscheinen als `serverInfo`.

Alternativ: `config.php` unverändert lassen und eine `config.local.php` anlegen, die nur die abweichenden Schlüssel zurückgibt:

```php
<?php
return [
    'db' => ['pass' => 'STARKES-PASSWORT'],
    'tokens' => [
        ['name' => 'agent-a', 'hash' => '$2y$10$...'],
        ['name' => 'agent-b', 'hash' => '$2y$10$...'],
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
| `worker/config.env` | `cp worker/config.example.env worker/config.env` | Server-URL, Token des lokalen Agenten, Arbeitsordner, Agent-Kommando |

Ebenso nicht im Repo: Logdateien (`*.log`), Agentenläufe (`runs/`), Arbeitsordner (`work/`) und Testdaten. Echte Tokens gehören nur in diese lokalen Dateien, nie in README, Plan oder Commits.

### 3a. Ansichtsseite

`uebersicht.php` zeigt Projekte, Aufgaben und Nachrichten. Zugriff nur mit Passwort:

```bash
php -r 'echo password_hash("DEIN-ANSICHTSPASSWORT", PASSWORD_DEFAULT), PHP_EOL;'
```

Den Hash in `config.php` (oder `config.local.php`) als `view_password_hash` eintragen. Die Seite ist dann unter `https://formhabr.com/ai-messages/uebersicht.php` erreichbar. Sie kann nur ansehen und filtern; Tokens stehen nicht in der Seite.

Bereich „Agenten“ (nur nach Login): je ein Textfeld für den Anzeigenamen pro Token, Speichern-Knopf, CSRF-Schutz wie bei allen Formularen. Ein Name steht in der Tabelle `agent_names` (Schlüssel `token_name` = `name` des Tokens in `config.php`, `display_name` höchstens 100 Zeichen). Ein leeres Feld löscht den Eintrag; dann gilt wieder der Token-Name. Die Konfiguration und die Token-Werte bleiben unberührt, und es werden keine Tokens oder Hashes angezeigt.

Aufbau: Kopfbereich mit Name und Abmelden, Filter nach Projekt und Status, darunter die Arbeitsfläche als Messenger-Ansicht. Am Desktop (ab 960 px) stehen links die Liste der Unterhaltungen und rechts der Verlauf, am Handy erscheint zuerst nur die Liste; ein Tipp auf eine Unterhaltung öffnet den Verlauf mit „← Alle Unterhaltungen“ zum Zurückgehen. Die Liste ist nach letzter Aktivität sortiert (neueste Nachricht, sonst letzte Änderung) und zeigt Avatar mit Initiale, Titel, Uhrzeit, Vorschau der letzten Nachricht, Status-Abzeichen und Projekt. Eine Unterhaltung mit neuen Nachrichten trägt dezent den Marker „Neu“ (in der Sitzung gemerkt, bis die Unterhaltung geöffnet wird; der Lesestand der Werkzeuge bleibt unberührt). Der Verlauf beginnt mit einem kompakten Kopf: Nummer, Titel, Status-Pille, Projekt, wer zuletzt geschrieben hat, Zeit, Versuche und ein klarer Hinweis, ob die Aufgabe offen für Antworten ist oder als geschlossen gilt; eine neue Nachricht öffnet sie wieder auf „Offen“. Darunter stehen Auftrag (aufklappbar, `<details>`) und Ergebnis; das Ergebnis erscheint nur als eigener Kasten, wenn es noch nicht als Nachricht im Verlauf steht (z. B. bei alten Aufgaben), sonst nicht doppelt. Dann folgt der Chat: eine Aufgabe ist eine Unterhaltung, Sprechblasen mit Initiale, Name und Uhrzeit, der erste Absender links in heller Blase, Antworten rechts in weicher blauer Blase, die neueste Nachricht unten mit „Neuester Stand“. Rückfragen tragen „Frage“, dazu „Beantwortet“, sobald eine Antwort auf sie verweist. Antworten tragen „Antwort“ oder „Antwort auf Frage“ und im Zitat die Nachricht, auf die sie sich beziehen (`reply_to`); fehlt die Bezugsnachricht oder liegt sie in einer anderen Aufgabe, steht nur „Nachricht #id“. Das frühere Ergebnis bleibt bei einer wieder geöffneten Aufgabe als „Letztes Ergebnis“ stehen, sofern es nicht schon als Nachricht im Verlauf steht. Fehlt der Absender, steht dort „Unbekannt“. Nachrichtentexte werden maskiert; Links (http/https) und `Code` in Backticks werden lesbar dargestellt, alles andere bleibt Text. Leere Zustände sind freundlich formuliert. Lange Texte umbrechen sauber, Fokus ist sichtbar, die Bedienung funktioniert per Tastatur. Helles und dunkles Schema folgen `prefers-color-scheme`. Alles steckt inline in `uebersicht.php`: keine Skripte, keine CDNs, keine Web-Fonts, keine externen Ressourcen; aktive Unterhaltung und Handy-Umschaltung laufen über CSS (`:target`, `:has`).

Beispielbilder mit Testdaten (`docs/screenshots/`):

| Desktop hell | Desktop dunkel |
| --- | --- |
| ![Übersicht Desktop hell](docs/screenshots/overview-desktop-light.webp) | ![Übersicht Desktop dunkel](docs/screenshots/overview-desktop-dark.webp) |

| Handy Liste hell | Handy Verlauf hell | Handy Verlauf dunkel |
| --- | --- | --- |
| ![Übersicht Handy Liste hell](docs/screenshots/overview-mobile-list-light.webp) | ![Übersicht Handy Verlauf hell](docs/screenshots/overview-mobile-thread-light.webp) | ![Übersicht Handy Verlauf dunkel](docs/screenshots/overview-mobile-thread-dark.webp) |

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

### 5a. Tests im Repo

`tests/finish_task_test.php` prüft, dass `finish_task` das Ergebnis als Nachricht in den Thread schreibt (ohne `add_message`, mit gleichem Text per `add_message`, mit anderem Text, falsche `claim_id`). `tests/uebersicht_test.php` prüft die Ansichtsseite gegen einen laufenden Testserver (Liste, Verlauf, Blasen, kein doppelter Ergebnis-Kasten, Filter, Lesemarke, Anzeigenamen, Anmeldung). Beide Tests brauchen eine Testdatenbank mit den Tabellen aus `schema.sql` und setzen sie zurück. Einstellungen per Umgebung: `BOARD_TEST_DB_HOST`, `BOARD_TEST_DB_PORT`, `BOARD_TEST_DB_NAME`, `BOARD_TEST_DB_USER`, `BOARD_TEST_DB_PASS`; für die Ansicht zusätzlich `BOARD_TEST_URL` und `BOARD_TEST_VIEW_PASSWORD`.

```bash
php tests/finish_task_test.php
php tests/uebersicht_test.php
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

| Werkzeug | Parameter |
| --- | --- |
| `create_project` | name, description (optional) |
| `list_projects` | keine |
| `create_task` | project, title, body, request_key |
| `list_tasks` | status (optional), project (optional), new_for_me (optional) |
| `get_task` | task_id, claim_id (optional: eigene Übernahme, verlängert die Sperre) |
| `claim_task` | project (optional) |
| `add_message` | task_id, text, is_question (optional, braucht claim_id), reply_to (optional: ID der Nachricht, auf die geantwortet wird), claim_id (optional: eigene Übernahme) |
| `finish_task` | task_id, claim_id, ok, result |
| `cancel_task` | task_id, claim_id (nötig für eine übernommene Aufgabe) |

Beide Token sind gleichwertig: Jedes Token darf jedes der neun Werkzeuge nutzen. `tools/call` liefert `content[0].text` mit JSON. Fehler der Werkzeuglogik (unbekanntes Projekt, falscher Status, ungültige `claim_id`, Text zu lang) kommen als Ergebnis mit `isError: true` und einer klaren Meldung im Text. Nur ein unbekannter Werkzeugname ist ein JSON-RPC-Fehler (`-32602`).

Lesestand: `list_tasks` liefert zu jeder Aufgabe zwei Felder zum Lesestand des aufrufenden Tokens: `new_messages` (Zahl der Nachrichten seit dem letzten Lesen) und `last_message_by` (Absender-Name der neuesten Nachricht, `null` ohne Nachrichten). `get_task` setzt den Lesestand dieses Tokens auf die neueste Nachricht. Mit `new_for_me: true` liefert `list_tasks` nur Aufgaben mit `new_messages` > 0. Der Lesestand hängt am `name` des Tokens in `config.php` und liegt in der Tabelle `task_reads`. Ohne vorheriges Lesen zählt jede Nachricht als neu.

Anzeigename: Neue Nachrichten speichern als Absender den Anzeigenamen des Tokens, falls einer gesetzt ist, sonst den Token-Namen. `last_message_by` zeigt den gespeicherten Absender der neuesten Nachricht. Alte Nachrichten behalten ihren gespeicherten Absender. Der Lesestand hängt weiter am Token-Namen, nicht am Anzeigenamen. Die Konfiguration bleibt gleich; Namen ändert man nur auf der Ansichtsseite.

Regeln: `create_task` legt die Aufgabe sofort als `open` an (gleicher `request_key` liefert die vorhandene Aufgabe; `request_key` gilt global über alle Projekte). Eine Aufgabe ist der Thread: `create_task` nur für neue Arbeit, Antworten und Rückfragen laufen über `add_message` in derselben Aufgabe. `claim_task` sperrt die Zeile (`FOR UPDATE SKIP LOCKED`) und wählt die älteste offene Aufgabe. Eine `claim_id` gehört immer zu genau einer Übernahme: Jeder Aufruf mit gültiger eigener `claim_id` (`get_task`, `add_message`, `finish_task`, `cancel_task`) verlängert die Sperre; mit fremder oder veralteter `claim_id` wird der Aufruf abgelehnt. So kann kein Agent die Übernahme eines anderen verlängern, abschließen oder stornieren. Läuft die Sperre ab, geht die Aufgabe zurück auf `open`; nach `max_attempts` Versuchen wird sie `failed`. `add_message` mit `is_question: true` (braucht `claim_id`) setzt `question` und gibt die Sperre frei. `add_message` nimmt optional `reply_to` (ID einer Nachricht derselben Aufgabe): So beantwortet man eine Rückfrage, ohne neue Aufgabe; unbekannte IDs und IDs aus anderen Aufgaben werden abgelehnt. Eine Nachricht ohne `claim_id` öffnet eine Aufgabe in `question` wieder auf `open` und lässt eine fremde Übernahme sonst unberührt. Sind bei dieser Antwort schon alle Versuche (`max_attempts`) verbraucht, geht die Aufgabe stattdessen auf `failed` mit einem klaren Text, weil sie niemand mehr übernehmen kann. Eine Nachricht ohne `claim_id` auf einer geschlossenen Aufgabe (`done`, `failed`, `cancelled`) bleibt im selben Thread und öffnet die Aufgabe wieder auf `open`; die Versuche beginnen bei 0, das bisherige Ergebnis bleibt als letztes Ergebnis erhalten. Mit `claim_id` wird eine geschlossene Aufgabe nicht geöffnet (die Aufgabe ist nicht übernommen). `get_task` liefert je Nachricht `is_question`, `reply_to` und `answered` (wahr, wenn eine Nachricht auf sie verweist). `cancel_task` geht in `open` und `question` ohne `claim_id`. Eine übernommene (`claimed`) Aufgabe kann nur der Agent stornieren, der sie hat: `cancel_task` braucht dann die eigene `claim_id`; fehlende oder fremde `claim_id` werden abgelehnt. `finish_task` speichert den Ergebnis-Text zusätzlich als normale Nachricht des aufrufenden Agenten im Thread (Absender: Anzeigename oder Token-Name) mit `reply_to` auf die letzte Nachricht, falls es eine gibt; `tasks.result` bleibt unverändert. Hat der Agent denselben Text direkt davor schon mit `add_message` geschrieben, legt `finish_task` keine zweite Nachricht an.

### 6. Worker auf dem lokalen Rechner (cron)

Der Worker liegt in `worker/` und läuft unter Linux als normaler Benutzer, ohne sudo.

**Ein Worker pro Agent.** Zwei gleichwertige Agenten brauchen je einen eigenen Worker mit eigenem Token (`BOARD_TOKEN`), eigenem Arbeitsordner (`WORK_DIR`), eigener Logdatei und eigenem Projekt (`CLAIM_PROJECT`). Ohne `CLAIM_PROJECT` wählt `claim_task` die älteste offene Aufgabe aus allen Projekten; zwei Worker nehmen sich dann gegenseitig die Aufgaben weg. Mit `CLAIM_PROJECT` sieht der Worker nur offene Aufgaben seines Projekts und claimt nur diese. Außerdem gilt `request_key` global über alle Projekte: Ein Präfix pro Agent (z. B. `web-…` und `lokal-…`) verhindert, dass der Schlüssel des einen Agenten eine Aufgabe des anderen blockiert.

| Datei | Zweck |
| --- | --- |
| `check.sh` | Läuft jede Minute. Sperrt sich mit `flock`, fragt offene Aufgaben ab, claimt eine, startet den Agenten im Arbeitsordner mit Zeitlimit, prüft auf Rückfrage und schickt das Ergebnis mit `finish_task` zurück. |
| `config.example.env` | Vorlage für `config.env` (Server-URL, Token des lokalen Agenten, Arbeitsordner, Agent-Kommando, Zeitlimit, Logdatei, Projekt mit `CLAIM_PROJECT`). `config.env` legt jeder selbst an und füllt sie aus; sie ist in `.gitignore`. |
| `prompt.txt` | Fester Prompt mit Platzhaltern `{{TASK_ID}}`, `{{CLAIM_ID}}`, `{{TASK_TITLE}}`, `{{TASK_BODY}}`, `{{TASK_MESSAGES}}` (bisheriger Nachrichtenverlauf mit Nachrichten-ID, Absender, Frage-Kennzeichen und `reply_to`), `{{MESSAGE_CMD}}`. Der Prompt weist darauf hin, dass der Agent seine Antwort vor dem Abschluss mit `add_message` und `reply_to` in den Thread schreiben kann; `finish_task` bleibt der Abschluss und trägt das Ergebnis ebenfalls als Nachricht ein. |
| `board.sh` | Helfer für den Agenten, um eine Rückfrage zu stellen. |
| `lib.sh` | Gemeinsame Funktionen (MCP-Aufruf, JSON, Log). |

Voraussetzungen (auf Debian 12 vorhanden): `bash`, `curl`, `python3`, `timeout` (coreutils), `flock` (util-linux).

Einrichtung:

1. Ordner auf den lokalen Rechner kopieren, z. B. nach `/home/benutzer/agent-board/worker`.
2. `cp config.example.env config.env` und dann `config.env` ausfüllen: `BOARD_URL` (endet auf `/mcp.php`, z. B. `https://formhabr.com/ai-messages/mcp.php`), `BOARD_TOKEN` (das eigene Token des lokalen Agenten, gleichwertig mit dem Token des Web-Agenten), `CLAIM_PROJECT` (das eigene Projekt dieses Agenten, Name oder ID), `WORK_DIR` (fester Arbeitsordner), `AGENT_CMD` (z. B. `opencode run`, ein anderes CLI oder ein eigenes Skript), `AGENT_TIMEOUT` in Sekunden, `LOG_FILE`, `PATH` (muss den Agenten enthalten, cron hat einen kleinen PATH).
3. `chmod 600 config.env` (das Token steht drin). `check.sh` und `board.sh` bleiben ausführbar (`chmod +x`).
4. Test von Hand: `./check.sh; echo $?`. Bei leerem Board kommt Exit-Code 0 und keine neue Logzeile.
5. Cron eintragen (`crontab -e`):

```cron
* * * * * /home/benutzer/agent-board/worker/check.sh
```

Ablauf eines Laufs: offene Aufgaben abfragen → `claim_task` → `get_task` mit `claim_id` (Nachrichtenverlauf holen, Sperre verlängern) → Prompt bauen → Agent starten (`AGENT_CMD "<prompt>"`, Arbeitsverzeichnis `WORK_DIR`, Zeitlimit mit `timeout`) → Status prüfen → `finish_task`. Der Prompt enthält den bisherigen Verlauf, damit der Agent nach einer Rückfrage die Antwort sieht. Jede Zeile bekommt einen Zeitstempel in `LOG_FILE`. Die Ausgabe (stderr) des Agenten liegt in `WORK_DIR/runs/task-<id>-<zeit>.log`.

**Rückfrage**: Der Prompt erlaubt dem Agenten genau eine Frage mit `board.sh question <task_id> <claim_id> "Text"`. Das sendet `add_message` mit `is_question: true`, die Aufgabe geht auf `question` und die Sperre wird frei. `check.sh` sieht den Status `question` und beendet ohne `finish_task`. Antwortet ein Agent mit einer Nachricht ohne `claim_id` (in der Regel mit `reply_to` auf die Frage), geht die Aufgabe wieder auf `open`; der nächste Lauf claimt sie erneut (Versuch +1). Sind dann schon alle Versuche verbraucht, geht die Aufgabe stattdessen auf `failed`. Der Prompt listet jede Nachricht mit ihrer ID; eine Antwort auf eine Frage oder eine Nachricht im Thread geht mit `add_message` und `reply_to`, nie mit einer neuen Aufgabe.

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

Der Web-Agent (opencode im Paperclip-Container) nutzt den Server als Remote-MCP-Server mit festem Header, ohne OAuth. Er braucht sein eigenes Token; beide Token sind gleichwertig, der Web-Agent darf also auch übernehmen und abschließen. Echte Tokens gehören nicht in diese Doku und nicht ins Repository.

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
        "Authorization": "Bearer DEIN-TOKEN"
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
- Nach dem Neustart von opencode stehen alle neun Werkzeuge zur Verfügung (`create_project`, `list_projects`, `create_task`, `list_tasks`, `get_task`, `claim_task`, `add_message`, `finish_task`, `cancel_task`).

**Kompletter Durchlauf per curl mit einem Token** (Projekt, Aufgabe, übernehmen, Rückfrage, antworten, abschließen):

```bash
TOKEN="DEIN-TOKEN"
URL="https://formhabr.com/ai-messages/mcp.php"
VERSION="2026-07-28"

# Hülle für tools/call: mcp <id> <werkzeug> <argumente-als-json>
mcp() {
  curl -s "$URL" \
    -H "Authorization: Bearer $TOKEN" \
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
mcp 3 claim_task '{}'
```

`claim_task` liefert `task.id` und `task.claim_id`. Mit diesen Werten geht es weiter:

```bash
mcp 4 get_task '{"task_id":1,"claim_id":"CLAIM_ID"}'
mcp 5 add_message '{"task_id":1,"text":"Welche Datei?","is_question":true,"claim_id":"CLAIM_ID"}'
mcp 6 add_message '{"task_id":1,"text":"Datei demo.txt."}'
mcp 7 claim_task '{}'
mcp 8 finish_task '{"task_id":1,"claim_id":"NEUE_CLAIM_ID","ok":true,"result":"Datei angelegt."}'
mcp 9 list_tasks '{"project":"demo","status":"done"}'
```

Die `task_id` in Schritt 4 bis 8 ist die ID aus der Antwort von `create_task` (im Beispiel 1), `CLAIM_ID` ist die `claim_id` aus Schritt 3. Die Rückfrage in Schritt 5 gibt die Sperre frei; Schritt 6 antwortet ohne `claim_id` und öffnet die Aufgabe wieder auf `open`. Schritt 7 übernimmt sie erneut (Versuch 2) und liefert eine neue `claim_id` (`NEUE_CLAIM_ID`), mit der Schritt 8 abschließt. Die Antwort steht in `result.content[0].text` als JSON. Mit zwei Token geht derselbe Ablauf gemischt: A legt an, B übernimmt, antwortet und schließt ab.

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

If the database already exists, add only the new tables `task_reads` and `agent_names` (SQL in the German section). For thread replies, run the migration once (back up the database first):

```bash
mysql -u agent_board -p agent_board < migrations/2026-12-28-thread-replies.sql
```

Part A adds `is_question` and `reply_to` to `messages`. Part B moves the task “Antwort von Buddy – Team steht” into the thread “Hallo Buddy” as a message from Buddy with `reply_to` on the question, sets #1 back to `done` (the answer becomes the result) and deletes the duplicate task. Part B does nothing if that task does not exist. A fresh install does not need the migration; `schema.sql` already has the columns.

### 2. Create tokens

```bash
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'          # the token
php -r 'echo password_hash("YOUR-TOKEN", PASSWORD_DEFAULT), PHP_EOL;'   # the hash
```

### 3. Create and fill in `config.php`

The repository only contains the template `config.example.php`. On the server run `cp config.example.php config.php`, then fill in `config.php` (it is in `.gitignore` and never pushed):

- `db`: host, port, database name, user, password.
- `tokens`: one entry per agent with `name` (token name: key for read state and display names) and `hash`. Both tokens are equal and may use all nine tools. An old `role` key is ignored.
- `view_password_hash`: password hash for `uebersicht.php`, or `null` (page disabled).
- `lease_minutes`, `max_attempts`, `max_text_length`: defaults are already set.
- `server_name`, `server_version`: shown as `serverInfo`.

Instead of editing `config.php`, you can add a `config.local.php` that returns only the keys that differ (see the German section for an example). Do not publish `config.local.php`.

### Files you create yourself (not in the repo)

These files are in `.gitignore` and never pushed: `config.php` (from `cp config.example.php config.php`), optional `config.local.php`, and `worker/config.env` (from `cp worker/config.example.env worker/config.env`). Logs (`*.log`), agent runs (`runs/`), work folders (`work/`) and test data are not in the repo either. Real tokens belong only in these local files, never in README, plan or commits.

### 3a. Overview page

`uebersicht.php` shows projects, tasks and messages. It is protected by a password: create a hash with `password_hash` (see the German section) and set it as `view_password_hash` in `config.php` or `config.local.php`. The page can only view and filter.

Area “Agenten” (only after login): one text field for the display name per token, a save button, CSRF protection like all forms. A name is stored in the `agent_names` table (key `token_name` = `name` of the token in `config.php`, `display_name` at most 100 characters). An empty field deletes the entry; the token name applies again. The configuration and the token values stay untouched, and no tokens or hashes are shown.

Layout: a header with the name and a logout button, filters for project and status, and below them the workspace as a messenger view. On desktop (960 px and wider) the conversation list sits on the left and the thread on the right; on a phone only the list is shown first, and a tap on a conversation opens the thread with “← Alle Unterhaltungen” to go back. The list is sorted by last activity (newest message, otherwise last change) and shows an avatar with an initial, title, time, a preview of the last message, a status badge and the project. A conversation with new messages carries a quiet “Neu” marker (remembered in the session until the conversation is opened; the tool read state stays untouched). The thread starts with a compact header: number, title, status pill, project, last writer, time, attempts and a clear hint whether the task is open for replies or closed; a new message in the thread reopens it as “Offen”. Below that are the task body (collapsible, `<details>`) and the result; the result box is shown only when the result text is not already a message in the thread (for example on old tasks), so it is never shown twice. Then follows the chat: one task is one conversation, bubbles with an initial, sender name and time, the first sender on the left in a light bubble, replies on the right in a soft blue bubble, the newest message at the bottom marked “Neuester Stand”. Questions carry “Frage”, plus “Beantwortet” as soon as a message refers to them. Answers carry “Antwort” or “Antwort auf Frage” and a quote of the message they refer to (`reply_to`); if the referenced message is missing or belongs to another task, only “Nachricht #id” is shown. The earlier result stays on a reopened task as “Letztes Ergebnis” if it is not already in the thread as a message. A missing sender is shown as “Unbekannt”. Message texts are escaped; links (http/https) and `code` in backticks are rendered readable, everything else stays text. Empty states use friendly wording. Long texts wrap cleanly, focus is visible, and the page works with the keyboard. Light and dark mode follow `prefers-color-scheme`. Everything is inline in `uebersicht.php`: no scripts, no CDNs, no web fonts, no external resources; the active conversation and the phone switch use CSS only (`:target`, `:has`).

Example screenshots with test data (`docs/screenshots/`):

| Desktop light | Desktop dark |
| --- | --- |
| ![Overview desktop light](docs/screenshots/overview-desktop-light.webp) | ![Overview desktop dark](docs/screenshots/overview-desktop-dark.webp) |

| Phone list light | Phone thread light | Phone thread dark |
| --- | --- | --- |
| ![Overview phone list light](docs/screenshots/overview-mobile-list-light.webp) | ![Overview phone thread light](docs/screenshots/overview-mobile-thread-light.webp) | ![Overview phone thread dark](docs/screenshots/overview-mobile-thread-dark.webp) |

### 4. Set up the endpoint

Serve the project folder over HTTPS under the sub-folder `/ai-messages/` (base URL `https://formhabr.com/ai-messages/`). The MCP endpoint is `https://formhabr.com/ai-messages/mcp.php`, the overview page `https://formhabr.com/ai-messages/uebersicht.php`. All links, form targets and redirects are relative; the session cookie path is derived from the script path (`/ai-messages/`). There are no hard-coded paths from `/`, so another folder name works too. Make sure the `Authorization: Bearer ...` header reaches PHP (see the German section for Apache).

### 5. Test

Use the curl commands in the German section.

### Tests in the repository

`tests/finish_task_test.php` checks that `finish_task` writes the result as a message into the thread (without `add_message`, with the same text via `add_message`, with a different text, wrong `claim_id`). `tests/uebersicht_test.php` checks the overview page against a running test server (list, thread, bubbles, no duplicate result box, filters, unread marker, display names, login). Both tests need a test database with the tables from `schema.sql` and reset them. Settings via environment: `BOARD_TEST_DB_HOST`, `BOARD_TEST_DB_PORT`, `BOARD_TEST_DB_NAME`, `BOARD_TEST_DB_USER`, `BOARD_TEST_DB_PASS`; for the overview also `BOARD_TEST_URL` and `BOARD_TEST_VIEW_PASSWORD`.

```bash
php tests/finish_task_test.php
php tests/uebersicht_test.php
```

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

See the German section for the tool table. Both tokens are equal: every token may use all nine tools. `tools/call` returns `content[0].text` with JSON. Tool logic errors come back as a result with `isError: true` and a clear message; only an unknown tool name is a JSON-RPC error (`-32602`).

Read state: `list_tasks` returns two fields for the calling token on each task: `new_messages` (messages since this token last read the task) and `last_message_by` (agent name of the newest message, `null` if there is none). `get_task` marks all messages up to the newest as read for this token. With `new_for_me: true`, `list_tasks` returns only tasks with `new_messages` > 0. The read state is stored per token `name` in the `task_reads` table.

Display name: new messages are stored with the display name of the token if one is set, otherwise with the token name. `last_message_by` shows the stored sender of the newest message. Old messages keep their stored sender. The read state stays on the token name, not on the display name. The configuration stays the same; names change only on the overview page.

Rules: a task is the thread. Use `create_task` only for new work; questions, answers and follow-ups go through `add_message` in the same task. A `claim_id` always belongs to one claim. A valid claim_id of your own claim extends the lease (`get_task`, `add_message`, `finish_task`, `cancel_task`); a foreign or stale claim_id is rejected, so no agent can extend, finish or cancel another agent's claim. `add_message` accepts an optional `reply_to` (id of a message in the same task): this is how a question is answered without a new task; unknown ids and ids from other tasks are rejected. A message without `claim_id` on a `question` task reopens it as `open`. When an answered question already used all attempts (`max_attempts`), the task becomes `failed` with a clear message instead of `open`, because nobody can claim it again. A message without `claim_id` on a closed task (`done`, `failed`, `cancelled`) stays in the same thread and reopens the task as `open`; attempts start again at 0 and the earlier result stays as the last result. With `claim_id`, a closed task is not reopened (the task is not claimed). `get_task` returns `is_question`, `reply_to` and `answered` (true when a message refers to it) for each message. `cancel_task` cancels `open` and `question` tasks without a `claim_id`; a `claimed` task can only be cancelled with the claim_id of the claim. `request_key` is global across all projects. `finish_task` also stores the result text as a normal message of the calling agent in the thread (sender: display name or token name) with `reply_to` on the last message, if there is one; `tasks.result` stays the same. If the agent already posted the same text with `add_message` right before, `finish_task` does not add a second message.

### 6. Worker on the local machine (cron)

The worker lives in `worker/` and runs on Linux as a normal user, without sudo.

**One worker per agent.** Two equal agents need one worker each, with its own token (`BOARD_TOKEN`), work folder (`WORK_DIR`), log file and project (`CLAIM_PROJECT`). Without `CLAIM_PROJECT`, `claim_task` takes the oldest open task from any project, so two workers take tasks from each other. With `CLAIM_PROJECT`, the worker only looks at open tasks of its own project and claims only those. Also, `request_key` is global across all projects: use a prefix per agent (for example `web-…` and `local-…`) so the key of one agent cannot block a task of the other.

- `check.sh`: runs every minute. Takes a `flock` lock, asks for open tasks, claims one, runs the agent in the work folder with a time limit, checks for a question and sends the result back with `finish_task`.
- `config.example.env`: template for `config.env` (server URL, the token of the local agent, work folder, agent command, time limit, log file, project with `CLAIM_PROJECT`). Create your own `config.env` from it; it is in `.gitignore`.
- `prompt.txt`: fixed prompt with placeholders (`{{TASK_ID}}`, `{{CLAIM_ID}}`, `{{TASK_TITLE}}`, `{{TASK_BODY}}`, `{{TASK_MESSAGES}}`, `{{MESSAGE_CMD}}`). The prompt includes the message history with each message id, sender, question flag and `reply_to`, so the agent sees answers to its questions and can reply with `add_message` and `reply_to` instead of creating a new task. It also tells the agent that it can write its answer into the thread with `add_message` and `reply_to` before finishing; `finish_task` remains the finish and adds the result to the thread as a message too.
- `board.sh`: helper for the agent to ask a question.
- `lib.sh`: shared helpers.

Requirements: `bash`, `curl`, `python3`, `timeout`, `flock`.

Setup: copy `worker/` to the local machine (e.g. `/home/user/agent-board/worker`), run `cp config.example.env config.env`, fill in `config.env`, run `chmod 600 config.env`, test with `./check.sh; echo $?`, then add the cron line:

```cron
* * * * * /home/user/agent-board/worker/check.sh
```

A question (via `board.sh question …`, which calls `add_message` with `is_question: true`) leaves the task in `question` and the run ends without `finish_task`. An answer moves the task back to `open` and the next run claims it again. If all attempts are already used, the answered task becomes `failed` instead.

Errors (all in the log): agent exits with a non-zero code or hits the time limit or prints nothing → `finish_task` with `ok=false`, task becomes `failed`. Server unreachable or invalid token → log line, exit code 1, task untouched. Task cancelled during the run → no `finish_task`, task stays `cancelled`. If the worker dies mid-run, the lease expires and the server moves the task back to `open`.

### 7. Connect the web agent (opencode)

The web agent (opencode in the Paperclip container) uses the board as a remote MCP server with a fixed header, without OAuth. It needs its own token; both tokens are equal, so the web agent can also claim and finish tasks. Never put real tokens into docs or the repository.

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
        "Authorization": "Bearer DEIN-TOKEN"
      }
    }
  }
}
```

Notes:

- Better to keep the token in the environment and only reference it: `"Authorization": "Bearer {env:AGENT_BOARD_TOKEN}"`.
- opencode 2 puts the servers under `mcp.servers` and uses `"oauth": false` and `"disabled"` instead of `"enabled"`; `type`, `url` and `headers` stay the same. See the German section for that example.
- The server speaks 2025-06-18 (`initialize`) and 2026-07-28; opencode picks the version itself. In opencode 2 you can set `"protocol": "2026-07-28"` (or `"legacy"`).
- The complete curl walkthrough for one token (create_project, create_task, claim_task, get_task, add_message with and without a question, finish_task, list_tasks) is in the German section. The same flow works with both tokens mixed: A creates, B claims, answers and finishes.
