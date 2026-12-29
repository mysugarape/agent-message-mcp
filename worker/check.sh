#!/usr/bin/env bash
# Agent-Board: lokaler Worker für cron.
#
# Läuft jede Minute. Holt eine offene Aufgabe, startet den Agenten mit dem
# Prompt aus prompt.txt, schickt das Ergebnis mit finish_task zurück.
# Stellt der Agent eine Frage (set_waiting), endet der Lauf ohne finish_task;
# die Aufgabe bleibt in "waiting". Jede Zeile landet in LOG_FILE.
#
# Exit-Codes: 0 = nichts zu tun oder Aufgabe erledigt/gemeldet,
#             1 = Serverfehler (Aufgabe bleibt unangetastet bzw. Sperre läuft ab),
#             2 = Einstellungsfehler.

set -u

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CONFIG_FILE="${BOARD_WORKER_CONFIG:-$SCRIPT_DIR/config.env}"

if [ ! -f "$CONFIG_FILE" ]; then
    echo "config.env fehlt: $CONFIG_FILE" >&2
    exit 2
fi

# shellcheck source=/dev/null
. "$CONFIG_FILE"
# shellcheck source=/dev/null
. "$SCRIPT_DIR/lib.sh"

if [ -z "${BOARD_URL:-}" ] || [ -z "${BOARD_TOKEN:-}" ] || [ -z "${WORK_DIR:-}" ]; then
    log "FEHLER BOARD_URL, BOARD_TOKEN oder WORK_DIR fehlt in $CONFIG_FILE"
    exit 2
fi
for cmd in curl python3 timeout flock; do
    if ! command -v "$cmd" >/dev/null 2>&1; then
        log "FEHLER Befehl fehlt: $cmd"
        echo "Befehl fehlt: $cmd" >&2
        exit 2
    fi
done

mkdir -p "$WORK_DIR/runs" 2>/dev/null || { log "FEHLER Arbeitsordner nicht anlegbar: $WORK_DIR"; exit 2; }

# Doppelstart verhindern.
LOCK_FILE="${LOCK_FILE:-$WORK_DIR/worker.lock}"
exec 9>"$LOCK_FILE" || { log "FEHLER Sperrdatei nicht schreibbar: $LOCK_FILE"; exit 2; }
if ! flock -n 9; then
    log "Läuft bereits, beende."
    exit 0
fi

# 1. Gibt es offene Aufgaben? Wenn nicht, sofort Schluss.
#    Mit CLAIM_PROJECT nur im eigenen Projekt nachsehen.
list_args='{"status":"open"}'
if [ -n "${CLAIM_PROJECT:-}" ]; then
    list_args=$(python3 -c 'import json, sys; print(json.dumps({"status": "open", "project": sys.argv[1]}))' "$CLAIM_PROJECT")
fi
if ! mcp_call list_tasks "$list_args"; then
    log "FEHLER Offene Aufgaben abfragen: $MCP_ERROR"
    exit 1
fi
open_count=$(json_field "$MCP_TEXT" 'len(d.get("tasks", []))' 2>/dev/null || echo "?")
if [ "$open_count" = "0" ]; then
    exit 0
fi

# 2. Aufgabe claimen.
claim_args='{}'
if [ -n "${CLAIM_PROJECT:-}" ]; then
    claim_args=$(python3 -c 'import json, sys; print(json.dumps({"project": sys.argv[1]}))' "$CLAIM_PROJECT")
fi
if ! mcp_call claim_task "$claim_args"; then
    log "FEHLER Aufgabe claimen: $MCP_ERROR"
    exit 1
fi

task_id=$(json_field "$MCP_TEXT" 'str(d["task"]["id"]) if d.get("task") else ""' 2>/dev/null || true)
if [ -z "$task_id" ]; then
    log "Keine Aufgabe mehr zu claimen (schon vergeben)."
    exit 0
fi
claim_id=$(json_field "$MCP_TEXT" 'd["task"].get("claim_id") or ""')
task_title=$(json_field "$MCP_TEXT" 'd["task"].get("title") or ""')
task_body=$(json_field "$MCP_TEXT" 'd["task"].get("body") or ""')
task_attempts=$(json_field "$MCP_TEXT" 'str(d["task"].get("attempts"))')

# 2b. Nachrichten der Aufgabe holen (Verlauf, z. B. Antwort auf eine Rückfrage).
#     Mit claim_id, damit die Sperre gleich verlängert wird.
if ! mcp_call get_task "{\"task_id\": $task_id, \"claim_id\": \"$claim_id\"}"; then
    # Kann passieren, wenn die Aufgabe direkt nach dem Claim storniert wurde.
    if ! mcp_call get_task "{\"task_id\": $task_id}"; then
        log "FEHLER Aufgabe #$task_id mit Nachrichten lesen: $MCP_ERROR"
        exit 1
    fi
    early_status=$(json_field "$MCP_TEXT" 'd["task"]["status"]')
    if [ "$early_status" != "in_progress" ]; then
        log "Aufgabe #$task_id hat Status '$early_status' statt 'in_progress' (z. B. storniert). Kein finish_task."
        exit 0
    fi
    log "FEHLER Aufgabe #$task_id: Nachrichten mit claim_id nicht lesbar: $MCP_ERROR"
    exit 1
fi
task_messages=$(json_field "$MCP_TEXT" '"\n".join("- message %s from %s%s (reply_to: %s, %s): %s" % (m["id"], m["agent"], " [question]" if m.get("is_question") else "", m.get("reply_to") if m.get("reply_to") is not None else "-", m["created_at"], m["text"].replace("\n", " ")) for m in d.get("messages", [])) or "(no messages yet)"' 2>/dev/null || echo "(messages unavailable)")

