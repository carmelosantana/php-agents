<?php

declare(strict_types=1);

function architectureDoc(): string
{
    return (string) file_get_contents(dirname(__DIR__, 3) . '/docs/ARCHITECTURE.md');
}

/** @return list<string> Short names of every class, interface, trait and enum under src/. */
function srcShortNames(): array
{
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src'));
    $names = [];
    foreach ($files as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $names[] = $file->getBasename('.php');
        }
    }

    return $names;
}

test('every interface and default implementation in the extensibility table exists', function () {
    preg_match('/^### Interface-Driven Extensibility\n(.*?)^### /ms', architectureDoc(), $section);
    preg_match_all('/^\| `(\w+)` \|[^|]*\|([^|]*)\|$/m', $section[1] ?? '', $rows, PREG_SET_ORDER);
    expect($rows)->not->toBeEmpty();

    $names = srcShortNames();
    foreach ($rows as [, $interface, $defaults]) {
        expect($names)->toContain($interface);
        preg_match_all('/`(\w+)`/', $defaults, $classes);
        foreach ($classes[1] as $class) {
            expect($names)->toContain($class);
        }
    }
    expect(architectureDoc())->not->toContain('OpenClawConfig');
});

test('the architecture names the server, structured streaming, usage reporting and HTTP status errors', function () {
    expect(architectureDoc())->toContain('`Mcp\Server`')
        ->and(architectureDoc())->toContain('(mcp-server.md)')
        ->and(architectureDoc())->toContain('`StructuredStreaming`')
        ->and(architectureDoc())->toContain('`UsageReporting`')
        ->and(architectureDoc())->toContain('`HttpStatusException`')
        ->and(architectureDoc())->toContain('https://github.com/AgentCoqui/coqui')
        ->and(architectureDoc())->not->toContain('github.com/coquibot/coqui');
});
