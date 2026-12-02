# 0008: Stream completion records whether the provider's end marker was read

- Status: accepted (v0.23.0, 2026-12)

## Context

vctrbase-php cannot distinguish a clean end from a truncated stream. When it abandons a
stream, it also loses exact usage if the parser has received the usage frame but has yet
to process it.

## Decision

`Finish` and `UsageReport` each accept a trailing optional `?bool $complete = null`.
For a stream, `complete` has these meanings.

- `true`: the provider's end marker was read.
- `false`: the stream ended before it, through EOF, a throw, or the consumer abandoning the generator.
- `null`: the source can't tell.

| Provider or adapter | End marker |
| --- | --- |
| OpenAI-compatible and its subclasses | `data: [DONE]`, or a usage chunk at or after the `finish_reason` chunk |
| Anthropic | `message_stop` |
| OpenAI Responses | `response.completed`, `response.incomplete` or `response.failed` |
| Gemini | A chunk carrying `finishReason` or `promptFeedback.blockReason`, followed by the end of the stream with no partial line held |
| `CliProvider` | A `ClaudeCliVendorAdapter` `result` event and a clean exit |
| `StreamsEventsFromResponses` | A `chat()` response it received whole |

A clean stream through any other streaming adapter reports `complete: null`. For adapters using
the blocking fallback for `streamEvents()`, a parsed result and a clean exit give `complete: true`.

For OpenAI-compatible streams a usage chunk at or after the `finish_reason` chunk also ends the
stream (since 0.24.1). OpenAI sends that chunk last before `[DONE]`. Waiting on for `[DONE]`
reported a fully generated, fully metered answer as cut off when the connection closed or
stalled first, and a consumer retrying it started a second billable generation. A late `error`
frame after the usage chunk is no longer read, which is the cheaper of the two failures.

The finish reason keeps its existing meaning. Receiving `[DONE]` without a `finish_reason`
still yields `Finish(Error)` with `complete: true`. A stream's `UsageReport::$complete` matches
its `Finish::$complete`, or is `false` when the stream ends without a `Finish`. Blocking
`chat()` and `structured()` report `true` on success and `null` when they throw.

When a stream ends without a `Finish`, the provider recovers exact usage by scanning only
the rest of the current chunk already in the parser's memory. The scan skips malformed lines
and the partial last line and stops at the first oversized line or `[DONE]` (since 0.24.2).
OpenAI-compatible providers merge held usage frames field by field (since 0.24.2). Other
providers take the last held usage frame. The scan never reads the network, yields events,
or throws.

## Consequences

- Third-party providers report `null` until they set the field.
- On abandonment, the provider can report exact usage from buffered frames without another
  network read.

## Alternatives

- A new event type would make consumers track a second terminal signal alongside `Finish`.
- A field on `UsageReport` alone would require stream consumers to register a usage listener
  to learn whether the provider's end marker was read.
