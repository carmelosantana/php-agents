<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Config\ModelDefinition;
use CarmeloSantana\PHPAgents\Contract\CliRuntimeInterface;
use CarmeloSantana\PHPAgents\Contract\CliVendorAdapterInterface;
use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Exception\ProviderException;
use CarmeloSantana\PHPAgents\Message\AssistantMessage;
use CarmeloSantana\PHPAgents\Message\SystemMessage;
use CarmeloSantana\PHPAgents\Message\ToolResultMessage;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\Cli\ClaudeCliVendorAdapter;
use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessChunk;
use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessRequest;
use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessResult;
use CarmeloSantana\PHPAgents\Provider\CliProvider;
use CarmeloSantana\PHPAgents\Provider\RequestLimits;
use CarmeloSantana\PHPAgents\Provider\Response;
use CarmeloSantana\PHPAgents\Provider\Stream\Finish;
use CarmeloSantana\PHPAgents\Provider\Stream\TextDelta;
use CarmeloSantana\PHPAgents\Provider\Stream\Tick;
use CarmeloSantana\PHPAgents\Provider\Stream\ToolInputDelta;
use CarmeloSantana\PHPAgents\Provider\Stream\ToolInputEnd;
use CarmeloSantana\PHPAgents\Provider\Stream\ToolInputStart;
use CarmeloSantana\PHPAgents\Provider\Usage;
use CarmeloSantana\PHPAgents\Tool\ToolCall;
use CarmeloSantana\PHPAgents\Tool\ToolResult;
use Tests\Support\Runtime\FakeCliRuntime;

function makeCliProvider(FakeCliRuntime $runtime, string $model = 'sonnet'): CliProvider
{
    return new CliProvider($model, new ClaudeCliVendorAdapter(), $runtime);
}

test('chat builds raw-LLM argv and parses the SDK result json', function () {
    $runtime = (new FakeCliRuntime())->withResult(new CliProcessResult(
        exitCode: 0,
        stdout: json_encode([
            'result' => 'Hello from Claude',
            'model' => 'claude-sonnet-4-6',
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 12, 'output_tokens' => 5],
        ]),
    ));

    $provider = makeCliProvider($runtime);

    $response = $provider->chat([
        new SystemMessage('You are terse.'),
        new UserMessage('Hi'),
    ]);

    $args = $runtime->lastRequest->arguments;

    expect($args)->toContain('-p')
        ->and($args)->toContain('--tools')
        ->and($args)->toContain('--strict-mcp-config')
        ->and($args)->toContain('--bare')
        ->and($args)->toContain('--no-session-persistence');

    // --model carries the configured model id
    $modelIdx = array_search('--model', $args, true);
    expect($args[$modelIdx + 1])->toBe('sonnet');

    // system message is hoisted to --system-prompt, not the stdin transcript
    $sysIdx = array_search('--system-prompt', $args, true);
    expect($args[$sysIdx + 1])->toBe('You are terse.')
        ->and($runtime->lastRequest->stdin)->toContain('User: Hi')
        ->and($runtime->lastRequest->stdin)->not->toContain('terse');

    expect($response->content)->toBe('Hello from Claude')
        ->and($response->model)->toBe('claude-sonnet-4-6')
        ->and($response->finishReason)->toBe(ProviderFinishReason::Stop)
        ->and($response->usage->promptTokens)->toBe(12)
        ->and($response->usage->completionTokens)->toBe(5)
        ->and($response->usage->totalTokens)->toBe(17);
});

test('structured passes the schema to Claude as a native CLI argument', function () {
    $schema = '{"type":"object","properties":{"ok":{"type":"boolean"}},"required":["ok"]}';
    $runtime = (new FakeCliRuntime())->withResult(new CliProcessResult(0, '{"result":"{\"ok\":true}"}'));

    $result = makeCliProvider($runtime)->structured([new UserMessage('Confirm success')], $schema);

    $arguments = $runtime->lastRequest->arguments;
    $schemaIndex = array_search('--json-schema', $arguments, true);

    expect($schemaIndex)->not->toBeFalse()
        ->and($arguments[$schemaIndex + 1])->toBe($schema)
        ->and($result)->toBe(['ok' => true]);
});

