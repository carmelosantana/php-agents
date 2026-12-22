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

## Live provider evals

These calls use real quota. Choose a route explicitly. The CPU benchmark and test suite stay offline.

```sh
php bench/eval.php claude-subscription/sonnet 3
php bench/eval.php codex-cli/gpt-6.3-astra 3 15000 stream
php bench/eval.php muse-cli/muse-wonder-1.0 3
php bench/eval.php ollama-cloud/glm-5.4 3
php examples/subscriptions.php muse-cli/muse-wonder-1.0 models
php examples/subscriptions.php claude-subscription/sonnet schema
```

Arguments after the route are repetitions (1–20), p95 budget in milliseconds (0 disables it)
and an optional single case. Each full repetition uses up to five requests. Chat and stream
share an arithmetic control. Stream also checks the terminal marker. Schema requires an exact
integer object. Tool checks the function and arguments, then asks for a value available only
from the local callback. The harness executes only that fixed lookup.

Keep the JSONL output from a known-good revision. Compare the same model, CLI version,
account and OS. Set the third argument to your acceptable p95 for the selected case.
The runner reports first-text latency for streams, total latency, availability, correct
counts and exception classes. Per-request records include model, tokens, finish reason and completion status when available. A tie or a minority of correct samples fails the case, as
does exceeding the latency budget. Exit 1 means a case failed, 2 means invalid arguments.
Transport errors count against success and are separate from wrong answers. Use more
samples before drawing performance conclusions from a noisy service.

### Native resume

Run `php bench/eval.php codex-cli/gpt-6.3-astra 3 0 resume` with a trusted CLI.
The same explicit case accepts `claude-subscription/` and `muse-cli/` models.
Each sample starts a new session in a temporary directory. The first turn must
acknowledge a random code. A fresh CLI process must then resume the same session
and recall the code without receiving the transcript or the code in its prompt.

The p95 budget covers both requests, including process startup. First-text time
starts at the first launch. The report includes both usage records on success.
Session IDs, codes and response text stay out of the report. The CLI can retain
the session under its own profile. This case requests interruption on tool activity.
It runs only when selected, since native tools inherit the CLI's permissions.
