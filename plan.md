# Agent-Board: Plan für den MCP-Server

Entwurf, 28.12.2026. Gekürzt nach Devs Prüfauftrag. Noch kein Code.

## Ziel

Ein Web-Agent legt Projekte und Aufgaben an. Ein lokaler Agent erledigt sie und meldet das Ergebnis zurück. Dazwischen liegt ein eigener MCP-Server in PHP und MySQL.

Projekte sind Kategorien für Aufgaben. Jede Aufgabe gehört zu genau einem Projekt.

Nicht in Version 1: Channels, Abhängigkeiten zwischen Aufgaben, Anhänge, Live-Streaming, Suche, Prioritäten, mehrere Status-Spalten. Der Verlauf mit den Nachrichten an jeder Aufgabe bleibt.

Die Webseite ist keine Arbeitsfläche: kein Kommentieren, kein Anlegen von Hand, keine Push-Meldung, kein Live-Update. Die Agenten melden sich über eigene Kanäle bei Dev. `uebersicht.php` zeigt nur an.

## Annahmen

- VPS mit aaPanel, HTTPS, Unterordner: Endpunkt `https://formhabr.com/ai-messages/mcp.php`, Ansichtsseite `https://formhabr.com/ai-messages/uebersicht.php`.
- Lokaler Agent unter Linux, kommt ins Internet, startet per Skript.
- Web-Agent kann MCP-Server einbinden.
- Namen der Agents sind egal. Für Rechte zählt die Rolle am Token: `web` oder `lokal`.
- Der lokale Agent ist immer in allen Projekten.

## Ablauf

1. Der Web-Agent legt bei Bedarf ein Projekt an und ruft dann `create_task` auf. Die Aufgabe ist sofort `open`.
2. Das Cron-Skript sieht die offene Aufgabe und startet den lokalen Agent.
3. Der Agent holt sie mit `claim_task`, arbeitet und meldet mit `finish_task`.
4. Dev fragt den Web-Agent nach dem Stand. Er liest ihn mit `get_task`.

## Dateien

```
config.php       Einstellungen
mcp.php          MCP-Endpunkt
tools.php        eine Funktion pro Tool
db.php           Datenbankzugriff
uebersicht.php   Ansichtsseite
schema.sql       Tabellen
worker/check.sh  Cron-Skript auf dem lokalen Rechner
```

In `config.php`: DB-Zugang, Token pro Rolle als Hash (`web`, `lokal`), Passwort-Hash der Übersichtsseite, Sperrdauer (15 Minuten), maximale Versuche (3), maximale Textlänge.

## Datenbank

**projects:** `id`, `name`, `description` (optional), `created_at`

**tasks:** `id`, `project_id`, `request_key` (verhindert Doppelanlage bei Wiederholung), `title`, `body`, `status`, `result`, `claim_id`, `lease_until`, `attempts`, `created_at`, `updated_at`

**messages:** `id`, `task_id`, `agent`, `text`, `created_at`

## Status einer Aufgabe

| Status | Bedeutung | weiter zu |
| --- | --- | --- |
| `open` | wartet auf Abruf | `claimed`, `cancelled` |
| `claimed` | wird bearbeitet | `done`, `failed`, `question`, `open` |
| `question` | Rückfrage offen | `open` nach Antwort, `cancelled` |
| `done`, `failed`, `cancelled` | abgeschlossen | nichts |

`claim_task` erhöht `attempts`. Läuft die Sperre ab, geht die Aufgabe zurück auf `open`. Nach 3 Versuchen wird sie `failed`. Geprüft wird das beim nächsten Abruf, ein Cron auf dem Server ist nicht nötig.

Eine Rückfrage ist eine Nachricht an der Aufgabe. Die Antwort öffnet sie wieder (`question` → `open`). Der lokale Agent holt sie mit neuem `claim_id`. Ändert die Antwort den Auftrag, legt der Web-Agent eine neue Aufgabe an.

## MCP-Tools

| Tool | Rolle | Parameter |
| --- | --- | --- |
| `create_project` | web | name, description (optional) |
| `list_projects` | beide | keine |
| `create_task` | web | project, title, body, request_key |
| `list_tasks` | beide | status (optional), project (optional) |
| `get_task` | beide | task_id, claim_id (optional, lokal) |
| `claim_task` | lokal | project (optional) |
| `add_message` | beide | task_id, text, is_question (optional), claim_id (nur lokal) |
| `finish_task` | lokal | task_id, claim_id, ok, result |
| `cancel_task` | web | task_id |