test('structured reads native output from the recorded Claude result', function () {
    $fixture = file_get_contents(__DIR__ . '/../../Fixtures/cli/claude-json-structured.json');
    $data = json_decode($fixture, true, flags: JSON_THROW_ON_ERROR);
    $data['result'] = 'Confirmed.';
    $runtime = (new FakeCliRuntime())->withResult(new CliProcessResult(0, json_encode($data, JSON_THROW_ON_ERROR)));

    $result = makeCliProvider($runtime)->structured([new UserMessage('Confirm success')], '{"type":"object"}');

    expect($result)->toBe(['ok' => true]);
});

test('cache tokens are folded into prompt tokens', function () {
    $runtime = (new FakeCliRuntime())->withResult(new CliProcessResult(0, json_encode([
        'result' => 'ok',
        'usage' => [
            'input_tokens' => 10,
            'cache_read_input_tokens' => 90,
            'cache_creation_input_tokens' => 5,
            'output_tokens' => 3,
        ],
    ])));

    $response = makeCliProvider($runtime)->chat([new UserMessage('x')]);

    expect($response->usage->promptTokens)->toBe(105)
        ->and($response->usage->completionTokens)->toBe(3);
});

test('tool-call and tool-result history is flattened into the prompt', function () {
    $runtime = (new FakeCliRuntime())->withResult(new CliProcessResult(0, json_encode(['result' => 'done'])));

    makeCliProvider($runtime)->chat([
        new UserMessage('weather?'),
        new AssistantMessage('let me check', [new ToolCall('call_1', 'lookup_weather', ['city' => 'Miami'])]),
        new ToolResultMessage(ToolResult::success('Sunny')->withCallId('call_1')),
    ]);

    $stdin = $runtime->lastRequest->stdin;

    expect($stdin)->toContain('User: weather?')
        ->and($stdin)->toContain('lookup_weather')
        ->and($stdin)->toContain('Miami')
        ->and($stdin)->toContain('Sunny');
});

test('stream parses the real CLI NDJSON envelope (system/stream_event/assistant/result) without double-counting', function () {
    // Mirrors the actual `claude --output-format stream-json --include-partial-messages`
    // wire format: init metadata, partial deltas, a full assistant message that
    // restates the text, then a terminal result that restates it again + usage.
    $events = [
        json_encode(['type' => 'system', 'subtype' => 'init', 'model' => 'claude-sonnet-4-6']),
        json_encode(['type' => 'stream_event', 'event' => ['delta' => ['type' => 'text_delta', 'text' => 'Hel']]]),
        json_encode(['type' => 'stream_event', 'event' => ['delta' => ['type' => 'text_delta', 'text' => 'lo']]]),
        json_encode(['type' => 'assistant', 'message' => [
            'model' => 'claude-sonnet-4-6',
            'content' => [['type' => 'text', 'text' => 'Hello']],
        ]]),
        json_encode(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => 'Hello', 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 4, 'output_tokens' => 2]]),
    ];
    $ndjson = implode("\n", $events) . "\n";

    // Split mid-line to exercise the buffer carry between chunks.
    $half = (int) (strlen($ndjson) / 2);
    $runtime = (new FakeCliRuntime())->withChunks([
        new CliProcessChunk(content: substr($ndjson, 0, $half)),
        new CliProcessChunk(content: substr($ndjson, $half), isLast: true),
    ]);

    $provider = makeCliProvider($runtime);

    $content = '';
    $usage = null;
    foreach ($provider->stream([new UserMessage('hi')]) as $response) {
        $content .= $response->content;
        $usage = $response->usage ?? $usage;
    }

    // 'Hello' once — not 'HelloHelloHello' from delta + assistant + result.
    expect($content)->toBe('Hello')
        ->and($usage)->not->toBeNull()
        ->and($usage->completionTokens)->toBe(2);

    expect($runtime->lastRequest->arguments)->toContain('stream-json');
});