# 3. Prompt bauen.
message_cmd="\"$SCRIPT_DIR/board.sh\" question $task_id $claim_id"
prompt=$(python3 - "$SCRIPT_DIR/prompt.txt" "$task_id" "$claim_id" "$task_title" "$task_body" "$task_messages" "$message_cmd" <<'PY'
import re, sys
path, task_id, claim_id, title, body, messages, message_cmd = sys.argv[1:8]
text = open(path, encoding="utf-8").read()
values = {
    "TASK_ID": task_id,
    "CLAIM_ID": claim_id,
    "TASK_TITLE": title,
    "TASK_BODY": body,
    "TASK_MESSAGES": messages,
    "MESSAGE_CMD": message_cmd,
}
sys.stdout.write(re.sub(r"\{\{(\w+)\}\}", lambda m: values.get(m.group(1), m.group(0)), text))
PY
) || { log "FEHLER Prompt konnte nicht gebaut werden (prompt.txt fehlt?)"; exit 2; }

# 4. Agent starten, mit Zeitlimit, im Arbeitsordner.
read -r -a agent_cmd <<< "${AGENT_CMD:-}"
if [ "${#agent_cmd[@]}" -eq 0 ]; then
    log "FEHLER AGENT_CMD ist leer"
    exit 2
fi

stamp="$(date '+%Y%m%d-%H%M%S')"
run_log="$WORK_DIR/runs/task-${task_id}-${stamp}.log"
out_file="$WORK_DIR/runs/task-${task_id}-${stamp}.out"

log "Aufgabe #$task_id geclaimt (Versuch $task_attempts, claim $claim_id), starte Agent: $AGENT_CMD, Zeitlimit ${AGENT_TIMEOUT:-?}s"
(
    cd "$WORK_DIR" || exit 1
    TASK_ID="$task_id" CLAIM_ID="$claim_id" TASK_TITLE="$task_title" \
        timeout --kill-after=10s "${AGENT_TIMEOUT:-600}" "${agent_cmd[@]}" "$prompt" 9>&-
) >"$out_file" 2>"$run_log"
agent_rc=$?
log "Agent beendet mit Exit-Code $agent_rc (stderr/Protokoll: $run_log)"

# 5. Status prüfen: waiting (question) oder Stornierung gewinnt.
if ! mcp_call get_task "{\"task_id\": $task_id}"; then
    log "FEHLER Status von #$task_id lesen: $MCP_ERROR (Aufgabe bleibt claimed, Sperre läuft ab)"
    rm -f "$out_file"
    exit 1
fi
status=$(json_field "$MCP_TEXT" 'd["task"]["status"]')

if [ "$status" = "waiting" ]; then
    log "Aufgabe #$task_id: wartet auf Antwort, Aufgabe bleibt in waiting. Kein finish_task."
    rm -f "$out_file"
    exit 0
fi
if [ "$status" != "in_progress" ]; then
    log "Aufgabe #$task_id hat Status '$status' statt 'in_progress' (z. B. storniert). Kein finish_task."
    rm -f "$out_file"
    exit 0
fi

# 6. Ergebnis bewerten.
ok="true"
result=""
if [ "$agent_rc" -eq 124 ] || [ "$agent_rc" -eq 137 ]; then
    ok="false"
    result="Time limit exceeded (${AGENT_TIMEOUT:-600}s). The agent was stopped."
    log "Aufgabe #$task_id: Zeitlimit überschritten (${AGENT_TIMEOUT:-600}s), melde failed."
elif [ "$agent_rc" -ne 0 ]; then
    ok="false"
    result="Agent exited with code ${agent_rc}."
    err_tail=$(tail -c 400 "$run_log" 2>/dev/null | tr '\n' ' ')
    log "Aufgabe #$task_id: Agent abgebrochen (Exit $agent_rc), melde failed. Ende der Ausgabe: $err_tail"
else
    result=$(cat "$out_file")
    if [ -z "${result//[[:space:]]/}" ]; then
        ok="false"
        result="Agent produced no output."
        log "Aufgabe #$task_id: Agent lieferte keine Ausgabe, melde failed."
    fi
fi
rm -f "$out_file"

# Kürzen (Server erlaubt höchstens 20000 Zeichen).
max_chars="${MAX_RESULT_CHARS:-18000}"
result=$(printf '%s' "$result" | python3 -c 'import sys
s = sys.stdin.read()
n = int(sys.argv[1])
if len(s) > n:
    s = s[:n] + "\n[... truncated]"
sys.stdout.write(s)' "$max_chars")
if [ "$ok" = "true" ] && printf '%s' "$result" | grep -q '\[\.\.\. truncated\]$'; then
    log "Aufgabe #$task_id: Ergebnis auf $max_chars Zeichen gekürzt."
fi

# 7. Ergebnis zurückschicken.
finish_args=$(python3 -c 'import json, sys
print(json.dumps({"task_id": int(sys.argv[1]), "claim_id": sys.argv[2], "ok": sys.argv[3] == "true", "result": sys.argv[4]}))' "$task_id" "$claim_id" "$ok" "$result")
if ! mcp_call finish_task "$finish_args"; then
    log "FEHLER finish_task für #$task_id: $MCP_ERROR (Sperre läuft ab, Aufgabe kommt zurück)"
    exit 1
fi

if [ "$ok" = "true" ]; then
    log "Aufgabe #$task_id abgeschlossen (done)."
else
    log "Aufgabe #$task_id als failed gemeldet: $result"
fi
exit 0
