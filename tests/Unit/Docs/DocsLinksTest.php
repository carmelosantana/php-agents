<?php

declare(strict_types=1);

// The guides linked lower-case file names (agents.md, tools-and-toolkits.md) while the files are
// upper-case, which breaks on a case-sensitive file system and on GitHub. Every relative link in
// the guides must name a file that exists, and every anchor must name a heading in that file.

/** GitHub's heading anchor: lower-cased, punctuation dropped, spaces turned into hyphens. */
function docsHeadingSlug(string $heading): string
{
    $slug = mb_strtolower(trim($heading));
    $slug = (string) preg_replace('/[^\p{L}\p{N} _-]/u', '', $slug);

    return str_replace(' ', '-', $slug);
}

/** @return list<string> */
function docsHeadingSlugs(string $path): array
{
    $doc = (string) file_get_contents($path);
    $doc = (string) preg_replace('/^```.*?^```$/ms', '', $doc);
    preg_match_all('/^#{1,6} (.+)$/m', $doc, $m);

    return array_map(docsHeadingSlug(...), $m[1]);
}

test('every relative link in the guides resolves, anchors included', function (string $guide) {
    $root = dirname(__DIR__, 3);
    $path = $root . '/' . $guide;
    $doc = (string) preg_replace('/^```.*?^```$/ms', '', (string) file_get_contents($path));
    expect($doc)->not->toBe('');
    preg_match_all('/\]\((?!https?:|mailto:)([^)\s]*)\)/', $doc, $m);

    foreach ($m[1] as $link) {
        [$file, $anchor] = array_pad(explode('#', $link, 2), 2, '');
        $target = $file === '' ? $path : dirname($path) . '/' . $file;
        expect(file_exists($target))->toBeTrue("{$guide} links a missing file: {$link}");
        if ($anchor !== '' && str_ends_with($target, '.md')) {
            expect(docsHeadingSlugs($target))->toContain($anchor);
        }
    }
})->with([
    'docs/GETTING-STARTED.md',
    'docs/PROVIDERS.md',
    'docs/AGENTS.md',
    'docs/TOOLS-AND-TOOLKITS.md',
    'docs/ARCHITECTURE.md',
    'docs/MEMORY.md',
    'docs/mcp-server.md',
    'docs/GITHUB-ACTIONS.md',
    'docs/adr/README.md',
]);
