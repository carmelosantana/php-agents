<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Exception\CliAuthException;
use CarmeloSantana\PHPAgents\Exception\PlanLimitException;
use CarmeloSantana\PHPAgents\Message\AssistantMessage;
use CarmeloSantana\PHPAgents\Message\SystemMessage;
use CarmeloSantana\PHPAgents\Message\ToolResultMessage;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessChunk;
use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessResult;
use CarmeloSantana\PHPAgents\Provider\Cli\CodexCliVendorAdapter;
use CarmeloSantana\PHPAgents\Tool\ToolCall;
use CarmeloSantana\PHPAgents\Tool\ToolResult;
use Tests\Support\Runtime\FakeCliRuntime;

test('Codex builds a read-only exec request with a schema file and transcript on stdin', function () {
    $adapter = new CodexCliVendorAdapter();
    $schema = '{"type":"object","properties":{"ok":{"type":"boolean"}},"required":["ok"],"additionalProperties":false}';

    $request = $adapter->buildRequest([
        new UserMessage([['type' => 'text', 'text' => 'Hi']]),
        new SystemMessage('Be terse.'),
        new AssistantMessage('One moment.', [new ToolCall('call_1', 'lookup', ['path' => 'a/b'])]),
        new ToolResultMessage(ToolResult::success('Found it.')->withCallId('call_1')),
        new UserMessage('Confirm success.'),
    ], [], ['json_schema' => $schema, 'timeout' => 12], 'gpt-5.5-codex', false);

    expect($adapter->binaryName())->toBe('codex')
        ->and($request->binary)->toBe('codex')
        ->and($request->arguments)->toBe([
            'exec', '--json', '--ephemeral', '--skip-git-repo-check',
            '-s', 'read-only', '--ignore-user-config',
            '-m', 'gpt-5.5-codex', '--output-schema', '{{file:schema.json}}', '-',
        ])
        ->and($request->files)->toBe(['schema.json' => $schema])
        ->and($request->stdin)->toBe("Be terse.\n\nUser: Hi\n\nAssistant: One moment.\nAssistant called tool lookup with {\"path\":\"a/b\"}\n\nTool result (call call_1): Found it.\n\nUser: Confirm success.")
        ->and($request->model)->toBe('gpt-5.5-codex')
        ->and($request->timeout)->toBe(12.0);
});

test('Codex omits model and schema flags when neither is supplied', function () {
    $adapter = new CodexCliVendorAdapter();
    $request = $adapter->buildRequest([new UserMessage('Hi')], [], [], '', true);

    expect($request->arguments)->toBe([
        'exec', '--json', '--ephemeral', '--skip-git-repo-check',
        '-s', 'read-only', '--ignore-user-config', '-',
    ])->and($request->files)->toBe([])
        ->and($request->stdin)->toBe('User: Hi');
});

test('Codex parses the recorded structured result and usage', function () {
    $output = file_get_contents(__DIR__ . '/../../../Fixtures/cli/codex-exec-structured.jsonl');
    $response = (new CodexCliVendorAdapter())->parseResult(new CliProcessResult(0, $output), 'gpt-5.5');

    expect($response->content)->toBe('{"ok":true}')
        ->and($response->finishReason)->toBe(ProviderFinishReason::Stop)
        ->and($response->model)->toBe('gpt-5.5')
        ->and($response->usage->promptTokens)->toBe(26416)
        ->and($response->usage->completionTokens)->toBe(15)
        ->and($response->usage->totalTokens)->toBe(26431)
        ->and($response->usage->cacheReadTokens)->toBe(0)
        ->and($response->usage->reasoningTokens)->toBe(0);
});

test('Codex uses the final agent message for the complete result', function () {
    $adapter = new CodexCliVendorAdapter();
    $output = <<<'JSONL'
{"type":"item.completed","item":{"type":"agent_message","text":"Checking…"}}
{"type":"item.completed","item":{"type":"agent_message","text":"{\"ok\":true}"}}
{"type":"turn.completed","usage":{"input_tokens":4,"output_tokens":2}}
JSONL;
    $carry = [];

    expect($adapter->parseResult(new CliProcessResult(0, $output), '')->content)->toBe('{"ok":true}')
        ->and($adapter->parseChunk(new CliProcessChunk($output, isLast: true), '', $carry)->content)
        ->toBe('Checking…{"ok":true}');
});

test('Codex streams the recorded item once across seven-byte fragments', function () {
    $adapter = new CodexCliVendorAdapter();
    $output = file_get_contents(__DIR__ . '/../../../Fixtures/cli/codex-exec-structured.jsonl');
    $carry = [];
    $responses = [];
    // Exercise a final line without a newline as well as split lines.
    $chunks = str_split(rtrim($output, "\n"), 7);
    foreach ($chunks as $index => $chunk) {
        $response = $adapter->parseChunk(new CliProcessChunk($chunk, $index === array_key_last($chunks)), 'gpt-5.5', $carry);
        if ($response !== null) {
            $responses[] = $response;
        }
    }

    expect($adapter->isStreamingSupported())->toBeTrue()
        ->and(array_column($responses, 'content'))->toBe(['{"ok":true}', ''])
        ->and($responses[1]->usage->totalTokens)->toBe(26431);
});

