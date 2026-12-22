<?php

declare(strict_types=1);

// UntrustedText (finish telemetry on every run, provider and tool error text) calls mb_scrub(),
// mb_strlen() and mb_substr(), so mbstring is a runtime requirement, declared as the extension
// itself rather than a polyfill dependency.

test('composer.json requires ext-mbstring at runtime', function () {
    /** @var array{require?: array<string, string>, 'require-dev'?: array<string, string>} $composer */
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($composer['require'] ?? [])->toHaveKey('ext-mbstring')
        ->and($composer['require']['ext-mbstring'] ?? null)->toBe('*');
});

test('CI and release builds discard checkout credentials before running project code', function (string $file) {
    $workflow = file_get_contents(dirname(__DIR__, 2) . "/.github/workflows/{$file}.yml");
    preg_match_all('/uses: actions\/checkout@[^\n]+\n((?:        [^\n]+\n)*)/', $workflow, $matches);
    expect($matches[1])->not->toBeEmpty();
    foreach ($matches[1] as $settings) {
        expect($settings)->toContain('persist-credentials: false');
    }
})->with(['ci', 'release']);

test('release installs audit the resolved trees without shared caches', function () {
    $workflow = file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/release.yml');
    expect($workflow)->not->toContain('actions/cache')
        ->and(substr_count($workflow, 'composer audit --locked'))->toBe(2)
        ->and($workflow)->toContain('composer audit --locked --no-dev --no-plugins --no-scripts');
});
