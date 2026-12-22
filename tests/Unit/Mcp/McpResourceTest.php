<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Mcp\McpClient;
use CarmeloSantana\PHPAgents\Mcp\McpProtocolException;
use CarmeloSantana\PHPAgents\Mcp\McpServer;
use Tests\Support\Mcp\FakeMcpServer;

function resourceReply(FakeMcpServer $fake, string $method, array $result): void
{
    $fake->once(static fn(array $r) => $r['body']['method'] === $method
        ? FakeMcpServer::json(200, ['id' => $r['body']['id'], 'jsonrpc' => '2.0', 'result' => $result])
        : null);
}

test('a read stays on the MCP endpoint and preserves the UI data and binary contents', function (string $version) {
    $modern = $version === McpServer::PROTOCOL_2026;
    $server = new McpServer('https://example.test/mcp', ['X-Key' => 'opaque-key'], protocolVersion: $version);
    $fake = new FakeMcpServer($modern ? FakeMcpServer::MODERN : FakeMcpServer::LEGACY);
    $uri = 'ui://shop/café';
    $contents = [
        ['uri' => $uri, 'mimeType' => 'text/html;profile=mcp-app', 'text' => '<p>hello</p>', '_meta' => ['ui' => ['prefersBorder' => true]]],
        ['uri' => 'data://extra', 'blob' => 'AAE='],
    ];
    resourceReply($fake, 'resources/read', ['contents' => $contents, '_meta' => ['echo' => 'opaque-key']]);
    $read = (new McpClient($server, $fake->client()))->readResource($uri);
    $request = $fake->requests[array_key_last($fake->requests)];
    expect($read['contents'])->toBe($contents)
        ->and($read['_meta']['echo'])->toBe('[redacted]')
        ->and($request['url'])->toBe($server->url)
        ->and($request['body']['params']['uri'])->toBe($uri)
        ->and($request['headers']['mcp-name'] ?? null)->toBe($modern ? '=?base64?' . base64_encode($uri) . '?=' : null)
        ->and($request['headers']['mcp-method'] ?? null)->toBe($modern ? 'resources/read' : null)
        ->and($request['headers']['mcp-session-id'] ?? null)->toBe($modern ? null : 'sess-1');
})->with([McpServer::PROTOCOL_2025, McpServer::PROTOCOL_2026]);

test('resource reads resume state and reject client input or malformed results', function () {
    $fake = new FakeMcpServer();
    $client = new McpClient(new McpServer('https://example.test'), $fake->client());
    resourceReply($fake, 'resources/read', ['resultType' => 'input_required', 'requestState' => 'resume']);
    resourceReply($fake, 'resources/read', ['contents' => []]);
    expect($client->readResource('ui://shop')['contents'])->toBe([])
        ->and($fake->requests[1]['body']['params']['requestState'])->toBe('resume');

    foreach ([['resultType' => 'input_required', 'inputRequests' => []], [], ['contents' => [['uri' => 'test:1']]], ['contents' => [['uri' => 'test:2', 'blob' => '%']]]] as $invalid) {
        resourceReply($fake, 'resources/read', $invalid);
        expect(fn() => $client->readResource('test:x'))->toThrow(McpProtocolException::class);
    }
    expect(fn() => $client->readResource(''))->toThrow(InvalidArgumentException::class);
});

test('resources and templates follow opaque cursors with independent budgets', function (string $method, string $field, string $key, string $list) {
    $fake = new FakeMcpServer();
    $item = ['name' => 'Example', $key => 'ui://shop/view', '_meta' => ['ui' => ['domain' => 'example.test']]];
    $page = [$field => [$item], 'nextCursor' => '0'];
    resourceReply($fake, $method, $page);
    resourceReply($fake, $method, [$field => [$item]]);
    $client = new McpClient(new McpServer('https://example.test'), $fake->client());
    expect($client->$list())->toBe([$item, $item])
        ->and($fake->requests[1]['body']['params']['cursor'])->toBe('0')
        ->and($fake->requests[1]['headers'])->not->toHaveKey('mcp-name');

    foreach (['maxListBytes', 'maxListResources'] as $limit) {
        $limited = new McpClient(new McpServer('https://example.test', ...[$limit => 1]), $fake->client());
        resourceReply($fake, $method, [$field => [$item, $item]]);
        expect(fn() => $limited->$list())->toThrow(McpProtocolException::class, 'more than');
    }
    resourceReply($fake, $method, [$field => [['name' => 'missing URI']]]);
    expect(fn() => $client->$list())->toThrow(McpProtocolException::class);
})->with([
    ['resources/list', 'resources', 'uri', 'listResources'],
    ['resources/templates/list', 'resourceTemplates', 'uriTemplate', 'listResourceTemplates'],
]);