test('stream falls back to the assistant full message when no partial deltas arrive', function () {
    // Without --include-partial-messages there are no stream_event lines; the
    // assistant event is the only source of text and must not be dropped.
    $events = [
        json_encode(['type' => 'system', 'subtype' => 'init']),
        json_encode(['type' => 'assistant', 'message' => [
            'model' => 'claude-opus-4-8',
            'content' => [['type' => 'text', 'text' => 'Full answer.']],
        ]]),
        json_encode(['type' => 'result', 'is_error' => false, 'result' => 'Full answer.', 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 6, 'output_tokens' => 3]]),
    ];
    $ndjson = implode("\n", $events) . "\n";

    $runtime = (new FakeCliRuntime())->withChunks([new CliProcessChunk(content: $ndjson, isLast: true)]);

    $content = '';
    foreach (makeCliProvider($runtime)->stream([new UserMessage('hi')]) as $response) {
        $content .= $response->content;
    }

    expect($content)->toBe('Full answer.');
});

test('stream surfaces a CLI is_error result as an exception', function () {
    $events = [
        json_encode(['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'Not logged in']]]]),
        json_encode(['type' => 'result', 'is_error' => true, 'result' => 'Not logged in · Please run /login']),
    ];
    $runtime = (new FakeCliRuntime())->withChunks([
        new CliProcessChunk(content: implode("\n", $events) . "\n", isLast: true),
    ]);

    expect(function () use ($runtime) {
        foreach (makeCliProvider($runtime)->stream([new UserMessage('hi')]) as $_) {
            // drain
        }
    })->toThrow(RuntimeException::class, 'Not logged in');
});

test('non-zero exit raises a descriptive error', function () {
    $runtime = (new FakeCliRuntime())->withResult(new CliProcessResult(1, '', 'not logged in'));

    expect(fn() => makeCliProvider($runtime)->chat([new UserMessage('hi')]))
        ->toThrow(RuntimeException::class, 'not logged in');
});

test('structured is_error json surfaces the CLI message', function () {
    // The CLI exits non-zero but emits a structured error (e.g. not logged in).
    $runtime = (new FakeCliRuntime())->withResult(new CliProcessResult(1, json_encode([
        'type' => 'result',
        'is_error' => true,
        'result' => 'Not logged in · Please run /login',
    ])));

    expect(fn() => makeCliProvider($runtime)->chat([new UserMessage('hi')]))
        ->toThrow(RuntimeException::class, 'Not logged in');
});

test('withModel swaps the model used in argv', function () {
    $runtime = (new FakeCliRuntime())->withResult(new CliProcessResult(0, json_encode(['result' => 'ok'])));

    $provider = makeCliProvider($runtime, 'sonnet')->withModel('opus');
    $provider->chat([new UserMessage('hi')]);

    $args = $runtime->lastRequest->arguments;
    $modelIdx = array_search('--model', $args, true);

    expect($provider->getModel())->toBe('opus')
        ->and($args[$modelIdx + 1])->toBe('opus');
});

test('isAvailable and models delegate to runtime and adapter', function () {
    $runtime = (new FakeCliRuntime())->withAvailability(false);
    $provider = makeCliProvider($runtime);

    expect($provider->isAvailable())->toBeFalse();

    $models = makeCliProvider((new FakeCliRuntime()))->models();
    expect($models)->not->toBeEmpty()
        ->and($models[0]->provider)->toBe('claude-cli');
});

/**
 * @param list<array<string, mixed>> $events
 */
function cliNdjson(array $events): string
{
    return implode("\n", array_map(static fn(array $event): string => (string) json_encode($event), $events)) . "\n";
}

test('streamEvents yields a TextDelta per streamed fragment and one Finish with the result usage', function () {
    $runtime = (new FakeCliRuntime())->withChunks([
        new CliProcessChunk(content: cliNdjson([
            ['type' => 'system', 'subtype' => 'init', 'model' => 'claude-sonnet-4-6'],
            ['type' => 'stream_event', 'event' => ['delta' => ['type' => 'text_delta', 'text' => 'Hel']]],
        ])),
        new CliProcessChunk(content: cliNdjson([
            ['type' => 'stream_event', 'event' => ['delta' => ['type' => 'text_delta', 'text' => 'lo']]],
        ])),
        new CliProcessChunk(content: cliNdjson([
            ['type' => 'assistant', 'message' => ['model' => 'claude-sonnet-4-6', 'content' => [['type' => 'text', 'text' => 'Hello']]]],
            ['type' => 'result', 'is_error' => false, 'result' => 'Hello', 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 4, 'output_tokens' => 2]],
        ]), isLast: true),
    ]);

    $events = iterator_to_array(makeCliProvider($runtime)->streamEvents([new UserMessage('hi')]), false);

    expect($events)->toEqual([
        new TextDelta('Hel'),
        new TextDelta('lo'),
        new Finish(ProviderFinishReason::Stop, '', new Usage(4, 2, 6), 'sonnet', complete: true),
    ])->and(array_filter($events, static fn(object $event): bool => $event instanceof Tick))->toBe([]);
});

test('streamEvents finishes with Error when the runtime reports a process error', function () {
    $runtime = (new FakeCliRuntime())->withChunks([
        new CliProcessChunk(content: cliNdjson([
            ['type' => 'stream_event', 'event' => ['delta' => ['type' => 'text_delta', 'text' => 'Partial']]],
        ])),
        new CliProcessChunk(isLast: true, exitCode: 137, error: 'killed'),
    ]);

    $events = iterator_to_array(makeCliProvider($runtime)->streamEvents([new UserMessage('hi')]), false);

    expect($events)->toEqual([
        new TextDelta('Partial'),
        new Finish(ProviderFinishReason::Error, '', null, 'sonnet', complete: false),
    ]);
});

test('streamEvents turns a non-streaming adapter response into deltas, whole-call tool events and one Finish', function () {
    $adapter = new class implements CliVendorAdapterInterface {
        public function binaryName(): string
        {
            return 'fake-cli';
        }

        public function buildRequest(array $messages, array $tools, array $options, string $model, bool $stream): CliProcessRequest
        {
            return new CliProcessRequest(binary: 'fake-cli', arguments: [], stdin: '', model: $model);
        }

        public function parseResult(CliProcessResult $result, string $model): Response
        {
            return new Response(
                content: 'Checking.',
                finishReason: ProviderFinishReason::ToolUse,
                toolCalls: [new ToolCall('call_7', 'lookup_weather', ['city' => 'Miami'])],
                model: 'fake-model-1',
                usage: new Usage(8, 3, 11),
            );
        }

        public function parseChunk(CliProcessChunk $chunk, string $model, array &$carry): ?Response
        {
            return null;
        }

        public function isStreamingSupported(): bool
        {
            return false;
        }

        /** @return ModelDefinition[] */
        public function discoverModels(CliRuntimeInterface $runtime): array
        {
            return [];
        }
    };

    $provider = new CliProvider('fake', $adapter, new FakeCliRuntime());
    $events = iterator_to_array($provider->streamEvents([new UserMessage('weather?')]), false);

    expect($events)->toEqual([
        new TextDelta('Checking.'),
        new ToolInputStart(0, 'call_7', 'lookup_weather'),
        new ToolInputDelta(0, 'call_7', '{"city":"Miami"}'),
        new ToolInputEnd(0, 'call_7', 'lookup_weather', ['city' => 'Miami']),
        new Finish(ProviderFinishReason::ToolUse, '', new Usage(8, 3, 11), 'fake-model-1', complete: true),
    ]);
});

test('stream projects the events: text deltas, then one terminal chunk with reason and usage', function () {
    $runtime = (new FakeCliRuntime())->withChunks([new CliProcessChunk(content: cliNdjson([
        ['type' => 'assistant', 'message' => ['model' => 'claude-opus-4-8', 'content' => [['type' => 'text', 'text' => 'Full answer.']]]],
        ['type' => 'result', 'is_error' => false, 'result' => 'Full answer.', 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 6, 'output_tokens' => 3]],
    ]), isLast: true)]);

    $chunks = iterator_to_array(makeCliProvider($runtime)->stream([new UserMessage('hi')]), false);

    expect($chunks)->toHaveCount(2)
        ->and($chunks[0]->content)->toBe('Full answer.')
        ->and($chunks[0]->usage)->toBeNull()
        ->and($chunks[1]->content)->toBe('')
        ->and($chunks[1]->finishReason)->toBe(ProviderFinishReason::Stop)
        ->and($chunks[1]->usage?->totalTokens)->toBe(9);
});

