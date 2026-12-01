<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Provider\Cli\ClaudeCliVendorAdapter;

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
