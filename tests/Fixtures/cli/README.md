# Recorded CLI fixtures

Recorded 2026-12-01 on a workstation from the real binaries:

- `claude` 2.1.332 (Claude Code)
- `codex-cli` 0.172.0

`session_id`, `uuid` and `credential_expires_at` were stripped from the Claude output. Codex
`thread_id`s are zeroed; in the not-logged-in capture, cf-ray and request ids are redacted and the
temporary `CODEX_HOME` path is replaced with `/tmp/tmp.codexhome`.

## Commands

```bash
SCHEMA='{"type":"object","properties":{"ok":{"type":"boolean"}},"required":["ok"]}'

# claude-json-structured.json
claude -p --tools "" --strict-mcp-config --setting-sources "" --no-session-persistence \
  --model haiku --output-format json --json-schema "$SCHEMA" <<< 'Reply ok=true'

# claude-not-logged-in.json (exit 1)
CLAUDE_CONFIG_DIR=$(mktemp -d) claude -p … (same as above)

# s.json — Codex needs a strict schema (see below)
echo '{"type":"object","properties":{"ok":{"type":"boolean"}},"required":["ok"],"additionalProperties":false}' > s.json

# codex-exec-structured.jsonl
codex exec --json --ephemeral --skip-git-repo-check -s read-only --ignore-user-config \
  --output-schema s.json 'Reply ok=true' </dev/null

# codex-not-logged-in.txt (stdout+stderr, exit 1)
CODEX_HOME=$(mktemp -d) codex exec … (same as above) </dev/null 2>&1
```

## Notes

- **Codex schemas must be strict.** Without `"additionalProperties": false` on every object,
  `codex exec --output-schema` fails the turn with a 400 `invalid_json_schema`
  (`turn.failed`). Claude accepts the non-strict schema.
- **Codex `error` events are not always fatal.** A run emits `{"type":"error","message":"Reconnecting... N/5 …"}`
  while it retries; only `turn.failed` (or a final `error` with no `turn.completed`) ends the turn.
  The not-logged-in capture shows both kinds.
- **Claude's not-logged-in result** is `is_error: true` with `subtype: "success"` and
  `result: "Not logged in · Please run /login"`; the process exits 1.
- **No rate-limit fixture.** A plan limit can't be triggered on demand, so the limit cases in the
  tests are synthetic, built from the shapes above.