test('abandoning streamEvents releases the runtime process stream', function () {
    $runtime = new class implements CliRuntimeInterface {
        public bool $released = false;

        public function isAvailable(string $binary): bool
        {
            return true;
        }

        public function run(CliProcessRequest $request): CliProcessResult
        {
            return new CliProcessResult(0, '');
        }

        public function stream(CliProcessRequest $request): iterable
        {
            try {
                yield new CliProcessChunk(content: cliNdjson([
                    ['type' => 'stream_event', 'event' => ['delta' => ['type' => 'text_delta', 'text' => 'first']]],
                ]));
                yield new CliProcessChunk(content: cliNdjson([
                    ['type' => 'stream_event', 'event' => ['delta' => ['type' => 'text_delta', 'text' => 'second']]],
                ]), isLast: true);
            } finally {
                $this->released = true;
            }
        }
    };

    $events = (new CliProvider('sonnet', new ClaudeCliVendorAdapter(), $runtime))->streamEvents([new UserMessage('hi')]);
    foreach ($events as $event) {
        expect($event)->toEqual(new TextDelta('first'));
        break;
    }

    expect($runtime->released)->toBeFalse();
    unset($events);
    expect($runtime->released)->toBeTrue();
});

/**
 * A non-streaming adapter whose one response carries $calls and finishes with $reason.
 *
 * @param list<ToolCall> $calls
 */
