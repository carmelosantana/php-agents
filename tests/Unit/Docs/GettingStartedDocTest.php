<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Provider\OllamaProvider;
use CarmeloSantana\PHPAgents\Provider\OpenAICompatibleProvider;
use Tests\Support\Docs\SnippetRunner;

/** The first PHP code block after $heading in docs/GETTING-STARTED.md, opening tag removed. */
function gettingStartedBlock(string $heading): string
{
    $doc = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/GETTING-STARTED.md');
    preg_match('/^' . preg_quote($heading, '/') . '\n.*?^```php\n(.*?)^```$/ms', $doc, $m);

    return (string) preg_replace('/^<\?php\s*(declare\(strict_types=1\);\s*)?/', '', $m[1] ?? '');
}

test('the observer example prints the events of a run', function () {
    $code = gettingStartedBlock('## Observing Agent Behavior');
    expect($code)->toContain('$agent->attach(');

    $result = SnippetRunner::run(<<<'PHP'
        <?php
        $agent = new \CarmeloSantana\PHPAgents\Agent\Agent(new \Tests\Support\Agent\ScriptedProvider([
            new \CarmeloSantana\PHPAgents\Provider\Response(
                content: 'Hello',
                finishReason: \CarmeloSantana\PHPAgents\Enum\ProviderFinishReason::Stop,
            ),
        ]));

        PHP . $code);

    expect($result->output())->toContain('[Iteration 1]')
        ->and($result->output())->toContain('Done!');
});

test('the ProviderFactory example builds a provider from a model string', function () {
    $code = gettingStartedBlock('## Providers from a Model String');
    expect($code)->toContain('ProviderFactory::fromModelString(');

    $result = SnippetRunner::run("<?php\n" . $code . "\necho get_class(\$provider), ' ', \$provider->getModel();");

    expect($result->output())->toBe(OllamaProvider::class . ' llama3.2');
});

test('every OpenAI-compatible example passes a baseUrl and every Ollama URL ends in /v1', function () {
    $doc = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/GETTING-STARTED.md');
    $default = (new ReflectionParameter([OpenAICompatibleProvider::class, '__construct'], 'baseUrl'))->getDefaultValue();

    // The constructor default points at a local Ollama, so an example for any hosted API names its URL.
    expect($default)->toBe('http://localhost:11434/v1');
    preg_match_all('/new OpenAICompatibleProvider\((.*?)\);/s', $doc, $calls);
    expect($calls[1])->not->toBeEmpty();
    foreach ($calls[1] as $args) {
        expect($args)->toContain('baseUrl:');
    }
    preg_match_all('#https?://localhost:11434[^\s\'"`)]*#', $doc, $urls);
    foreach ($urls[0] as $url) {
        expect($url)->toEndWith('/v1');
    }
});
