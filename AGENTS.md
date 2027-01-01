# AGENTS.md

## Project memory (mnemo)

mnemo is the project memory. Before starting work, recall what is stored for `Agent Message MCP` (rules, decisions, pitfalls, and current blockers). Task progress lives in the task list, not in mnemo.

### Areas

- **Project area** (`Agent Message MCP`, entries live in the shared area until the project has its own key): coding knowledge, preferences, and decisions that belong to this project only.
- **Global area** (shared area): only what holds in every project, for example "beste Grüße, nie mfG", "du statt Sie", "show a proposal before changing anything".
- When in doubt, keep it in the project. A preference that only applies to one project must not become global.
- If your chat uses the shared key, do not change any key: prefix the entry with `Agent Message MCP:` (exact `Agent Message MCP` title, no abbreviations, no case variants) and include `Agent Message MCP` in `where` so it can be moved into the project area later.

### What goes in

- Decisions with reason and consequences, including preferences: what holds, why, what follows.
- Gotchas: symptom, cause, complete solution, limits, and how it was verified.
- Tested commands and snippets, API quirks, post-mortems, and how tests, migrations, routes, and rights work.
- External blockers only (open points waiting on someone else), as a short current state, no regular to-dos.

### What never goes in

PR numbers, commit hashes, merge reports, "stage done" messages, changing test and tool counts, file lists, raw logs, secrets, and tokens.

### How to write an entry

- Use the mnemo fields: `what` (title and core statement), `kind` (`decision`, `procedure`, `fact`, `preference`, `state`), `where` (exact project name, stack, files), `when`, `why` (cause or reason), `how` (solution, limits, how verified).
- One problem or one decision per entry, self-contained and short.
- Gotcha text: `Gotcha:` symptom and cause in 1 to 3 sentences · `Solution:` complete command or state without placeholders · `Limits:` version, when it stops being true, how verified.
- Decision or preference: what holds, why, which consequences. No gotcha text when there is no error.
- When an entry is corrected or a preference changes, write the complete new state and close the old entry.
- 1 to 3 sentences per section, code as long as needed.