function cliToolCallAdapter(array $calls, ProviderFinishReason $reason = ProviderFinishReason::ToolUse): CliVendorAdapterInterface
{
    return new class ($calls, $reason) implements CliVendorAdapterInterface {
        /** @param list<ToolCall> $calls */
        public function __construct(private array $calls, private ProviderFinishReason $reason) {}

        public function binaryName(): string
        {
            return 'fake-cli';
        }

        public function buildRequest(array $messages, array $tools, array $options, string $model, bool $stream): CliProcessRequest
        {
            return new CliProcessRequest(binary: 'fake-cli', arguments: [], stdin: '', model: $model);
        }

        public function parseResult(CliProcessResult $result, string $model): Response
        {
            return new Response(content: '', finishReason: $this->reason, toolCalls: $this->calls, model: 'fake-model-1');
        }

        public function parseChunk(CliProcessChunk $chunk, string $model, array &$carry): ?Response
        {
            return null;
        }

        public function isStreamingSupported(): bool
        {
            return false;
        }

        /** @return ModelDefinition[] */
        public function discoverModels(CliRuntimeInterface $runtime): array
        {
            return [];
        }
    };
}

test('streamEvents drops a call over the tool-argument caps and finishes a tool stop with Error', function (array $badArguments, RequestLimits $limits) {
    $adapter = cliToolCallAdapter([new ToolCall('c1', 'lookup', $badArguments), new ToolCall('c2', 'now', [])]);
    $provider = new CliProvider('fake', $adapter, new FakeCliRuntime(), $limits);

    $events = iterator_to_array($provider->streamEvents([new UserMessage('Hi')]), false);
    $ends = array_values(array_filter($events, fn($e) => $e instanceof ToolInputEnd));

    expect($ends)->toEqual([new ToolInputEnd(1, 'c2', 'now', [])])
        // The dropped call's arguments are checked before any delta, so only c2's is yielded.
        ->and(array_map(fn($e) => $e::class, array_slice($events, 0, 3)))->toBe([ToolInputStart::class, ToolInputStart::class, ToolInputDelta::class])
        ->and(array_values(array_filter($events, fn($e) => $e instanceof ToolInputDelta)))->toEqual([new ToolInputDelta(1, 'c2', '{}')])
        ->and(end($events))->toEqual(new Finish(ProviderFinishReason::Error, '', null, 'fake-model-1', complete: true));
})->with(fn() => [
    'bytes' => [['q' => str_repeat('x', 40)], new RequestLimits(maxToolArgumentBytes: 32)],
    'depth' => [['q' => ['r' => [1]]], new RequestLimits(maxToolArgumentDepth: 2)],
    'default depth' => [json_decode(str_repeat('{"a":', 65) . '1' . str_repeat('}', 65), true), new RequestLimits()],
]);

