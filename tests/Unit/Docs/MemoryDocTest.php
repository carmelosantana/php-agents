<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Contract\EmbeddingProviderInterface;
use CarmeloSantana\PHPAgents\Contract\VectorStoreInterface;
use Tests\Support\Docs\SnippetRunner;

/** Every PHP code block in the section of docs/MEMORY.md that starts at $heading. */
function memoryDocBlocks(string $heading): array
{
    $doc = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/MEMORY.md');
    $start = strpos($doc, $heading . "\n");
    if ($start === false) {
        return [];
    }
    $section = substr($doc, $start + strlen($heading));
    $next = preg_match('/^## /m', $section, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : strlen($section);
    preg_match_all('/^```php\n(.*?)^```$/ms', substr($section, 0, $next), $blocks);

    return $blocks[1];
}

test('the InMemoryVectorStore example stores documents and finds the nearest one', function () {
    $blocks = memoryDocBlocks('### InMemoryVectorStore');
    $construct = "new OllamaEmbeddingProvider(modelName: 'nomic-embed-text')";
    expect($blocks)->not->toBeEmpty()
        ->and($blocks[0])->toContain($construct);

    // The mock embeds any text that mentions PHP or servers as [1, 0] and anything else as [0, 1].
    $code = str_replace(
        $construct,
        "new OllamaEmbeddingProvider(modelName: 'nomic-embed-text', httpClient: \$client)",
        $blocks[0],
    );
    $result = SnippetRunner::run(<<<'PHP'
        <?php
        $client = new \Symfony\Component\HttpClient\MockHttpClient(
            static function (string $method, string $url, array $options): \Symfony\Component\HttpClient\Response\MockResponse {
                $prompt = (string) (json_decode((string) $options['body'], true)['prompt'] ?? '');
                $vector = preg_match('/PHP|server/i', $prompt) === 1 ? [1.0, 0.0] : [0.0, 1.0];

                return new \Symfony\Component\HttpClient\Response\MockResponse(json_encode(['embedding' => $vector]));
            },
        );

        PHP . preg_replace('/^<\?php\s*/', '', $code));

    expect($result->output())->toBe('PHP is a server-side scripting language');
});

test('the embedding provider examples name real constructor parameters and methods', function () {
    $blocks = memoryDocBlocks('## Embedding Providers');
    expect($blocks)->not->toBeEmpty();

    $methods = array_map(
        static fn (ReflectionMethod $m): string => $m->getName(),
        [...(new ReflectionClass(EmbeddingProviderInterface::class))->getMethods(), ...(new ReflectionClass(VectorStoreInterface::class))->getMethods()],
    );

    foreach ($blocks as $block) {
        preg_match_all('/^use ([A-Za-z\\\\]+);$/m', $block, $uses);
        foreach ($uses[1] as $class) {
            expect(class_exists($class) || interface_exists($class))->toBeTrue();
        }
        preg_match_all('/new (\w+)\((.*?)\);/s', $block, $news, PREG_SET_ORDER);
        foreach ($news as [, $short, $args]) {
            $class = current(array_filter($uses[1], static fn (string $c): bool => str_ends_with($c, '\\' . $short)));
            expect($class)->toBeString();
            $params = array_map(
                static fn (ReflectionParameter $p): string => $p->getName(),
                (new ReflectionMethod($class, '__construct'))->getParameters(),
            );
            preg_match_all('/^\s*(\w+):/m', $args, $named);
            foreach ($named[1] as $name) {
                expect($params)->toContain($name);
            }
        }
        preg_match_all('/->(\w+)\(/', $block, $calls);
        foreach ($calls[1] as $call) {
            expect($methods)->toContain($call);
        }
    }
});

test('the interface listings show every method of the two contracts', function () {
    $doc = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/MEMORY.md');

    foreach ([EmbeddingProviderInterface::class, VectorStoreInterface::class] as $interface) {
        foreach ((new ReflectionClass($interface))->getMethods() as $method) {
            expect($doc)->toContain('public function ' . $method->getName() . '(');
        }
    }
    expect($doc)->not->toContain('Memory\InMemoryVectorStore');
});
