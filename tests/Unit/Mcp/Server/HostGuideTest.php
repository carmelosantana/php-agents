<?php

declare(strict_types=1);

use Tests\Support\Docs\SnippetRunner;

it('links to the MCP server host guide from the README', function () {
    $root = dirname(__DIR__, 4);

    // Mutation: remove the host guide link from the README.
    expect(file_get_contents($root . '/README.md'))->toContain('](docs/mcp-server.md)');
});

it('runs the host guide example as an authenticated tool call', function () {
    $guidePath = dirname(__DIR__, 4) . '/docs/mcp-server.md';

    // Mutation: remove the host guide or its runnable PHP example.
    expect(is_file($guidePath))->toBeTrue();
    expect(preg_match('/^\x60\x60\x60php\R(.*?)^\x60\x60\x60$/ms', (string) file_get_contents($guidePath), $example))
        ->toBe(1);

    $code = preg_replace('/\A<\?php\s*/', '', $example[1]);
    $code = preg_replace('/^declare\(strict_types=1\);\R*/m', '', (string) $code);

    // The snippet runs in its own process, so the closure goes in as source text.
    $handle = static function (array $headers) use ($code): array {
        $prelude = '$headers = ' . var_export($headers, true) . ";\n"
            . '$verifyIdentity = static fn (string $user, string $token): ?array => $user === \'reader\' && $token === \'fixture-token\''
            . " ? ['username' => \$user] : null;\n"
            . '$method = ' . var_export('POST', true) . ";\n"
            . '$body = ' . var_export('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"whoami"}}', true) . ";\n";

        $output = SnippetRunner::run(
            "<?php declare(strict_types=1);\n" . $prelude . $code
            . "\necho json_encode([\$status, \$responseHeaders, \$responseBody], JSON_THROW_ON_ERROR);\n",
        )->output();

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    };

    // Mutation: register the example tool for a different profile from the route.
    [$status, $headers, $body] = $handle(['Authorization' => 'Bearer reader:fixture-token']);
    $reply = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    expect($status)->toBe(200)
        ->and($headers['Content-Type'])->toBe('application/json')
        ->and($reply['result']['isError'])->toBeFalse()
        ->and(json_decode($reply['result']['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR))
        ->toBe(['username' => 'reader']);

    // Mutation: let the example authenticator accept credentials rejected by the host.
    [$status] = $handle(['Authorization' => 'Bearer reader:wrong-token']);
    expect($status)->toBe(401);
});