test('streamEvents keeps a max-tokens stop when it drops a call', function () {
    $adapter = cliToolCallAdapter([new ToolCall('c1', 'lookup', ['q' => str_repeat('x', 40)])], ProviderFinishReason::MaxTokens);
    $provider = new CliProvider('fake', $adapter, new FakeCliRuntime(), new RequestLimits(maxToolArgumentBytes: 32));

    $events = iterator_to_array($provider->streamEvents([new UserMessage('Hi')]), false);

    expect(array_filter($events, fn($e) => $e instanceof ToolInputEnd))->toBe([])
        ->and(end($events)->reason)->toBe(ProviderFinishReason::MaxTokens);
});

test('chat drops a call over the tool-argument caps and ends a tool stop as Error', function () {
    $adapter = cliToolCallAdapter([new ToolCall('c1', 'lookup', ['q' => str_repeat('x', 40)]), new ToolCall('c2', 'now', [])]);
    $provider = new CliProvider('fake', $adapter, new FakeCliRuntime(), new RequestLimits(maxToolArgumentBytes: 32));

    $response = $provider->chat([new UserMessage('Hi')]);

    expect($response->finishReason)->toBe(ProviderFinishReason::Error)
        ->and($response->toolCalls)->toEqual([new ToolCall('c2', 'now', [])]);
});

test('withModel keeps the request limits', function () {
    $adapter = cliToolCallAdapter([new ToolCall('c1', 'lookup', ['q' => str_repeat('x', 40)])]);
    $provider = (new CliProvider('fake', $adapter, new FakeCliRuntime(), new RequestLimits(maxToolArgumentBytes: 32)))->withModel('other');

    expect($provider->chat([new UserMessage('Hi')])->toolCalls)->toBe([]);
});

test('withRequestLimits returns a copy with new limits and requestLimits reads them', function () {
    $adapter = cliToolCallAdapter([new ToolCall('c1', 'lookup', ['q' => str_repeat('x', 40)])]);
    $original = new CliProvider('fake', $adapter, new FakeCliRuntime());
    $limits = new RequestLimits(maxToolArgumentBytes: 32);
    $capped = $original->withRequestLimits($limits);

    expect($capped)->not->toBe($original)
        ->and($capped->requestLimits())->toBe($limits)
        ->and($original->requestLimits()->maxToolArgumentBytes)->toBe(RequestLimits::DEFAULT_MAX_TOOL_ARGUMENT_BYTES)
        ->and($capped->chat([new UserMessage('Hi')])->toolCalls)->toBe([])
        ->and($original->chat([new UserMessage('Hi')])->toolCalls)->toHaveCount(1);
});

test('chat and streamEvents agree on Error when a Stop with tool calls drops one', function () {
    $adapter = cliToolCallAdapter([new ToolCall('c1', 'lookup', ['q' => str_repeat('x', 40)])], ProviderFinishReason::Stop);
    $provider = new CliProvider('fake', $adapter, new FakeCliRuntime(), new RequestLimits(maxToolArgumentBytes: 32));

    $events = iterator_to_array($provider->streamEvents([new UserMessage('Hi')]), false);

    expect($provider->chat([new UserMessage('Hi')])->finishReason)->toBe(ProviderFinishReason::Error)
        ->and(end($events)->reason)->toBe(ProviderFinishReason::Error);
});

