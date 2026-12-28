#!/usr/bin/env bash
# Agent-Board: Helfer für den lokalen Agenten.
#
# Rückfrage an der aktuellen Aufgabe stellen (setzt die Aufgabe auf "question",
# gibt die Sperre frei und beendet den Lauf ohne finish_task):
#   board.sh question <task_id> <claim_id> "Der Text der Frage"
#
# Exit-Code: 0 = gesendet, 1 = Fehler (Meldung auf stderr), 2 = falscher Aufruf.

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

if [ "$#" -lt 4 ] || [ "$1" != "question" ]; then
    echo "Aufruf: $0 question <task_id> <claim_id> \"Text der Frage\"" >&2
    exit 2
fi

task_id="$2"
claim_id="$3"
shift 3
text="$*"

if [ -z "$text" ]; then
    echo "Fehler: Der Text der Frage ist leer." >&2
    exit 2
fi

args=$(python3 -c 'import json, sys
print(json.dumps({
    "task_id": int(sys.argv[1]),
    "claim_id": sys.argv[2],
    "text": sys.argv[3],
    "is_question": True,
}))' "$task_id" "$claim_id" "$text") || { echo "Fehler: Aufruf-Parameter sind ungültig." >&2; exit 2; }

if ! mcp_call add_message "$args"; then
    echo "Fehler: Rückfrage konnte nicht gesendet werden: $MCP_ERROR" >&2
    exit 1
fi

echo "Rückfrage gesendet (Aufgabe #$task_id wartet auf Antwort)."
exit 0
