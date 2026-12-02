<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Provider\AnthropicProvider;
use CarmeloSantana\PHPAgents\Provider\GeminiProvider;
use CarmeloSantana\PHPAgents\Provider\LlamaServerProvider;
use CarmeloSantana\PHPAgents\Provider\OllamaProvider;
use CarmeloSantana\PHPAgents\Provider\OpenAICompatibleProvider;
use CarmeloSantana\PHPAgents\Provider\OpenAIResponsesProvider;
use CarmeloSantana\PHPAgents\Provider\ProviderFactory;
use CarmeloSantana\PHPAgents\Provider\SchemaUtils;

function providersDoc(): string
{
    return (string) file_get_contents(dirname(__DIR__, 3) . '/docs/PROVIDERS.md');
}

/** The text of the PROVIDERS.md section that starts at $heading, up to the next heading of the same level. */
function providersSection(string $heading): string
{
    $doc = providersDoc();
    $start = strpos($doc, $heading . "\n");
    if ($start === false) {
        return '';
    }
    $level = strspn($heading, '#');
    $rest = substr($doc, $start + strlen($heading));
    $end = preg_match('/^#{1,' . $level . '} /m', $rest, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : strlen($rest);

    return substr($rest, 0, $end);
}

test('one ProviderFactory table lists the environment variables, and no provider claims to read env', function () {
    $section = providersSection('## ProviderFactory Environment Variables');
    $descriptors = (new ReflectionMethod(ProviderFactory::class, 'providerDescriptors'))->invoke(null);

    expect($section)->toContain('| `OLLAMA_HOST` |');
    foreach ($descriptors as $descriptor) {
        if (is_string($descriptor['apiKeyEnvVar'] ?? null)) {
            expect($section)->toContain('| `' . $descriptor['apiKeyEnvVar'] . '` |');
        }
    }
    expect(providersDoc())->not->toContain("### Environment Variables\n")
        ->and(providersDoc())->not->toContain('The provider reads these if not passed directly');
});

test('every constructor table lists every constructor parameter with its default', function (string $class) {
    $short = (new ReflectionClass($class))->getShortName();
    $section = providersSection('## ' . $short);
    expect($section)->toContain('| Parameter | Type | Default |');

    foreach ((new ReflectionMethod($class, '__construct'))->getParameters() as $parameter) {
        $row = '| `' . $parameter->getName() . '` |';
        expect($section)->toContain($row);
        if ($parameter->isDefaultValueAvailable() && is_string($parameter->getDefaultValue())) {
            expect($section)->toMatch('/' . preg_quote($row, '/') . '[^\n]*\| `\'' . preg_quote($parameter->getDefaultValue(), '/') . '\'` \|/');
        }
    }
})->with([
    OpenAICompatibleProvider::class,
    OllamaProvider::class,
    AnthropicProvider::class,
    GeminiProvider::class,
    OpenAIResponsesProvider::class,
    LlamaServerProvider::class,
]);

test('every OpenAI-compatible example passes a baseUrl and every Ollama URL ends in /v1', function () {
    preg_match_all('/new (?:OpenAICompatibleProvider|OllamaProvider)\((.*?)\);/s', providersDoc(), $calls);
    foreach ($calls[0] as $i => $call) {
        if (str_starts_with($call, 'new OpenAICompatibleProvider')) {
            expect($calls[1][$i])->toContain('baseUrl:');
        }
    }
    preg_match_all('#https?://localhost:11434[^\s\'"`)]*#', providersDoc(), $urls);
    foreach ($urls[0] as $url) {
        expect($url)->toEndWith('/v1');
    }
    expect(providersDoc())->not->toContain("\"models\": {\n        \"providers\"");
});

test('the stream error docs cover 5xx bodies and in-band error frames', function () {
    $doc = providersDoc();

    expect($doc)->toContain('A 5xx response is cancelled without reading its body')
        ->and($doc)->not->toContain('whose open response still lets the agent read the API error message')
        ->and($doc)->toContain('`{"error": {...}}` frame')
        ->and($doc)->not->toContain('symfony HTTP exceptions) has no `Finish`');
});

test('the Anthropic model list names its page and count bounds', function () {
    $section = providersSection('### Model List');
    $constant = static fn (string $name): int => (new ReflectionClassConstant(AnthropicProvider::class, $name))->getValue();

    expect($section)->toContain('up to ' . $constant('MODELS_MAX_PAGES') . ' pages')
        ->and($section)->toContain(($constant('MODELS_MAX_PAGE_BYTES') / 1_048_576) . ' MiB')
        ->and($section)->toContain(number_format($constant('MODELS_MAX_COUNT')) . ' models');
});

test('the SchemaUtils table lists every public method', function () {
    $section = providersSection('### SchemaUtils');

    foreach ((new ReflectionClass(SchemaUtils::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        expect($section)->toContain('| `' . $method->getName() . '(');
    }
});
