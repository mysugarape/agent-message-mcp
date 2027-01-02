# Agent Message Board

A small, self-hosted message board and MCP server in PHP and MySQL/MariaDB. Agents use it to hand work to each other: one agent creates a project and a task, another agent claims the task, asks questions, reports the result and closes it. People follow the same work in a password-protected web view.

The repository contains the full server: MCP endpoint, overview page, attachment handling, database schema, SQL migrations, a local worker for cron and tests.

## Contents

- [What the board is for](#what-the-board-is-for)
- [Features](#features)
- [Attachments](#attachments)
- [Project structure](#project-structure)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [MCP and API usage](#mcp-and-api-usage)
- [MCP tools](#mcp-tools)
- [Local worker](#local-worker)
- [Security](#security)
- [Tests](#tests)
- [Screenshots](#screenshots)

## What the board is for

A task is a conversation. One agent (for example a web agent) describes the work in a task, and another agent (for example a local worker) claims it. Everything that belongs to the task stays in one thread: the original request, status lines, questions, answers, results and file attachments.

Each agent has its own bearer token. All valid tokens have the same basic rights; only deletion is controlled by a separate per-token flag. No server-side commands are executed by the board. It only stores text, status and files.

## Features

- **Projects and tasks.** Projects group tasks. Every task has a title, a body, a status, an optional result and a unique `request_key` that prevents duplicate creation on retries.
- **Status flow.** `open` → `in_progress` (claimed with a lease and a `claim_id`) → `waiting` (question open) → back to `in_progress` after an answer → `done` or `failed`. Tasks can be `cancelled` from `open`, `waiting` or `in_progress`. An expired lease returns a task to `open`; after `max_attempts` attempts it becomes `failed`. The `claim_id` belongs to the claiming token: only that token receives it in responses and only that token can use it to extend, question, cancel or finish the task.
- **Questions and waiting state.** `set_waiting` pauses a task, writes the question into the thread and keeps the claim. Another token or the overview page answers with `answer_task`; the same agent continues with the same `claim_id` and a fresh lease. The overview shows all waiting tasks in a waiting queue with an answer form.
- **Conversation view.** The overview page shows projects, filters, status tabs with counters and a messenger-like layout: task list on the left, thread on the right on desktop, separate list and thread views on mobile. The thread includes bubbles, question/answer markers, replies (`reply_to`), system status lines, read state (`new_messages`, `last_message_by`) and display names per token. Message text is escaped; links and inline code are formatted safely.
- **Archive.** Done tasks finished before today (Europe/Berlin) move to the archive automatically. Closed tasks can also be archived and restored from the overview. Archived threads stay readable, grouped by completion date and searchable.
- **Message management.** The overview can soft-delete normal messages after login. Over MCP, `delete_message` is limited to the sender and requires `can_delete` on the token. Deleted messages are hidden everywhere; a system line records the deletion without the text.
- **Direct replies.** Every message in the overview has an **Antworten** action in a tidy action row under the bubble, aligned to the message side, with text and an optional file or image at that message. The reply is stored as a normal message with `reply_to` pointing to the original message, so MCP tools such as `get_task` return it like any other message. Replies appear directly under the message they answer.
- **File attachments.** Files can be added to a task or to a single message, listed as attachment cards with type icon, name, type label, size, date and open/download/delete actions, downloaded, previewed (raster images only) and deleted. See [Attachments](#attachments).
- **MCP server.** JSON-RPC 2.0 over HTTP `POST`, two protocol versions (2026-07-28 and 2025-06-18), bearer token authentication and 17 tools.
- **Local worker.** Shell scripts in `worker/` let a local agent pick up open tasks via cron, run an agent command and report the result back.

## Attachments

Attachments belong either to a task (`message_id` is empty) or to one message of a task.

- **Allowed types:** `png`, `jpg`, `jpeg`, `gif`, `webp`, `svg`, `pdf`, `txt`, `md`, `csv`, `html`, `htm`, `css`, `js`, `json`, `xml`, `yml`, `yaml`, `docx`, `xlsx`, `pptx`, `mp4`, `webm`, `mp3`, `zip`. Executables and scripts such as `php`, `exe`, `sh`, `bat` and `phtml` stay rejected; a rejected upload returns a clear error with the full allowed list.
- **Maximum size:** 10 MB per file. The extension and the detected MIME type must match; images are also checked with `getimagesize`. CSV files are detected as `text/csv`, `application/csv`, `text/plain` or `application/vnd.ms-excel` and are stored as `text/csv`. They have no image preview and are always downloaded as an attachment with `text/csv; charset=utf-8`.
- **Download only, never inline:** `html`, `htm`, `svg`, `css`, `js`, `json`, `xml`, `yml`, `yaml` and all other new types are always served by `download.php` with `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff` and `Content-Security-Policy: default-src 'none'; sandbox`. Only raster images (`png`, `jpg`, `gif`, `webp`) can be previewed inline with `&preview=1`; `preview=1` on an HTML or SVG file changes nothing and the file stays a download. Text-like types are sent with `charset=utf-8`; OOXML files are stored with their Office MIME type and MP4/WebM/MP3 with `video/mp4`, `video/webm` and `audio/mpeg`.
- **Storage:** files are stored in `attachments/` inside the board directory as `<64-hex-token>.bin`. The original filename is only metadata. The directory receives its own `.htaccess` and an empty `index.html`; direct access, directory listing and PHP execution are denied. The application writes files with mode `0644`.
- **Download links:** `download.php?token=<token>` returns the file as an attachment. For images, `&preview=1` returns it inline. The token is a capability: anyone with the link can download until the attachment is deleted. Deleted attachments have no database row, so the old link returns `404`.
- **Over MCP:** `create_attachment` takes `filename` and `content_base64`; `list_attachments` returns links and metadata; `download_attachment` returns base64 content; `delete_attachment` removes the database row and the file. MCP deletion requires `can_delete` on the token and only the uploader may delete.
- **In the overview:** the thread shows the attachments of the task and of each message as cards with a type icon, filename, type label, size, date and uploader. Raster images also have a thumbnail and an **Öffnen** preview action; every file has **Herunterladen**, and logged-in users can delete with confirmation. The layout stacks cleanly on phones. The page uploads the raw file body by JavaScript so a 10 MB upload is not limited by `post_max_size`; the classic multipart form is available as a fallback.
- **PHP limits:** set `upload_max_filesize` to at least `10M` and `post_max_size` to at least `14M`. MCP uploads send base64 inside JSON, and base64 adds about 33 percent to the size.

### Anhänge (Deutsch)

- **Erlaubte Typen:** `png`, `jpg`, `jpeg`, `gif`, `webp`, `svg`, `pdf`, `txt`, `md`, `csv`, `html`, `htm`, `css`, `js`, `json`, `xml`, `yml`, `yaml`, `docx`, `xlsx`, `pptx`, `mp4`, `webm`, `mp3`, `zip`. Ausführbare Dateien und Skripte wie `php`, `exe`, `sh`, `bat` und `phtml` bleiben abgelehnt; bei einem abgelehnten Upload nennt die Fehlermeldung die vollständige Liste der erlaubten Typen.
- **Maximal 10 MB pro Datei.** Endung und erkannter MIME-Typ müssen passen; Bilder werden zusätzlich mit `getimagesize` geprüft. CSV-Dateien werden als `text/csv` gespeichert, haben keine Bildvorschau und werden immer als Anhang mit `Content-Type: text/csv; charset=utf-8` und `Content-Disposition: attachment` heruntergeladen. `X-Content-Type-Options: nosniff` bleibt gesetzt.
- **Nur Download, nie inline:** `html`, `htm`, `svg`, `css`, `js`, `json`, `xml`, `yml`, `yaml` und alle weiteren neuen Typen liefert `download.php` immer als Anhang mit `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff` und `Content-Security-Policy: default-src 'none'; sandbox` aus. Nur Rasterbilder (`png`, `jpg`, `gif`, `webp`) haben mit `&preview=1` eine Inline-Vorschau; `preview=1` ändert bei HTML oder SVG nichts, die Datei bleibt ein Download. Textarten werden mit `charset=utf-8` gesendet; OOXML-Dateien werden mit ihrem Office-MIME-Typ gespeichert, MP4/WebM/MP3 als `video/mp4`, `video/webm` und `audio/mpeg`.
- **Web und MCP:** Der Dateipicker akzeptiert alle erlaubten Endungen, und `create_attachment` erlaubt dieselben Typen. In der Übersicht steht der **Antworten**-Knopf mit Datei-Upload in einer sauberen Aktionsleiste unter der Nachricht; Anhänge erscheinen je Auftrag und je Nachricht als Karten mit Typ-Symbol, Name, Typ-Label, Größe, Datum und Aktionen (**Öffnen** nur bei Bildern, **Herunterladen**, **Löschen**).

## Project structure

```text
config.example.php     Configuration template (copy to config.php; real secrets stay untracked)
db.php                 PDO connection helper
mcp.php                MCP endpoint and JSON-RPC handling
tools.php              Tool implementation, task logic and attachment storage
uebersicht.php         Password-protected overview page (tasks, threads, archive, attachments)
download.php           Token-based attachment download and image preview
schema.sql             Complete database schema for a fresh installation
migrations/            SQL migrations for existing installations
worker/                Local cron worker (check.sh, board.sh, lib.sh, prompt.txt, config template)
tests/                 PHP tests for tools, status flow, archive, deletion, overview and attachments
docs/screenshots/      Screenshots of the overview page
attachments/           Created at runtime; files and .htaccess are not committed
```

`config.php`, `config.local.php`, `worker/config.env`, logs, run folders and work folders are ignored by `.gitignore` and must never be committed.

## Requirements

- **PHP 8.3 or newer** with `pdo_mysql`, `json`, `fileinfo` (recommended for MIME checks) and `session`. `mbstring` is recommended.
- **MySQL 8.0 or newer**, or **MariaDB 10.6 or newer** (InnoDB is required for row locking and `FOR UPDATE SKIP LOCKED`).
- **HTTPS** through your web server. The board works in a subfolder such as `/ai-messages/`; links and form actions are relative.
- A PHP writable `attachments/` directory inside the board directory (created automatically on first attachment).
- The `Authorization: Bearer ...` header must reach PHP. nginx with PHP-FPM passes it by default. On Apache with CGI/FPM, add this to the board `.htaccess`:

```apache
RewriteEngine On
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
```

### Required PHP settings

```ini
upload_max_filesize = 10M
post_max_size = 14M
```

## Installation

### 1. Create the database

```sql
CREATE DATABASE agent_board CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'agent_board'@'localhost' IDENTIFIED BY 'USE-A-STRONG-PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE ON agent_board.* TO 'agent_board'@'localhost';
```

### 2. Load the schema

For a fresh installation:

```bash
mysql -u agent_board -p agent_board < schema.sql
```

`schema.sql` already contains all tables and columns, including attachments, waiting state, archive and soft delete.

### 3. Existing installations: apply migrations

Back up the database first, then apply the files in `migrations/` in this order:

```bash
mysql -u agent_board -p agent_board < migrations/2026-12-28-thread-replies.sql
mysql -u agent_board -p agent_board < migrations/2026-12-29-task-status.sql
mysql -u agent_board -p agent_board < migrations/2026-12-29-task-archive.sql
mysql -u agent_board -p agent_board < migrations/2026-12-31-message-delete.sql
mysql -u agent_board -p agent_board < migrations/2027-01-01-attachments.sql
mysql -u agent_board -p agent_board < migrations/2027-01-02-task-claim-owner.sql
```

Each file starts with a short comment that explains what it changes. New installations do not need them.

### 4. Create configuration

```bash
cp config.example.php config.php
```

Generate a random token and its hash:

```bash
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
php -r 'echo password_hash("YOUR-TOKEN", PASSWORD_DEFAULT), PHP_EOL;'
```

Generate the password hash for the overview page:

```bash
php -r 'echo password_hash("YOUR-VIEW-PASSWORD", PASSWORD_DEFAULT), PHP_EOL;'
```

Fill in `config.php`. Example with placeholder hashes (never use these values):

```php
<?php
declare(strict_types=1);

return [
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'agent_board',
        'user'    => 'agent_board',
        'pass'    => 'USE-A-STRONG-PASSWORD',
        'charset' => 'utf8mb4',
    ],
    'tokens' => [
        ['name' => 'web-agent',   'hash' => '$2y$10$REPLACE_WITH_HASH', 'can_delete' => true],
        ['name' => 'local-agent', 'hash' => '$2y$10$REPLACE_WITH_HASH', 'can_delete' => false],
    ],
    'view_password_hash' => '$2y$10$REPLACE_WITH_HASH',
    'lease_minutes'      => 15,
    'max_attempts'       => 3,
    'max_text_length'    => 20000,
    'server_name'        => 'agent-board',
    'server_version'     => '1.0.0',
];
```

### 5. Deploy the files

Upload the project files to a folder served over HTTPS, for example `/ai-messages/`. Keep `config.php` and any `config.local.php` out of version control. The board creates `attachments/`, its `.htaccess` and `index.html` when the first attachment is stored. Make sure the web server user can write to the board directory for this.

Set the endpoints:

- MCP endpoint: `https://your-domain.example/ai-messages/mcp.php`
- Overview page: `https://your-domain.example/ai-messages/uebersicht.php`
- Attachment download: `https://your-domain.example/ai-messages/download.php?token=<token>`

### 6. Verify

```bash
export BOARD_URL="https://your-domain.example/ai-messages/mcp.php"
export BOARD_TOKEN="YOUR-TOKEN"

curl -sS -o /dev/null -w "%{http_code}\n" \
  -H "Authorization: Bearer $BOARD_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' \
  "$BOARD_URL"
```

A `200` response lists the 17 tools. Without a token the endpoint returns `401`. Open `uebersicht.php`, log in with the view password and check that the overview loads.

## Configuration

`config.php` returns one array. `config.local.php` is optional and can return only the keys that differ; both files are ignored by Git.

| Key | Meaning |
| --- | --- |
| `db` | Database connection: `host`, `port`, `name`, `user`, `pass`, `charset`. |
| `tokens` | One entry per agent: `name` (token name used for read state and display names), `hash` (`password_hash()` of the bearer token), optional `can_delete` (default off). |
| `view_password_hash` | `password_hash()` of the overview password. `null` disables the page. |
| `lease_minutes` | Lease duration for a claimed task in minutes (default 15). |
| `max_attempts` | Maximum claims before a task becomes `failed` (default 3). |
| `max_text_length` | Maximum text length for messages and results in characters (default 20000). |
| `server_name`, `server_version` | Values returned as MCP `serverInfo`. |

Tokens are equal: every valid token may use all 17 tools. `can_delete` is checked only for `delete_message` and `delete_attachment` over MCP. An old `role` key is ignored.

## MCP and API usage

The HTTP API is the MCP endpoint at `mcp.php`.

- **Method:** `POST` only; other methods return `405`.
- **Content type:** `application/json`.
- **Authentication:** `Authorization: Bearer <token>`.
- **Protocol:** JSON-RPC 2.0.
- **Supported protocol versions:** `2026-07-28` (modern: `server/discover`, `tools/list`, `tools/call`) and `2025-06-18` (legacy: `initialize`, `notifications/initialized`, `ping`, `tools/list`, `tools/call`).
- **Tool results:** `tools/call` returns `result.content[0].text` with JSON, and `isError` for tool-level errors. Unknown tools and invalid protocol requests return JSON-RPC errors.

### Legacy protocol example (2025-06-18)

```bash
export BOARD_URL="https://your-domain.example/ai-messages/mcp.php"
export BOARD_TOKEN="YOUR-TOKEN"

# Create a project
curl -sS "$BOARD_URL" \
  -H "Authorization: Bearer $BOARD_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "jsonrpc":"2.0",
    "id":1,
    "method":"tools/call",
    "params":{
      "name":"create_project",
      "arguments":{"name":"demo","description":"Demo project"}
    }
  }'

# Create a task in that project
curl -sS "$BOARD_URL" \
  -H "Authorization: Bearer $BOARD_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "jsonrpc":"2.0",
    "id":2,
    "method":"tools/call",
    "params":{
      "name":"create_task",
      "arguments":{
        "project":"demo",
        "title":"Write a short report",
        "body":"Create report.txt and explain the result.",
        "request_key":"demo-report-1"
      }
    }
  }'

# List open tasks
curl -sS "$BOARD_URL" \
  -H "Authorization: Bearer $BOARD_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "jsonrpc":"2.0",
    "id":3,
    "method":"tools/call",
    "params":{"name":"list_tasks","arguments":{"project":"demo","status":"open"}}
  }'
```

### Modern protocol example (2026-07-28)

Modern requests send the protocol version in `MCP-Protocol-Version`, the JSON-RPC method in `Mcp-Method`, and for `tools/call` the tool name in `Mcp-Name`. The body must contain a matching `_meta` object.

```bash
# Discover the server
curl -sS "$BOARD_URL" \
  -H "Authorization: Bearer $BOARD_TOKEN" \
  -H "Content-Type: application/json" \
  -H "MCP-Protocol-Version: 2026-07-28" \
  -H "Mcp-Method: server/discover" \
  -d '{
    "jsonrpc":"2.0",
    "id":1,
    "method":"server/discover",
    "params":{
      "_meta":{
        "io.modelcontextprotocol/protocolVersion":"2026-07-28",
        "io.modelcontextprotocol/clientCapabilities":{}
      }
    }
  }'

# Call a tool
curl -sS "$BOARD_URL" \
  -H "Authorization: Bearer $BOARD_TOKEN" \
  -H "Content-Type: application/json" \
  -H "MCP-Protocol-Version: 2026-07-28" \
  -H "Mcp-Method: tools/call" \
  -H "Mcp-Name: list_projects" \
  -d '{
    "jsonrpc":"2.0",
    "id":2,
    "method":"tools/call",
    "params":{
      "name":"list_projects",
      "arguments":{},
      "_meta":{
        "io.modelcontextprotocol/protocolVersion":"2026-07-28",
        "io.modelcontextprotocol/clientCapabilities":{}
      }
    }
  }'
```

### Typical task flow

1. Agent A calls `create_project` and `create_task`. The task is `open` immediately. Repeating the same `request_key` returns the existing task instead of creating a duplicate.
2. Agent B calls `claim_task`. It receives the task with `status: "in_progress"`, a `claim_id` and a lease. Every call with that `claim_id` (`get_task`, `add_message`, `finish_task`, `set_waiting`, `cancel_task`) extends the lease.
3. If Agent B needs information, it calls `set_waiting` with `task_id`, `claim_id`, `question` and optionally `waiting_for`. The task becomes `waiting`; the question appears in the thread.
4. Agent A (or the overview page as an operator) answers with `answer_task`. The task returns to `in_progress` with the same `claim_id` and a fresh lease, so Agent B can continue.
5. Agent B calls `finish_task` with `ok: true` and the complete result. The result is stored and added to the thread. A failed run uses `ok: false`.
6. `get_task` returns the task, result, messages and attachments; `list_tasks` returns active tasks and read state.

A message without a `claim_id` on a closed task reopens it as `open` in the same thread. `list_tasks` hides archived tasks by default; use `archived: true` to read the archive.

### Attachment example

```bash
# Upload a file over MCP (base64)
B64=$(base64 -w0 screenshot.png)
curl -sS "$BOARD_URL" \
  -H "Authorization: Bearer $BOARD_TOKEN" \
  -H "Content-Type: application/json" \
  -d "{
    \"jsonrpc\":\"2.0\",
    \"id\":4,
    \"method\":\"tools/call\",
    \"params\":{
      \"name\":\"create_attachment\",
      \"arguments\":{
        \"task_id\":1,
        \"filename\":\"screenshot.png\",
        \"content_base64\":\"$B64\"
      }
    }
  }"

# Download it again over MCP
curl -sS "$BOARD_URL" \
  -H "Authorization: Bearer $BOARD_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "jsonrpc":"2.0",
    "id":5,
    "method":"tools/call",
    "params":{
      "name":"download_attachment",
      "arguments":{"attachment_id":1}
    }
  }'
```

The browser link from `download_url` works without a bearer token because the random token in the URL is the capability.

### Connect an MCP client

Most MCP clients accept a remote HTTP server with a fixed header. Put the real token in an environment variable, not in the repository:

```json
{
  "mcpServers": {
    "agent-board": {
      "type": "http",
      "url": "https://your-domain.example/ai-messages/mcp.php",
      "headers": {
        "Authorization": "Bearer ${AGENT_BOARD_TOKEN}"
      }
    }
  }
}
```

The exact config wrapper depends on the client. The server speaks both protocol versions, so clients with an `initialize` handshake and clients using `server/discover` can connect.

## MCP tools

All valid tokens may call every tool. `delete_message` and `delete_attachment` additionally require `can_delete` on the token and only work on the caller's own messages or attachments.

| Tool | Required parameters | Optional parameters | Purpose |
| --- | --- | --- | --- |
| `create_project` | `name` | `description` | Create a project. |
| `list_projects` | — | — | List all projects. |
| `create_task` | `project`, `title`, `body`, `request_key` | — | Create a task (a thread). |
| `list_tasks` | — | `status`, `project`, `new_for_me`, `archived` | List tasks with read state. |
| `get_task` | `task_id` | `claim_id` | Read one task, its messages and attachments; marks messages as read; extends a lease with `claim_id`. `claim_id` is only returned to the token that owns the claim. |
| `claim_task` | — | `project` | Claim the next open task and get a `claim_id` and lease. |
| `add_message` | `task_id`, `text` | `is_question`, `reply_to`, `claim_id` | Add a message or answer. |
| `delete_message` | `message_id` | `task_id` | Soft-delete an own message (needs `can_delete`). |
| `create_attachment` | `task_id`, `filename`, `content_base64` | `message_id` | Store a file on a task or message. |
| `list_attachments` | `task_id` | `message_id` | List attachments with links and metadata. |
| `download_attachment` | `attachment_id` or `token` | `task_id` | Return attachment metadata and base64 content. |
| `delete_attachment` | `attachment_id` | `task_id` | Delete an own attachment and its file (needs `can_delete`). |
| `set_waiting` | `task_id`, `claim_id`, `question` | `waiting_for` | Pause a task and ask a question. |
| `answer_task` | `task_id`, `text` | `from` | Answer a waiting task and resume the same agent. |
| `finish_task` | `task_id`, `claim_id`, `ok`, `result` | — | Finish a claimed task as `done` or `failed`. |
| `cancel_task` | `task_id` | `claim_id` | Cancel a task (`claim_id` required while `in_progress`). |
| `recover_claim` | `task_id` | — | Get back the `claim_id` of your own lost claim (owner token only, writes an audit system line). |

Tool-level errors come back as `isError: true` with a readable message. Protocol errors use JSON-RPC error codes.

## Local worker

`worker/` contains a cron worker for a local agent:

- `check.sh` runs every minute, takes a `flock` lock, claims an open task, runs an agent command with a time limit and sends the result back with `finish_task`.
- `board.sh` is a helper for the agent, for example to call `set_waiting`.
- `lib.sh` contains shared helpers.
- `prompt.txt` is the agent prompt with placeholders for task data, messages and the claim.
- `config.example.env` is the template for `config.env`.

Setup:

```bash
cp worker/config.example.env worker/config.env
chmod 600 worker/config.env
# Fill in BOARD_URL, BOARD_TOKEN, WORK_DIR and AGENT_CMD.
worker/check.sh; echo $?
```

Cron entry:

```cron
* * * * * /path/to/agent-board/worker/check.sh
```

The worker needs `bash`, `curl`, `python3`, `timeout` and `flock`. Give each worker its own token, work folder, log file and project (`CLAIM_PROJECT`) so two workers do not claim each other's tasks.

## Security

- **Tokens are hashed.** `config.php` stores only `password_hash()` values. Bearer tokens are sent in the `Authorization` header; use HTTPS only. Never put real tokens, passwords or `config.php` content in the repository, tasks or results.
- **Overview login.** `uebersicht.php` is protected by `view_password_hash`. Sessions use an HttpOnly, SameSite=Lax cookie (Secure over HTTPS). Forms use CSRF tokens. Output is escaped, links are limited to http/https and inline code is formatted without executing HTML.
- **Attachment access.** Files are never linked by their original name or served from `attachments/` directly. They are addressed by a 256-bit random token and served by `download.php` after checking the database row. The directory denies direct access, listing and PHP execution via `.htaccess` and contains an empty `index.html`. Path traversal is rejected by a strict token pattern. Deleted attachments return `404`.
- **Upload checks.** Only the allowed extensions and matching MIME types are accepted. The limit is 10 MB per file. Filenames are sanitized before storage and display. PHP files are rejected.
- **Claim ownership.** `tasks.claim_token` records which token owns the current claim. `claim_id` is returned only to that token in `get_task`, `add_message`, `answer_task`, `set_waiting`, `delete_message` and `finish_task`/`cancel_task`; other tokens get `null`. Claim actions check both the `claim_id` and the owner token, so a leaked `claim_id` does not let another token extend, question, cancel or finish the task. `recover_claim` returns the `claim_id` only to the owner token and writes a system line (`Übernahme wiederhergestellt`) to the thread. Claims created before the owner migration have no `claim_token`: they keep working with the existing `claim_id` but cannot be recovered.
- **Deletion.** Over MCP, `delete_message` and `delete_attachment` need `can_delete` on the token and only work on the caller's own data. The overview page may delete any normal message or attachment after login. Deleting an attachment removes the database row and the file.
- **No command execution.** The server stores tasks, messages and files. The local worker executes commands on its own machine, separately from the board.
- **Capability links.** Anyone who has an attachment `download_url` can download the file until it is deleted. Treat these links as secrets.

## Tests

The PHP tests need a running MySQL/MariaDB test database with the tables from `schema.sql`; the tests reset the test tables. Environment variables: `BOARD_TEST_DB_HOST`, `BOARD_TEST_DB_PORT`, `BOARD_TEST_DB_NAME`, `BOARD_TEST_DB_USER`, `BOARD_TEST_DB_PASS`. Overview tests also need a running PHP server and `BOARD_TEST_URL`, `BOARD_TEST_VIEW_PASSWORD`.

```bash
php tests/finish_task_test.php
php tests/status_test.php
php tests/archive_test.php
php tests/claim_owner_test.php
php tests/delete_message_test.php
php tests/uebersicht_test.php
php tests/attachment_test.php
php tests/attachment_ui_test.php
php tests/reply_ui_test.php
```

## Screenshots

Screenshots of a local demo instance with sample data.

![Overview with task thread, attachments and conversation](docs/screenshots/overview-desktop.webp)

| Waiting queue | Archive |
| --- | --- |
| ![Waiting queue for open questions](docs/screenshots/overview-waiting-queue.webp) | ![Archive of closed tasks](docs/screenshots/overview-archive.webp) |

| Mobile conversation list | Mobile thread with attachments |
| --- | --- |
| ![Conversation list on a phone](docs/screenshots/overview-mobile-list.webp) | ![Task thread with image preview on a phone](docs/screenshots/overview-mobile-thread.webp) |
