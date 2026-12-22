<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Mcp\McpServer;
use CarmeloSantana\PHPAgents\Tool\Parameter\Parameter;
use Tests\Support\Docs\SnippetRunner;

function toolsDoc(): string
{
    return (string) file_get_contents(dirname(__DIR__, 3) . '/docs/TOOLS-AND-TOOLKITS.md');
}

/** The first PHP code block after $heading in TOOLS-AND-TOOLKITS.md, opening tag removed. */
function toolsBlock(string $heading): string
{
    preg_match('/^' . preg_quote($heading, '/') . '\n.*?^```php\n(.*?)^```$/ms', toolsDoc(), $m);

    return (string) preg_replace('/^<\?php\s*(declare\(strict_types=1\);\s*)?/', '', $m[1] ?? '');
}

test('the parameter types example requires only the parameters it marks required', function () {
    $code = toolsBlock('### Parameter Types');

    $result = SnippetRunner::run("<?php\n" . $code . "\necho json_encode(\$tool->toFunctionSchema()['function']['parameters']['required'] ?? []);");

    expect(json_decode($result->output(), true))->toBe(['title', 'date']);
});

test('the git toolkit example leaves its optional parameters optional', function () {
    $code = toolsBlock('### Creating a Toolkit');

    $result = SnippetRunner::run("<?php\n" . $code . <<<'PHP'

        echo json_encode(array_map(
            static fn ($tool): array => $tool->toFunctionSchema()['function']['parameters']['required'] ?? [],
            (new GitToolkit('.'))->tools(),
        ));
        PHP);

    expect(json_decode($result->output(), true))->toBe([[], [], []]);
});

test('the parameter types table lists every parameter class', function () {
    foreach (glob(dirname(__DIR__, 3) . '/src/Tool/Parameter/*.php') ?: [] as $file) {
        $class = 'CarmeloSantana\PHPAgents\Tool\Parameter\\' . basename($file, '.php');
        if (is_subclass_of($class, Parameter::class)) {
            expect(toolsDoc())->toContain('| `' . basename($file, '.php') . '` |');
        }
    }
});

test('the McpServer limits table lists every limit argument', function () {
    preg_match('/^### Limits, redirects and the injected transport\n(.*?)^### /ms', toolsDoc(), $section);

    foreach ((new ReflectionMethod(McpServer::class, '__construct'))->getParameters() as $parameter) {
        if (!in_array($parameter->getName(), ['url', 'headers'], true)) {
            expect($section[1] ?? '')->toContain('| `' . $parameter->getName() . '` |');
        }
    }
});

test('the tools guide matches the current release line and providers', function () {
    $upgrading = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/UPGRADING.md');
    preg_match('/^## Upgrading to (\d+)\.(\d+)/m', $upgrading, $latest);

    expect(toolsDoc())->toContain('"carmelosantana/php-agents": "^' . $latest[1] . '.' . $latest[2] . '"')
        ->and(toolsDoc())->not->toContain('llama.cpp')
        ->and(toolsDoc())->toContain('An `enum` that holds a non-string value is dropped')
        ->and(toolsDoc())->toContain('(mcp-server.md)');
});

test('the MCP guide documents host resource access and Apps metadata', function () {
    foreach (['listResources', 'listResourceTemplates', 'readResource'] as $method) {
        expect(method_exists(\CarmeloSantana\PHPAgents\Mcp\McpClient::class, $method))->toBeTrue()
            ->and(toolsDoc())->toContain('$client->' . $method . '(');
    }
    expect(toolsDoc())->toContain('$tool->meta', "\$result->metadata['mcp']['_meta']", 'apps: true');
});
