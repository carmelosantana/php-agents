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

test('default mode keeps the bare Claude CLI arguments', function () {
    $adapter = new ClaudeCliVendorAdapter();
    $request = $adapter->buildRequest([], [], [], '', false);

    expect($request->arguments)->toBe([
        '-p',
        '--tools', '',
        '--strict-mcp-config',
        '--bare',
        '--no-session-persistence',
        '--output-format', 'json',
    ]);
});
