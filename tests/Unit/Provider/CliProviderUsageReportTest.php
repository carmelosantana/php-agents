<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Contract\UsageListener;
use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Exception\PlanLimitException;
use CarmeloSantana\PHPAgents\Provider\Cli\ClaudeCliVendorAdapter;
use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessChunk;
use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessResult;
use CarmeloSantana\PHPAgents\Provider\Cli\CodexCliVendorAdapter;
use CarmeloSantana\PHPAgents\Provider\CliProvider;
use CarmeloSantana\PHPAgents\Provider\Stream\Finish;
use CarmeloSantana\PHPAgents\Provider\Stream\TextDelta;
use CarmeloSantana\PHPAgents\Provider\Usage;
use CarmeloSantana\PHPAgents\Provider\UsageReport;
use Tests\Support\Http\UsageFixtures;
use Tests\Support\Runtime\FakeCliRuntime;

test('CliProviderUsageReport reports once per run with null vendor IDs', function () {
    $fixture = UsageFixtures::for(CliProvider::class);
    $response = $fixture->chat();

    expect($fixture->inferenceRequests)->toHaveCount(1)
        ->and($fixture->reports)->toHaveCount(1)
        ->and($fixture->reports[0]->operation)->toBe('chat')
        ->and($fixture->reports[0]->complete)->toBeTrue()
        ->and($fixture->reports[0]->requestId)->toBeNull()
        ->and($fixture->reports[0]->responseId)->toBeNull()
        ->and($fixture->reports[0]->usage)->toEqual($response->usage);
});

test('CliProviderUsageReport labels a structured run once', function () {
    $fixture = UsageFixtures::for(CliProvider::class);
    $result = $fixture->structuredPaths()['plain JSON']();

    expect($result)->toBe(['answer' => UsageFixtures::MARKER])
        ->and($fixture->inferenceRequests)->toHaveCount(1)
        ->and($fixture->reports)->toHaveCount(1)
        ->and($fixture->reports[0]->operation)->toBe('structured');
});

test('CliProviderUsageReport reports a nonzero exit with parsed output as failed', function () {
    $runtime = (new FakeCliRuntime())->withResult(new CliProcessResult(
        1,
        '{"result":"Partial answer","model":"resolved-model","usage":{"input_tokens":12,"output_tokens":5}}',
    ));
    $listener = cliUsageReportCollector();
    $provider = (new CliProvider('requested-model', new ClaudeCliVendorAdapter(), $runtime))
        ->withUsageListener($listener);

    $response = $provider->chat([]);

    expect($response->content)->toBe('Partial answer')
        ->and($response->finishReason)->toBe(ProviderFinishReason::Stop)
        ->and($listener->reports)->toHaveCount(1)
        ->and($listener->reports[0]->failed)->toBeTrue()
        ->and($listener->reports[0]->finishReason)->toBe(ProviderFinishReason::Error)
        ->and($listener->reports[0]->model)->toBe('requested-model')
        ->and($listener->reports[0]->usage)->toEqual($response->usage)
        ->and($listener->reports[0]->complete)->toBeTrue();
});

test('CliProviderUsageReport logs only the class of a throwing listener', function () {
    $fixture = UsageFixtures::for(CliProvider::class);
    $provider = $fixture->withThrowingListener();

    expect($fixture->chat($provider))->toEqual($fixture->chat($fixture->original))
        ->and($fixture->warnings)->toBe([
            ['Usage listener failed.', ['exception_class' => LogicException::class]],
        ]);
});

test('CliProviderUsageReport preserves constructor calls without a logger', function () {
    $runtime = (new FakeCliRuntime())->withResult(new CliProcessResult(0, '{"result":"Ready"}'));
    $provider = new CliProvider('requested-model', new ClaudeCliVendorAdapter(), $runtime);

    expect($provider->chat([])->content)->toBe('Ready');
});

test('CliProviderUsageReport keeps usage parsed before the consumer abandons a stream', function () {
    $runtime = (new FakeCliRuntime())->withChunks([
        new CliProcessChunk(content: '{"type":"assistant","message":{"content":[{"type":"text","text":"Partial"}],'
            . '"model":"resolved-model","usage":{"input_tokens":12,"output_tokens":5}}}' . "\n"),
        new CliProcessChunk(isLast: true),
    ]);
    $listener = cliUsageReportCollector();
    $provider = (new CliProvider('requested-model', new ClaudeCliVendorAdapter(), $runtime))
        ->withUsageListener($listener);

    $events = $provider->streamEvents([]);
    expect($events->current())->toEqual(new TextDelta('Partial'))
        ->and($listener->reports)->toBeEmpty();
    unset($events);

    expect($listener->reports)->toHaveCount(1)
        ->and($listener->reports[0]->complete)->toBeFalse()
        ->and($listener->reports[0]->operation)->toBe('stream')
        ->and($listener->reports[0]->failed)->toBeTrue()
        ->and($listener->reports[0]->model)->toBe('requested-model')
        ->and($listener->reports[0]->usage)->toEqual(new Usage(12, 5, 17));
});

