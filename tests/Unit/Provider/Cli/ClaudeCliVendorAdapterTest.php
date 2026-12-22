<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Exception\CliAuthException;
use CarmeloSantana\PHPAgents\Exception\PlanLimitException;
use CarmeloSantana\PHPAgents\Provider\Cli\ClaudeCliVendorAdapter;
use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessChunk;
use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessResult;

test('subscription mode suppresses settings discovery while using the Claude CLI login', function () {
    $adapter = new ClaudeCliVendorAdapter(subscription: true);
    $request = $adapter->buildRequest([], [], [], '', false);

    expect($request->arguments)->toBe([
        '-p',
        '--tools', '',
        '--strict-mcp-config',
        '--setting-sources', '',
        '--no-session-persistence',
        '--output-format', 'json',
    ]);
});

test('default mode keeps the bare Claude CLI arguments without a non-empty schema string', function (array $options) {
    $adapter = new ClaudeCliVendorAdapter();
    $request = $adapter->buildRequest([], [], $options, '', false);

    expect($request->arguments)->toBe([
        '-p',
        '--tools', '',
        '--strict-mcp-config',
        '--bare',
        '--no-session-persistence',
        '--output-format', 'json',
    ]);
})->with([
    'schema absent' => [[]],
    'empty schema' => [['json_schema' => '']],
    'non-string schema' => [['json_schema' => ['type' => 'object']]],
]);

test('Claude subscription errors are classified without exposing CLI text', function (
    string $json,
    string $exceptionClass,
    string $message,
    ?int $resetsAt,
    bool $stream,
) {
    $adapter = new ClaudeCliVendorAdapter(subscription: true);

    try {
        if ($stream) {
            $carry = [];
            $adapter->parseChunk(new CliProcessChunk(content: $json, isLast: true), 'sonnet', $carry);
        } else {
            $adapter->parseResult(new CliProcessResult(1, $json), 'sonnet');
        }
    } catch (RuntimeException $error) {
        expect($error::class)->toBe($exceptionClass)
            ->and($error->getMessage())->toBe($message);

        if ($error instanceof CliAuthException || $error instanceof PlanLimitException) {
            expect($error->vendor())->toBe('Claude');
        }
        if ($error instanceof PlanLimitException) {
            expect($error->resetsAt())->toBe($resetsAt);
        }

        return;
    }

    test()->fail('Expected Claude to report an error.');
})->with([
    'recorded sign-in error' => [
        file_get_contents(__DIR__ . '/../../../Fixtures/cli/claude-not-logged-in.json'),
        CliAuthException::class,
        'Claude CLI is not signed in',
        null,
    ],
    'usage limit with Unix reset' => [
        '{"type":"result","is_error":true,"result":"Claude AI usage limit reached|1796200000"}',
        PlanLimitException::class,
        'Claude plan limit reached',
        1796200000,
    ],
    'usage limit with human-readable reset' => [
        '{"type":"result","is_error":true,"result":"5-hour limit reached ∙ resets 3pm"}',
        PlanLimitException::class,
        'Claude plan limit reached',
        null,
    ],
    'unclassified failure' => [
        '{"type":"result","is_error":true,"result":"Unexpected error for account 1234"}',
        RuntimeException::class,
        'Claude CLI reported an error.',
        null,
    ],
])->with([
    'result' => false,
    'terminal event' => true,
]);

test('Claude recognizes a signed-out stream even when the CLI writes only to stderr', function () {
    $adapter = new ClaudeCliVendorAdapter(subscription: true);
    $carry = [];
    $adapter->parseChunk(new CliProcessChunk(isLast: true, exitCode: 1, error: 'Not logged in (private)'), '', $carry);
})->throws(CliAuthException::class, 'Claude CLI is not signed in');
