<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessRequest;

test('keeps request files and resolves their argument tokens', function () {
    $request = new CliProcessRequest(
        'codex',
        ['--output-schema', '{{file:schema.json}}'],
        files: ['schema.json' => '{}'],
    );

    expect($request->files)->toBe(['schema.json' => '{}'])
        ->and($request->resolvedArguments('/tmp/x'))->toBe(['--output-schema', '/tmp/x/schema.json']);
});

test('resolves each file token within an argument', function () {
    $request = new CliProcessRequest(
        'codex',
        ['--schemas={{file:one.json}},{{file:two.json}}'],
        files: ['one.json' => '{}', 'two.json' => '{}'],
    );

    expect($request->resolvedArguments('/tmp/x'))->toBe(['--schemas=/tmp/x/one.json,/tmp/x/two.json']);
});

test('rejects a token for a missing request file', function () {
    $request = new CliProcessRequest('codex', ['{{file:missing.json}}'], files: ['schema.json' => '{}']);

    expect(fn () => $request->resolvedArguments('/tmp/x'))->toThrow(\InvalidArgumentException::class);
});

test('rejects invalid request file names before a runtime can write them', function (string $name) {
    expect(fn () => new CliProcessRequest('codex', files: [$name => '{}']))
        ->toThrow(\InvalidArgumentException::class);
})->with([
    'slash' => 'dir/schema.json',
    'traversal' => '../schema.json',
    'double dot within a name' => 'schema..json',
    'parent directory' => '..',
    'current directory' => '.',
    'empty name' => '',
    'backslash' => 'dir\\schema.json',
    'trailing newline' => "schema.json\n",
    'over 64 characters' => str_repeat('a', 65),
]);
