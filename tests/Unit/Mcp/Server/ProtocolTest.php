<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Mcp\Server\Authenticator;
use CarmeloSantana\PHPAgents\Mcp\Server\HttpAdapter;
use CarmeloSantana\PHPAgents\Mcp\Server\Server;
use CarmeloSantana\PHPAgents\Mcp\Server\Tool;
use CarmeloSantana\PHPAgents\Mcp\Server\ToolRegistry;

function protocolAdapter(?ToolRegistry $registry = null): HttpAdapter
{
    $auth = new class implements Authenticator {
        public function authenticate(string $user, string $token): ?array
        {
            return ['username' => $user];
        }
    };

    return new HttpAdapter(new Server($registry ?? new ToolRegistry(), 'test-mcp', '1.2.3'), $auth);
}

it('negotiates the initialize protocol version over HTTP', function (string $requested, string $expected): void {
    [$status, , $body] = protocolAdapter()->handle(
        'POST',
        ['Authorization' => 'Bearer tester:credential-sentinel'],
        json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => $requested],
        ], JSON_THROW_ON_ERROR),
    );

    expect($status)->toBe(200)
        ->and(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']['protocolVersion'])->toBe($expected);
})->with([
    // Mutation: always answer with the newest supported version.
    'supported older version' => ['2025-06-18', '2025-06-18'],
    // Mutation: echo an unsupported version.
    'unknown version' => ['2099-01-01', '2026-07-28'],
]);

// Mutation: require initialize before discovery, drop a version or metadata field, or drop resultType, ttlMs or cacheScope.
it('discovers both protocol eras on the first request', function (): void {
    [$status, , $body] = protocolAdapter()->handle(
        'POST',
        [
            'Authorization' => 'Bearer tester:credential-sentinel',
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'server/discover',
        ],
        '{"jsonrpc":"2.0","id":1,"method":"server/discover"}',
    );

    expect($status)->toBe(200)
        ->and(json_decode($body, true, flags: JSON_THROW_ON_ERROR))->toEqual([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'resultType' => 'complete',
                'supportedVersions' => ['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'test-mcp', 'version' => '1.2.3'],
                'ttlMs' => 300000,
                'cacheScope' => 'private',
                '_meta' => ['io.modelcontextprotocol/serverInfo' => ['name' => 'test-mcp', 'version' => '1.2.3']],
            ],
        ]);
});

it('rejects invalid protocol headers before invoking a tool', function (string $header, string $value): void {
    $calls = 0;
    $registry = new ToolRegistry();
    $registry->add(new Tool('probe', 'Count calls', ['type' => 'object'], function () use (&$calls): int {
        return ++$calls;
    }, profiles: ['full']));
    $adapter = protocolAdapter($registry);
    $headers = ['Authorization' => 'Bearer tester:credential-sentinel'];
    $request = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"probe"}}';

    [$status, , $body] = $adapter->handle('POST', $headers + [$header => $value], $request);

    expect($status)->toBe(400)
        ->and($body)->not->toContain($value, 'credential-sentinel')
        ->and($calls)->toBe(0);

    [$status, , $body] = $adapter->handle('POST', $headers + [
        'MCP-Protocol-Version' => '2025-06-18',
        'Mcp-Method' => 'tools/call',
        'Mcp-Name' => 'probe',
    ], $request);

    expect($status)->toBe(200)
        ->and(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']['isError'])->toBeFalse()
        ->and($calls)->toBe(1);
})->with([
    // Mutation: ignore the version header.
    'unsupported version' => ['mCp-PrOtOcOl-VeRsIoN', 'unsupported-version-sentinel'],
    // Mutation: skip comparing the method header to method.
    'mismatched method' => ['mCp-MeThOd', 'mismatched-method-sentinel'],
    // Mutation: skip comparing the name header to params.name.
    'mismatched name' => ['mCp-NaMe', 'mismatched-name-sentinel'],
]);

it('answers an unsupported protocol version with a JSON-RPC -32022 error', function (string $requested, ?string $echoed): void {
    [$status, $headers, $body] = protocolAdapter()->handle(
        'POST',
        ['Authorization' => 'Bearer tester:credential-sentinel', 'MCP-Protocol-Version' => $requested],
        '{"jsonrpc":"2.0","id":7,"method":"tools/list"}',
    );
    $error = ['code' => -32022, 'message' => 'Unsupported protocol version', 'data' => [
        'supported' => ['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'],
    ]];
    if ($echoed !== null) {
        $error['data']['requested'] = $echoed;
    }

    expect($status)->toBe(400)
        ->and($headers['Content-Type'])->toBe('application/json')
        ->and(json_decode($body, true, flags: JSON_THROW_ON_ERROR))->toEqual(['jsonrpc' => '2.0', 'id' => 7, 'error' => $error]);
})->with([
    // Mutation: send the plain-text 400, or drop data.supported.
    'dated version' => ['1900-01-01', '1900-01-01'],
    // Mutation: reflect arbitrary header text into the response.
    'free text' => ['unsupported-version-sentinel', null],
]);

// Mutation: read the id from the header instead of the body, or fail on an unparsable body.
it('answers -32022 with a null id when the body is not a request', function (): void {
    [$status, , $body] = protocolAdapter()->handle(
        'POST',
        ['Authorization' => 'Bearer tester:credential-sentinel', 'MCP-Protocol-Version' => '1900-01-01'],
        'not json',
    );

    expect($status)->toBe(400)
        ->and(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['id'])->toBeNull()
        ->and(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['error']['code'])->toBe(-32022);
});

// Mutation: reuse the discovery TTL, expose another profile, or drop per-tool metadata.
it('lists a private, immediately stale catalog for 2026-07-28', function (array $headers, array $params): void {
    $registry = new ToolRegistry();
    $visible = new Tool('read', 'Read', ['type' => 'object'], fn () => true, profiles: ['full'], hot: true);
    $registry->add($visible);
    $registry->add(new Tool('hidden', 'Hidden', ['type' => 'object'], fn () => true, profiles: ['other']));
    $registry->alias('get', 'read');

    [$status, $responseHeaders, $body] = protocolAdapter($registry)->handle(
        'POST',
        ['Authorization' => 'Bearer tester:credential-sentinel', 'Mcp-Method' => 'tools/list'] + $headers,
        json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/list', 'params' => (object) $params], JSON_THROW_ON_ERROR),
    );

    expect($status)->toBe(200)
        ->and($responseHeaders['Cache-Control'])->toBe('no-store')
        ->and(json_decode($body, true, flags: JSON_THROW_ON_ERROR))->toEqual([
            'jsonrpc' => '2.0',
            'id' => 7,
            'result' => [
                'resultType' => 'complete',
                'tools' => [$visible->definition()],
                'ttlMs' => 0,
                'cacheScope' => 'private',
            ],
        ]);
})->with([
    'modern client' => [['MCP-Protocol-Version' => '2026-07-28'], ['_meta' => [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientInfo' => ['name' => 'test', 'version' => '1'],
        'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
    ]]],
    'version header' => [['MCP-Protocol-Version' => '2026-07-28'], []],
    'request metadata' => [[], ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']]],
]);

it('keeps legacy and unversioned tool lists unchanged', function (?string $version): void {
    $headers = ['Authorization' => 'Bearer tester:credential-sentinel'];
    if ($version !== null) {
        $headers['MCP-Protocol-Version'] = $version;
    }
    [$status, , $body] = protocolAdapter()->handle('POST', $headers, '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');

    expect($status)->toBe(200)
        ->and(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result'])->toBe(['tools' => []]);
})->with(['2025-11-25', '2025-06-18', '2025-03-26', null]);
