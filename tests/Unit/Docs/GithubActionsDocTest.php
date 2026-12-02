<?php

declare(strict_types=1);

function githubActionsDoc(): string
{
    return (string) file_get_contents(dirname(__DIR__, 3) . '/docs/GITHUB-ACTIONS.md');
}

test('the CI guide names every composer command the workflow runs', function () {
    $workflow = (string) file_get_contents(dirname(__DIR__, 3) . '/.github/workflows/ci.yml');
    preg_match_all('/run: (composer (?:test|lint|analyse|audit))\b/', $workflow, $m);

    expect($m[1])->toContain('composer lint');
    foreach (array_unique($m[1]) as $command) {
        expect(githubActionsDoc())->toContain('`' . $command);
    }
    expect(githubActionsDoc())->toContain('--prefer-lowest');
});

test('the branch protection list names every check the matrix produces', function () {
    $workflow = (string) file_get_contents(dirname(__DIR__, 3) . '/.github/workflows/ci.yml');
    preg_match("/php: \\[([^\\]]+)\\]/", $workflow, $php);
    preg_match("/dependencies: \\[([^\\]]+)\\]/", $workflow, $deps);
    $versions = array_map(static fn (string $v): string => trim($v, " '"), explode(',', $php[1]));
    $dependencies = array_map(static fn (string $v): string => trim($v, " '"), explode(',', $deps[1]));

    foreach ($versions as $version) {
        expect(githubActionsDoc())->toContain("`Tests (PHP {$version})`");
        foreach ($dependencies as $dependency) {
            expect(githubActionsDoc())->toContain("`PHPStan (PHP {$version}, {$dependency})`");
        }
    }
});

test('ci-test.sh points at the CI guide and the guide lists the steps it runs', function () {
    $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/ci-test.sh');
    preg_match('#docs/[A-Za-z-]+\.md#', $script, $link);

    expect($link[0] ?? '')->toBe('docs/GITHUB-ACTIONS.md')
        ->and(githubActionsDoc())->toContain('`composer test`, `composer lint` and `composer analyse`');
});
