# Bench

CPU benchmarks of the library's hot paths with no network, and the fixtures they replay. The fixtures are plain
JSON, so a port of the library (Rust, Go) can run the same inputs and check its output against the same goldens.

| Path | What it is |
| --- | --- |
| `run.php` | The runner: warm-up, then 5 rounds of ≥ 1 s per case, each iteration timed with `hrtime` |
| `run.sh` | `run.php` in the pinned `php:8.5-cli` image on one CPU, JIT off then on |
| `record.php` | Records real traffic: the library's providers and `Agent` against an OpenAI-, Responses- and Anthropic-compatible server (Ollama), every exchange saved byte for byte |
| `generate.php` | Writes the synthetic fixtures (`Synth`) and every fixture's `expected` golden |
| `src/` | `Fixture`, `Replay` (fixture bytes through symfony's `MockHttpClient`), `Synth`, `Golden`, `Tools`, `Conversations`, `Rng` |
| `fixtures/stream/` | One streamed response per file: recorded (`text_small`, `text_large`, `tool_call`) and synthetic (`synth_small`, `synth_large`), per protocol |
| `fixtures/agent/` | One agent run per file: a recorded 3-turn tool run and synthetic 1/5/20-turn runs |
| `fixtures/schema/corpus.json` | `tests/Fixtures/mcp-schemas` plus a deep and a wide schema, with repair and strict outputs |
| `fixtures/conversations.json` | Seeded conversations: ~1k/32k/128k tokens and 10/100/1,000 messages |

`tests/Unit/Bench/FixtureParityTest.php` replays every fixture and checks it still produces its golden, streams at two
chunkings.

## Cases

| Group | Case | Measures |
| --- | --- | --- |
| `sse` | `sse.<protocol>.<fixture>` | `streamEvents()` over the replayed body: SSE line buffering, JSON decoding, event projection |
| `replay-shim` | `replay.<protocol>.<fixture>` | The same bytes through `MockHttpClient` with no parsing; subtract it from `sse` for the library's own cost |
| `agent` | `agent.<protocol>.<fixture>` | A full `Agent::run()` over replayed turns, deterministic tools included |
| `schema` | `schema.repair.*`, `schema.strict.*` | `JsonSchemaRepair::repair()`, `StrictSchemaNormalizer::normalize()` |
| `tokens` | `tokens.heuristic.*`, `tokens.estimate.*`, `context.fit.*` | `HeuristicCounter::countMessages()`, `Conversation::estimateTokens()`, `fitWithinBudget(8000)` |
| `messages` | `messages.objects.*`, `messages.request.<protocol>.*` | Building message objects; building and sending each protocol's request (`chat()` against a canned reply) |
| `tools` | `tools.dispatch.10`, `.100` | 64 calls: lookup by name, `ToolArguments::decode()`, validation, a no-op callback |

## Fixture format (`php-agents-bench/1`)

```json
{ "format": "php-agents-bench/1", "name": "openai-chat.tool_call", "protocol": "openai-chat",
  "meta": { "source": "recorded|synthetic", "mode": "stream|agent", "tools": true, "...": "..." },
  "exchanges": [ { "request": { "method": "POST", "path": "/v1/chat/completions", "body": {} },
                   "response": { "status": 200, "content_type": "text/event-stream", "body": "data: ...\n\n" } } ],
  "expected": { "...": "the golden" } }
```

- Protocols: `openai-chat`, `openai-responses`, `anthropic`, `gemini`.
- Replay cuts each body into 64–512-byte chunks whose sizes come from xorshift32 (`src/Rng.php`), seeded with
  1 + the exchange index, so every language sees the same chunk boundaries.
- Stream goldens: concatenated text and reasoning, delta counts, tool calls with decoded arguments, finish reason
  and usage. Agent goldens: final content, iterations, finish reason, a hash of each tool result, and a hash of each
  request body the agent sent (the message-serialisation golden).
- Fixtures match php-agents `v0.24.2`: recorded and regenerated on that tag. Recorded fixtures come from a local qwen3.5:9b on Ollama; there is no Gemini-compatible local server, so Gemini
  fixtures are synthetic. Synthetic streams send tool arguments in fragments, as hosted vendors do.
- The token counter is the heuristic one: `yethee/tiktoken-php` is a suggestion, not installed.

## Run it

```sh
bench/run.sh /tmp/bench                                   # pinned PHP 8.5, JIT off and on, CPU 12
php bench/run.php --filter='^sse\.' --repeats=3           # host PHP, a subset
php bench/generate.php                                    # rebuild synthetic fixtures and goldens
BENCH_BASE_URL=http://<host>:11434/v1 BENCH_MODEL=qwen3.5:9b php bench/record.php   # re-record
```
