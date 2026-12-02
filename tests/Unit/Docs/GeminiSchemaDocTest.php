<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Provider\GeminiProvider;

it('lists every unsupported Gemini schema keyword in the tools doc row', function () {
    $keywords = (new ReflectionClassConstant(GeminiProvider::class, 'UNSUPPORTED_KEYWORDS'))->getValue();
    $doc = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/TOOLS-AND-TOOLKITS.md');

    $rows = array_values(array_filter(
        explode("\n", $doc),
        static fn (string $line): bool => str_starts_with($line, '| Gemini |'),
    ));
    expect($rows)->toHaveCount(1);

    // Mutation: add a keyword to UNSUPPORTED_KEYWORDS without adding it to the doc row.
    foreach ($keywords as $keyword) {
        expect($rows[0])->toContain('`' . $keyword . '`');
    }
});
