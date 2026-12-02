<?php

declare(strict_types=1);

it('contains no eval() in src, tests or examples', function () {
    $root = dirname(__DIR__, 3);
    $hits = [];

    foreach (['src', 'tests', 'examples'] as $dir) {
        if (!is_dir($root . '/' . $dir)) {
            continue;
        }

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            foreach (PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $token) {
                if ($token->id === T_EVAL) {
                    $hits[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $token->line;
                }
            }
        }
    }

    sort($hits);

    // Mutation: call eval() in any PHP file under src/, tests/ or examples/.
    expect($hits)->toBe([]);
});
