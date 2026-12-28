#!/usr/bin/env bash
# Agent-Board: gemeinsame Funktionen für check.sh und board.sh.
# Wird eingebunden, nicht direkt ausgeführt.

# Logzeile schreiben: log "text"
log() {
    local msg="$1"
    if [ -n "${LOG_FILE:-}" ]; then
        mkdir -p "$(dirname "$LOG_FILE")" 2>/dev/null || true
        printf '[%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$msg" >> "$LOG_FILE"
    fi
}

# Feld aus JSON lesen: json_field '<json>' '<python-ausdruck über d>'
# Strings kommen ohne Anführungszeichen, alles andere als JSON.
json_field() {
    python3 -c 'import json, sys
raw, expr = sys.argv[1], sys.argv[2]
try:
    d = json.loads(raw)
    v = eval(expr, {"__builtins__": {"str": str, "int": int, "bool": bool, "len": len, "list": list}}, {"d": d})
except Exception:
    sys.exit(1)
if v is None:
    pass
elif isinstance(v, str):
    sys.stdout.write(v)
else:
    sys.stdout.write(json.dumps(v, ensure_ascii=False))
' "$1" "$2"
}

# MCP-Werkzeug aufrufen: mcp_call <werkzeug> '<argumente-als-json-objekt>'
# Erfolg: Rückgabe 0, MCP_TEXT enthält den Werkzeugtext (JSON).
# Fehler: Rückgabe 1, MCP_ERROR enthält eine lesbare Meldung.
MCP_TEXT=""
MCP_ERROR=""
mcp_call() {
    local tool="$1" args="${2:-}"
    local payload out rc http body

    MCP_TEXT=""
    MCP_ERROR=""
    [ -n "$args" ] || args='{}'

    payload=$(python3 -c 'import json, sys
tool, args = sys.argv[1], json.loads(sys.argv[2])
print(json.dumps({"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {
    "name": tool,
    "arguments": args,
    "_meta": {
        "io.modelcontextprotocol/protocolVersion": "2026-07-28",
        "io.modelcontextprotocol/clientCapabilities": {}
    }
}}))' "$tool" "$args" 2>/dev/null) || { MCP_ERROR="Argumente sind kein gültiges JSON"; return 1; }

    out=$(curl -sS -m "${HTTP_TIMEOUT:-30}" -w $'\n%{http_code}' "$BOARD_URL" \
        -H "Authorization: Bearer $BOARD_TOKEN" \
        -H "Content-Type: application/json" \
        -H "Accept: application/json, text/event-stream" \
        -H "MCP-Protocol-Version: 2026-07-28" \
        -H "Mcp-Method: tools/call" \
        -H "Mcp-Name: $tool" \
        --data-binary "$payload" 2>&1)
    rc=$?

    if [ "$rc" -ne 0 ]; then
        MCP_ERROR="Server nicht erreichbar (curl Exit $rc): $out"
        return 1
    fi

    http="${out##*$'\n'}"
    body="${out%$'\n'*}"

    if [ "$http" = "401" ] || [ "$http" = "403" ]; then
        MCP_ERROR="Token ungültig oder nicht erlaubt (HTTP $http)"
        return 1
    fi
    if [ "$http" != "200" ]; then
        MCP_ERROR="Server antwortet HTTP $http: $body"
        return 1
    fi

    local rpc
    rpc=$(python3 -c 'import json, sys
try:
    d = json.loads(sys.argv[1])
except Exception:
    sys.exit(1)
e = d.get("error")
if e:
    print("%s %s" % (e.get("code"), e.get("message")), end="")
' "$body" 2>/dev/null) || { MCP_ERROR="Ungültige Antwort vom Server: $body"; return 1; }
    if [ -n "$rpc" ]; then
        MCP_ERROR="Serverfehler: $rpc"
        return 1
    fi

    MCP_TEXT=$(python3 -c 'import json, sys
try:
    d = json.loads(sys.argv[1])
    r = d.get("result") or {}
    print(r.get("content", [{}])[0].get("text", ""), end="")
except Exception:
    sys.exit(1)
' "$body" 2>/dev/null) || { MCP_ERROR="Ungültige Antwort vom Server: $body"; return 1; }

    if [ "$(json_field "$body" 'bool((d.get("result") or {}).get("isError"))' 2>/dev/null)" = "true" ]; then
        MCP_ERROR="$MCP_TEXT"
        return 1
    fi

    return 0
}
