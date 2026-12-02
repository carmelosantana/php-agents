<?php

declare(strict_types=1);

$completionMeaning = <<<'MARKDOWN'
    - `true`: the provider's end marker was read.
    - `false`: the stream ended before it, through EOF, a throw, or the consumer abandoning the generator.
    - `null`: the source can't tell.
    MARKDOWN;

test('ADR 0008 is indexed and records the meaning of stream completion', function () use ($completionMeaning) {
    $directory = dirname(__DIR__, 3) . '/docs/adr';
    $adrPath = $directory . '/0008-stream-completion.md';

    // Mutations: remove the ADR, remove its index link, or change its status or completion semantics.
    expect($adrPath)->toBeFile();
    expect((string) file_get_contents($directory . '/README.md'))->toContain('](0008-stream-completion.md)');
    expect((string) file_get_contents($adrPath))
        ->toContain("- Status: accepted (v0.23.0, 2026-12)\n")
        ->toContain($completionMeaning);
});

test('the Streaming Events section defines completion and lists each end marker', function () use ($completionMeaning) {
    $docs = dirname(__DIR__, 3) . '/docs';
    $providers = (string) file_get_contents($docs . '/PROVIDERS.md');
    $adr = (string) file_get_contents($docs . '/adr/0008-stream-completion.md');
    $endMarkers = <<<'MARKDOWN'
        | OpenAI-compatible and its subclasses | `data: [DONE]`, or a usage chunk at or after the `finish_reason` chunk |
        | Anthropic | `message_stop` |
        | OpenAI Responses | `response.completed`, `response.incomplete` or `response.failed` |
        | Gemini | A chunk carrying `finishReason` or `promptFeedback.blockReason`, followed by the end of the stream with no partial line held |
        | `CliProvider` | The adapter's end event (Claude `result` or Codex `turn.completed`) and a clean exit |
        | `StreamsEventsFromResponses` | A `chat()` response it received whole |
        MARKDOWN;

    // Mutations: remove a completion value or end-marker row, or omit blocked prompts from the ADR.
    expect(preg_match('/^## Streaming Events\n(.*?)(?=^## |\z)/ms', $providers, $section))->toBe(1);
    expect($section[1])->toContain($completionMeaning, $endMarkers);
    expect($adr)->toContain('| OpenAI-compatible and its subclasses | `data: [DONE]`, or a usage chunk at or after the `finish_reason` chunk |');
    expect($adr)->toContain('| Gemini | A chunk carrying `finishReason` or `promptFeedback.blockReason`, followed by the end of the stream with no partial line held |');
});

test('the Usage listener section lists complete as a report field', function () {
    $providers = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/PROVIDERS.md');

    // Mutation: remove the complete field from the usage listener table.
    expect(preg_match('/^## Usage listener\n(.*?)(?=^## |\z)/ms', $providers, $section))->toBe(1);
    expect($section[1])->toContain('| `complete` |');
});

test('the 0.23.0 upgrade notes cover completion fields and usage recovery', function () {
    $upgrading = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/UPGRADING.md');

    // Mutations: remove the 0.23.0 section, either field from Added, or the held-bytes behaviour row.
    expect(preg_match('/^## Upgrading to 0\.23\.0\n(.*?)(?=^## |\z)/ms', $upgrading, $section))->toBe(1);
    expect(preg_match('/^### Added\n(.*?)(?=^### |\z)/ms', $section[1], $added))->toBe(1);
    expect($added[1])->toContain('| `Finish::$complete` and `UsageReport::$complete` |');
    expect(preg_match('/^### Behaviour changes\n(.*?)(?=^### |\z)/ms', $section[1], $behaviour))->toBe(1);
    expect($behaviour[1])->toContain('| When a consumer abandons an SSE stream, the usage listener can report exact usage from bytes already held by the parser.');
});

test('the 0.23.0 upgrade notes cover :dataset', function (string $rowStart, array $details) {
    $upgrading = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/UPGRADING.md');

    expect(preg_match('/^## Upgrading to 0\.23\.0\n(.*?)(?=^## |\z)/ms', $upgrading, $section))->toBe(1);
    expect(preg_match('/^### Behaviour changes\n(.*?)(?=^### |\z)/ms', $section[1], $behaviour))->toBe(1);
    expect(preg_match('/^\| ' . preg_quote($rowStart, '/') . '[^\n]*$/m', $behaviour[1], $row))->toBe(1);
    expect($row[0])->toContain(...$details);
})->with([
    // Mutations: omit the parser row or omit its effect on direct callers.
    'the parser sentinel' => ['`SseStreamParser::events()`', [
        'now ends at `data: [DONE]`. Previously it skipped the sentinel and kept reading.',
        'Direct callers of `SseStreamParser` that rely on payloads after `[DONE]`',
    ]],
    // Mutation: omit the Finish timing for servers that keep the connection open without [DONE].
    'the OpenAI-compatible finish timing' => ['OpenAI-compatible streams', [
        'the first usage chunk after the finish reason',
        'a server sends usage, omits `[DONE]`, and keeps the connection open',
        'the stream waits for EOF or the idle timeout',
        'EOF yields `Finish` with `complete: false`. The idle timeout throws `TimeoutException`.',
    ]],
]);

test('the 0.24.1 upgrade notes cover the usage-frame finish, data: spacing and error-frame usage', function () {
    $upgrading = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/UPGRADING.md');

    // Mutations: remove the 0.24.1 section or any of its three rows.
    expect(preg_match('/^## Upgrading to 0\.24\.1\n(.*?)(?=^## Upgrading to |\z)/ms', $upgrading, $section))->toBe(1);
    expect($section[1])
        ->toContain('yield `Finish` with `complete: true` at the usage chunk after the finish reason')
        ->toContain('`data:` lines with or without the space after the colon')
        ->toContain('usage carried on an in-band error frame');
});

test('the 0.24.2 stream documentation covers usage merging, padded sentinels and held usage recovery', function () {
    $docs = dirname(__DIR__, 3) . '/docs';
    $upgrading = (string) file_get_contents($docs . '/UPGRADING.md');
    $mergeRule = 'OpenAI-compatible providers merge held usage frames field by field';

    // Mutations: omit the 0.24.2 section or one of its rows, or document only the last usage frame winning.
    expect(preg_match('/^## Upgrading to 0\.24\.2\n(.*?)(?=^## Upgrading to |\z)/ms', $upgrading, $section))->toBe(1);
    expect($section[1])->toContain(
        'merged field by field',
        '`[DONE]` padded with spaces or tabs',
        'usage held before a line over the cap',
    );
    expect((string) file_get_contents($docs . '/PROVIDERS.md'))->toContain($mergeRule);
    expect((string) file_get_contents($docs . '/adr/0008-stream-completion.md'))->toContain($mergeRule);
});
