<?php

declare(strict_types=1);

test('ADR 0008 is indexed and records the meaning of stream completion', function () {
    $directory = dirname(__DIR__, 3) . '/docs/adr';
    $adrPath = $directory . '/0008-stream-completion.md';

    // Mutations: remove the ADR, remove its index link, or change its status or completion semantics.
    expect($adrPath)->toBeFile();
    expect((string) file_get_contents($directory . '/README.md'))->toContain('](0008-stream-completion.md)');
    expect((string) file_get_contents($adrPath))
        ->toContain("- Status: accepted (v0.23.0, 2026-12)\n")
        ->toContain(<<<'MARKDOWN'
            - `true`: the provider's end marker was read.
            - `false`: the stream ended before it, through EOF, a throw, or the consumer abandoning the generator.
            - `null`: the source can't tell.
            MARKDOWN);
});