test('CliProviderUsageReport reports complete by the time it yields Finish', function (array $chunks, bool $failed, bool $complete) {
    $runtime = (new FakeCliRuntime())->withChunks($chunks);
    $listener = cliUsageReportCollector();
    $provider = (new CliProvider('requested-model', new ClaudeCliVendorAdapter(), $runtime))
        ->withUsageListener($listener);

    $events = $provider->streamEvents([]);
    foreach ($events as $event) {
        if ($event instanceof Finish) {
            break;
        }
    }

    // Fails if either completion field keeps its null default or ignores the result marker.
    expect($events->current())->toBeInstanceOf(Finish::class)
        ->and($events->current()->complete)->toBe($complete)
        ->and($listener->reports)->toHaveCount(1)
        ->and($listener->reports[0]->complete)->toBe($complete)
        ->and($listener->reports[0]->failed)->toBe($failed)
        ->and($listener->reports[0]->finishReason)->toBe($failed ? ProviderFinishReason::Error : ProviderFinishReason::Stop);
    unset($events);

    expect($listener->reports)->toHaveCount(1);
})->with([
    'normal exit with result' => [[new CliProcessChunk(content: '{"type":"result","result":""}' . "\n", isLast: true)], false, true],
    'normal exit without result' => [[new CliProcessChunk(isLast: true)], false, false],
    'normal exit after assistant without result' => [[
        new CliProcessChunk(content: '{"type":"assistant","message":{"content":[{"type":"text","text":"Partial result"}]}}' . "\n", isLast: true),
    ], false, false],
    'normal exit with a split result and no trailing newline' => [[
        new CliProcessChunk(content: '{"type":"res'),
        new CliProcessChunk(content: 'ult","result":""}', isLast: true),
    ], false, true],
    'process error' => [[new CliProcessChunk(isLast: true, error: 'process failed')], true, false],
    'nonzero exit with result and without an error string' => [[
        new CliProcessChunk(content: '{"type":"result","result":""}' . "\n", isLast: true, exitCode: 1),
    ], true, false],
    'missing final chunk' => [[], true, false],
]);

test('CliProviderUsageReport reports a completed Codex turn split across chunks', function () {
    $output = (string) file_get_contents(__DIR__ . '/../../Fixtures/cli/codex-exec-structured.jsonl');
    $fragments = str_split(rtrim($output, "\n"), 7);
    $chunks = [];
    foreach ($fragments as $index => $fragment) {
        $chunks[] = new CliProcessChunk(content: $fragment, isLast: $index === array_key_last($fragments));
    }

    $runtime = (new FakeCliRuntime())->withChunks($chunks);
    $listener = cliUsageReportCollector();
    $provider = (new CliProvider('gpt-5.5', new CodexCliVendorAdapter(), $runtime))
        ->withUsageListener($listener);

    $events = $provider->streamEvents([]);
    expect($events->current())->toEqual(new TextDelta('{"ok":true}'));
    $events->next();

    expect($events->current())->toBeInstanceOf(Finish::class)
        ->and($events->current()->complete)->toBeTrue()
        ->and($listener->reports)->toHaveCount(1)
        ->and($listener->reports[0]->complete)->toBeTrue();
    $events->next();
    expect($events->valid())->toBeFalse();
});

test('CliProviderUsageReport reports incomplete Codex streams that throw', function (string $tail, string $exception, string $message) {
    $runtime = (new FakeCliRuntime())->withChunks([
        new CliProcessChunk(content: '{"type":"item.completed","item":{"type":"agent_message","text":"Partial"}}' . "\n"),
        new CliProcessChunk(content: $tail, isLast: true),
    ]);
    $listener = cliUsageReportCollector();
    $provider = (new CliProvider('gpt-5.5', new CodexCliVendorAdapter(), $runtime))
        ->withUsageListener($listener);

    $events = $provider->streamEvents([]);
    expect($events->current())->toEqual(new TextDelta('Partial'))
        ->and(fn () => $events->next())->toThrow($exception, $message)
        ->and($listener->reports)->toHaveCount(1)
        ->and($listener->reports[0]->complete)->toBeFalse()
        ->and($listener->reports[0]->finishReason)->toBe(ProviderFinishReason::Error);
})->with([
    'normal exit without turn.completed' => ['', RuntimeException::class, 'Codex CLI did not return a completed turn.'],
    'turn.failed' => [
        '{"type":"turn.failed","error":{"message":"You have reached your usage limit"}}',
        PlanLimitException::class,
        'Codex plan limit reached',
    ],
]);

function cliUsageReportCollector(): UsageListener
{
    return new class implements UsageListener {
        /** @var list<UsageReport> */
        public array $reports = [];

        public function onUsage(UsageReport $report): void
        {
            $this->reports[] = $report;
        }
    };
}