test('Codex reports cache and reasoning counts as subsets of input and output', function () {
    $output = '{"type":"turn.completed","usage":{"input_tokens":30,"cached_input_tokens":18,"cache_write_input_tokens":4,"output_tokens":12,"reasoning_output_tokens":7}}';
    $usage = (new CodexCliVendorAdapter())->parseResult(new CliProcessResult(0, $output), '')->usage;

    expect($usage->promptTokens)->toBe(30)
        ->and($usage->completionTokens)->toBe(12)
        ->and($usage->totalTokens)->toBe(42)
        ->and($usage->cacheReadTokens)->toBe(18)
        ->and($usage->cacheWriteTokens)->toBe(4)
        ->and($usage->reasoningTokens)->toBe(7);
});

test('Codex classifies the recorded signed-out result', function () {
    $output = file_get_contents(__DIR__ . '/../../../Fixtures/cli/codex-not-logged-in.txt');
    $adapter = new CodexCliVendorAdapter();

    expect(fn () => $adapter->parseResult(new CliProcessResult(1, $output), ''))
        ->toThrow(CliAuthException::class, 'Codex CLI is not signed in');
});

test('Codex classifies a failed turn as a plan limit', function () {
    $output = <<<'JSONL'
{"type":"turn.failed","error":{"message":"You've hit your usage limit"}}
JSONL;
    $adapter = new CodexCliVendorAdapter();

    expect(fn () => $adapter->parseResult(new CliProcessResult(1, $output), ''))
        ->toThrow(PlanLimitException::class, 'Codex plan limit reached');
});

test('Codex keeps a reported reset timestamp on plan-limit failures', function () {
    $output = '{"type":"turn.failed","error":{"message":"You have reached your usage limit","resets_at":1796152400}}';

    try {
        (new CodexCliVendorAdapter())->parseResult(new CliProcessResult(1, $output), '');
    } catch (PlanLimitException $error) {
        expect($error->resetsAt())->toBe(1796152400);

        return;
    }

    test()->fail('Expected a Codex plan-limit error.');
});

test('Codex accepts completed turns after error notices', function (string $notice) {
    $trailer = <<<'JSONL'
{"type":"item.completed","item":{"type":"agent_message","text":"Recovered."}}
{"type":"turn.completed","usage":{"input_tokens":4,"output_tokens":2}}
JSONL;

    $adapter = new CodexCliVendorAdapter();
    $response = $adapter->parseResult(new CliProcessResult(0, $notice . "\n" . $trailer), '');
    expect($response->content)->toBe('Recovered.')
        ->and($response->usage->totalTokens)->toBe(6);

    $carry = [];
    expect($adapter->parseChunk(new CliProcessChunk($notice . "\n"), '', $carry))->toBeNull();
    expect($adapter->parseChunk(new CliProcessChunk($trailer, isLast: true), '', $carry)->content)->toBe('Recovered.');
})->with([
    'reconnecting' => '{"type":"error","message":"Reconnecting... 1/5"}',
    'deferred failure' => '{"type":"error","message":"Unexpected status 401 Unauthorized"}',
]);

test('Codex throws a deferred error when the stream ends without completion', function () {
    $adapter = new CodexCliVendorAdapter();
    $carry = [];
    $notice = '{"type":"error","message":"Unexpected status 401 Unauthorized"}' . "\n";

    expect($adapter->parseChunk(new CliProcessChunk($notice), '', $carry))->toBeNull();

    // Retry notices must not displace the actionable error while waiting for completion.
    $retry = '{"type":"error","message":"Reconnecting... 1/5"}' . "\n";
    expect($adapter->parseChunk(new CliProcessChunk($retry), '', $carry))->toBeNull();

    expect(function () use ($adapter, &$carry) {
        $adapter->parseChunk(new CliProcessChunk(isLast: true, exitCode: 1), '', $carry);
    })->toThrow(CliAuthException::class, 'Codex CLI is not signed in');
});

test('Codex model discovery offers static CLI model ids', function () {
    $models = (new CodexCliVendorAdapter())->discoverModels(new FakeCliRuntime());

    expect(array_column($models, 'id'))->toBe(['gpt-5.5-codex', 'gpt-5.5'])
        ->and(array_column($models, 'provider'))->toBe(['codex-cli', 'codex-cli'])
        ->and(array_column($models, 'metadataSource'))->toBe(['static-fallback', 'static-fallback']);
});
