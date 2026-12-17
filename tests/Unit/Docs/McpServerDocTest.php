<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Mcp\Server\CallContext;
use CarmeloSantana\PHPAgents\Mcp\Server\HttpAdapter;
use CarmeloSantana\PHPAgents\Mcp\Server\Server;
use CarmeloSantana\PHPAgents\Mcp\Server\Tool;
use CarmeloSantana\PHPAgents\Mcp\Server\ToolRegistry;

function mcpServerDoc(): string
{
    return (string) file_get_contents(dirname(__DIR__, 3) . '/docs/mcp-server.md');
}

test('the guide lists every constructor argument of Server, HttpAdapter, CallContext and Tool', function (string $class) {
    foreach ((new ReflectionMethod($class, '__construct'))->getParameters() as $parameter) {
        $row = '| `' . $parameter->getName() . '` |';
        expect(mcpServerDoc())->toContain($row);
        if ($parameter->isDefaultValueAvailable() && is_scalar($parameter->getDefaultValue())) {
            $default = $parameter->getDefaultValue();
            $shown = is_string($default) ? "'{$default}'" : var_export($default, true);
            expect(str_replace('_', '', mcpServerDoc()))->toContain('`' . $shown . '`');
        }
    }
})->with([Server::class, HttpAdapter::class, CallContext::class, Tool::class]);

test('the guide names every public ToolRegistry method and no other project\'s files', function () {
    foreach ((new ReflectionClass(ToolRegistry::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        expect(mcpServerDoc())->toContain('`' . $method->getName() . '(');
    }
    expect(mcpServerDoc())->not->toContain('sync-mcp-server.sh')
        ->and(mcpServerDoc())->not->toContain('CHECKSUMS')
        ->and(mcpServerDoc())->not->toContain('Kanboard');
});

test('the host guide distinguishes discovery and deferred loading', function () {
    expect(mcpServerDoc())->toContain(
        '`tools/list`',
        '`ttlMs: 0`',
        '`cacheScope: "private"`',
        '`McpClient::listTools()`',
        '`McpToolkit::tools()`',
        '`anthropic/alwaysLoad`',
    );
});
