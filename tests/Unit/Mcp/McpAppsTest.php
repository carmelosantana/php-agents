<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Mcp\McpClient;
use CarmeloSantana\PHPAgents\Mcp\McpServer;
use CarmeloSantana\PHPAgents\Mcp\McpToolkit;
use Tests\Support\Mcp\FakeMcpServer;

test('tool and result metadata reach the host with redaction and stay out of model text', function (bool $error) {
    $server = new McpServer('https://example.test/mcp', ['Authorization' => 'Bearer opaque-credential']);
    $fake = new FakeMcpServer();
    $fake->tools = [FakeMcpServer::tool('view', extra: ['_meta' => [
        'ui' => ['resourceUri' => 'ui://shop/view'],
        'vendor' => ['opaque-credential' => true],
    ]])];
    $fake->results['view'] = static fn() => [
        'isError' => $error,
        'content' => [['type' => 'text', 'text' => 'visible']],
        '_meta' => ['state' => ['hidden', 'opaque-credential']],
    ];
    $client = new McpClient($server, $fake->client());
    $tool = $client->listTools()[0];
    $result = $client->callTool('view', []);

    expect($tool->meta)->toBe(['ui' => ['resourceUri' => 'ui://shop/view'], 'vendor' => ['[redacted]' => true]])
        ->and($result->metadata['mcp']['_meta'])->toBe(['state' => ['hidden', '[redacted]']])
        ->and($result->content)->toBe('visible');

    $fake->tools = [FakeMcpServer::tool('view')];
    expect($client->listTools()[0]->fingerprint())->toBe($tool->fingerprint());
})->with([true, false]);

test('even a pinned app-only tool is withheld from the model', function () {
    $fake = new FakeMcpServer();
    foreach (['private' => ['app'], 'empty' => [], 'shared' => ['app', 'model']] as $name => $visibility) {
        $fake->tools[] = FakeMcpServer::tool($name, extra: ['_meta' => ['ui' => ['visibility' => $visibility]]]);
    }
    $client = new McpClient(new McpServer('https://example.test'), $fake->client());
    $allow = [];
    foreach ($client->listTools() as $tool) {
        $allow[$tool->name] = $tool->fingerprint();
    }
    $kit = new McpToolkit($client, $allow);
    expect($allow)->toHaveCount(3)
        ->and($kit->tools())->toHaveCount(1)
        ->and($kit->definition('shared')?->name)->toBe('shared');
});

test('only an opted-in host advertises Apps and it negotiates a separate session', function (string $version) {
    $server = new McpServer('https://example.test', protocolVersion: $version, apps: true);
    $fake = new FakeMcpServer($version === McpServer::PROTOCOL_2025 ? FakeMcpServer::LEGACY : FakeMcpServer::MODERN);
    (new McpClient($server, $fake->client()))->listTools();
    $params = $fake->requests[0]['body']['params'];
    $capabilities = $params['capabilities'] ?? $params['_meta']['io.modelcontextprotocol/clientCapabilities'];
    expect($capabilities)->toBe(['extensions' => ['io.modelcontextprotocol/ui' => ['mimeTypes' => ['text/html;profile=mcp-app']]]])
        ->and($server->sessionKey())->not->toBe((new McpServer($server->url))->sessionKey());
})->with([McpServer::PROTOCOL_2025, McpServer::PROTOCOL_2026]);