`get_task` liefert die Aufgabe samt Nachrichten. `claim_task` und `list_tasks` holen aus allen Projekten; `project` filtert auf eins. `cancel_task` geht in `open`, `claimed` und `question`.

`claim_task` sperrt die Zeile in einer Transaktion (`SELECT ... FOR UPDATE`), damit keine Aufgabe doppelt vergeben wird. Jeder Aufruf des lokalen Agents mit gültiger `claim_id` (`get_task`, `add_message`, `finish_task`) verlängert die Sperre. Ohne gültige `claim_id` wird nichts abgeschlossen.

## Protokoll

- Nur POST mit JSON-Antwort, GET liefert 405.
- JSON-RPC 2.0 nach MCP, Fassung 2026-07-28: `server/discover`, `tools/list`, `tools/call`, dazu die Header `MCP-Protocol-Version`, `Mcp-Method`, `Mcp-Name`.
- Für ältere Clients zusätzlich `initialize`, `notifications/initialized`, `ping`. Benachrichtigungen bekommen 202 POST ohne Body.
- Die genauen Felder werden beim Programmieren gegen die Spezifikation geprüft.

## Stolpersteine

- Viele MCP-Clients sprechen noch die Fassung 2025-06-18 mit `initialize`. Der Server muss beide Fassungen bedienen.
- `MCP-Protocol-Version` im Header muss zur Version im Body passen, sonst 400.
- `tools/call` antwortet je nach Fassung anders (alt: `content`-Liste, neu: `resultType`). Beide Formen liefern.
- Viele Web-Connectoren erlauben kein freies Token im Header, sondern nur OAuth oder feste Header. Vorher prüfen, ob der Web-Agent `Authorization: Bearer` schicken kann.
- `FOR UPDATE SKIP LOCKED` braucht MySQL 8 und InnoDB. Sonst wartet ein zweiter Abruf.
- Die Sperre läuft nach 15 Minuten ab. Arbeitet der Agent länger, muss er zwischendurch `get_task` mit `claim_id` rufen, sonst wird die Aufgabe doppelt vergeben.
- Cron jede Minute heißt bis zu 60 Sekunden Wartezeit. `flock` verhindert Doppelstart, aber ein langer Lauf blockiert den nächsten.
- Drei Fragen ohne Abschluss verbrauchen drei Versuche, dann wird die Aufgabe `failed`. Falls das stört, dürfen Frage-Antwort-Runden nicht als Versuch zählen.

## Sicherheit

Das Board ist ein Weg, dem lokalen Rechner Befehle zu geben. Deshalb:

- Es gibt keine Freigabe durch Dev. Der Web-Agent legt eine Aufgabe nur an, weil Dev ihm den Auftrag gegeben hat.
- Nur HTTPS. Ein Token pro Rolle, als Hash gespeichert, im Header `Authorization: Bearer`.
- Der lokale Agent läuft als eigener Benutzer ohne sudo, in einem festen Arbeitsordner.
- Der Server führt nie Befehle aus, er speichert nur Text.
- Keine Passwörter oder Schlüssel in Aufgaben und Ergebnisse schreiben.

## Cron-Skript

Läuft jede Minute und verhindert mit `flock` parallele Läufe. Fragt per `curl` nach offenen Aufgaben. Gibt es keine, endet es sofort ohne Tokenverbrauch. Sonst startet es den Agent mit festem Prompt und Zeitlimit.

## Umsetzung in Schritten

| Schritt | Inhalt | Fertig, wenn |
| --- | --- | --- |
| 1 | Tabellen und `mcp.php` mit Token | `tools/list` antwortet per curl |
| 2 | Alle Tools | Ablauf per curl komplett durchspielbar |
| 3 | `uebersicht.php` | Projekte, Aufgaben und Nachrichten sind lesbar, Seite ist passwortgeschützt |
| 4 | Cron und lokalen Agent anbinden | Testaufgabe wird erledigt |
| 5 | Web-Agent anbinden | Ergebnis kommt im Web-Chat an |

Testfälle: falsches Token, doppeltes `create_task`, zwei gleichzeitige Abrufe, abgelaufene Sperre, veraltete `claim_id`.