test('streamEvents stops reading CLI output past maxResponseBytes and throws', function () {
    $chunk = new CliProcessChunk(content: cliNdjson([
        ['type' => 'stream_event', 'event' => ['delta' => ['type' => 'text_delta', 'text' => str_repeat('x', 40)]]],
    ]));
    $runtime = new class($chunk) implements \CarmeloSantana\PHPAgents\Contract\CliRuntimeInterface {
        public int $pulled = 0;

        public function __construct(private CliProcessChunk $chunk) {}

        public function isAvailable(string $binary): bool
        {
            return true;
        }

        public function run(\CarmeloSantana\PHPAgents\Provider\Cli\CliProcessRequest $request): CliProcessResult
        {
            return new CliProcessResult(0, '');
        }

        public function stream(\CarmeloSantana\PHPAgents\Provider\Cli\CliProcessRequest $request): iterable
        {
            // A runaway process: far more output than the cap (bounded so a failing test ends).
            while ($this->pulled < 1000) {
                $this->pulled++;
                yield $this->chunk;
            }
            yield new CliProcessChunk(isLast: true);
        }
    };
    $provider = new CliProvider('sonnet', new ClaudeCliVendorAdapter(), $runtime, new RequestLimits(maxResponseBytes: 400));
    $error = null;

    try {
        iterator_to_array($provider->streamEvents([new UserMessage('hi')]), false);
    } catch (ProviderException $e) {
        $error = $e;
    }

    expect($runtime->pulled)->toBeLessThan(10)
        ->and($error)->toBeInstanceOf(ProviderException::class)
        ->and((string) $error?->getMessage())->toContain('exceeded 400 bytes');
});

test('chat refuses CLI output past maxResponseBytes', function () {
    $runtime = (new FakeCliRuntime())->withResult(new CliProcessResult(0, (string) json_encode(['result' => str_repeat('x', 500)])));
    $provider = new CliProvider('sonnet', new ClaudeCliVendorAdapter(), $runtime, new RequestLimits(maxResponseBytes: 400));

    $provider->chat([new UserMessage('hi')]);
})->throws(ProviderException::class, 'exceeded 400 bytes');

test('CliProvider caps CLI output at the default maxResponseBytes', function () {
    expect((new CliProvider('sonnet', new ClaudeCliVendorAdapter(), new FakeCliRuntime()))->requestLimits()->maxResponseBytes)
        ->toBe(RequestLimits::DEFAULT_MAX_RESPONSE_BYTES);
});

test('subscription tool turns produce host calls without executing callbacks or leaking envelope text', function () {
    $tool = new CarmeloSantana\PHPAgents\Tool\Tool('lookup', 'Lookup', [], fn () => throw new LogicException());
    $runtime = (new FakeCliRuntime())->withResult(new CliProcessResult(0, '{"stop_reason":"tool_use","structured_output":{"tool":"lookup","arguments":"{}","answer":""}}'));
    $provider = CarmeloSantana\PHPAgents\Provider\ProviderFactory::fromModelString('claude-subscription/sonnet', cliRuntime: $runtime);
    $messages = [new UserMessage('check')];
    $reply = $provider->chat($messages, [$tool]);
    expect($reply->finishReason)->toBe(ProviderFinishReason::ToolUse)
        ->and($reply->toolCalls[0]->name)->toBe('lookup')->and($reply->toolCalls[0]->arguments)->toBe([])
        ->and($runtime->lastRequest->stdin)->toContain('lookup');
    $events = iterator_to_array($provider->streamEvents($messages, [$tool]));
    expect($events[0])->toBeInstanceOf(ToolInputStart::class)
        ->and($events[2])->toBeInstanceOf(ToolInputEnd::class)
        ->and($events[3]->reason)->toBe(ProviderFinishReason::ToolUse);
    $runtime->withResult(new CliProcessResult(0, '{"stop_reason":"tool_use","structured_output":{"tool":"other","arguments":"{}","answer":""}}'));
    expect($provider->chat($messages, [$tool])->finishReason)->toBe(ProviderFinishReason::Error);
    $runtime->withResult(new CliProcessResult(0, '{"stop_reason":"tool_use","structured_output":{"tool":"","arguments":"{}","answer":"done"}}'));
    expect($provider->chat($messages, [$tool])->content)->toBe('done');
});
