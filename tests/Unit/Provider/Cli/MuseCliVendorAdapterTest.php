<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessChunk;
use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessResult;
use CarmeloSantana\PHPAgents\Provider\ProviderFactory;
use Tests\Support\Runtime\FakeCliRuntime;

test('Muse normalizes fragmented deltas, final text, model usage and schema files', function () {
    $json = <<<'JSONL'
    {"payload_type":"run.output.delta","payload":{"text":"hé"}}
    {"payload_type":"run.usage","payload":{"models":[{"model":"actual","input_tokens":17,"cached_tokens":2,"output_tokens":4,"reasoning_tokens":1}]}}
    {"payload_type":"run.terminal.completed","payload":{"text":"hé"}}
    JSONL;
    $runtime = (new FakeCliRuntime())->withResult(new CliProcessResult(0, $json));
    $provider = ProviderFactory::fromModelString('muse-cli/test', cliRuntime: $runtime);
    $messages = [new UserMessage('hello')];
    $result = $provider->chat($messages, options: ['json_schema' => '{}']);
    expect($result->content)->toBe('hé')->and($result->usage->totalTokens)->toBe(21)
        ->and($result->model)->toBe('actual')->and($runtime->lastRequest->files['schema.json'])->toBe('{}')
        ->and($runtime->lastRequest->files['prompt.txt'])->toBe('User: hello');
    $runtime->withChunks([...array_map(fn ($s) => new CliProcessChunk($s), str_split($json, 3)), new CliProcessChunk(isLast: true)]);
    $events = iterator_to_array($provider->streamEvents($messages));
    expect($events[0]->delta)->toBe('hé')->and(end($events)->complete)->toBeTrue()
        ->and(end($events)->usage->reasoningTokens)->toBe(1)->and($events)->toHaveCount(2);
});

test('Muse rejects incomplete turns and classifies failures without echoing diagnostics', function (string $line, string $expected) {
    $runtime = (new FakeCliRuntime())->withResult(new CliProcessResult(1, $line, 'private'));
    $provider = ProviderFactory::fromModelString('muse-cli/test', cliRuntime: $runtime);
    try {
        $provider->chat([new UserMessage('hello')]);
        test()->fail('Expected an exception');
    } catch (RuntimeException $error) {
        expect($error::class)->toBe($expected)->and($error->getMessage())->not->toContain('private');
    }
})->with([
    ['{"payload_type":"run.output.delta","payload":{"text":"partial"}}', RuntimeException::class],
    ['{"payload_type":"run.terminal.failed","payload":{"reason":"login required: private"}}', CarmeloSantana\PHPAgents\Exception\CliAuthException::class],
    ['{"payload_type":"run.terminal.failed","payload":{"reason":"rate limit: private"}}', CarmeloSantana\PHPAgents\Exception\PlanLimitException::class],
]);
