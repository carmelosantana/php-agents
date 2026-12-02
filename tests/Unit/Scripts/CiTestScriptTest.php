<?php

declare(strict_types=1);

// Runs a copy of scripts/ci-test.sh inside a throwaway project with no vendor/ directory.
// A stub `composer` first on PATH logs its arguments and prints a Pest-style summary for `test`.
// STUB_FAIL=<subcommand> makes that subcommand exit 1.

/**
 * @return array{code: int, lines: list<string>, log: list<string>}
 */
function runCiTestScript(?string $stubFail = null): array
{
    $root = sys_get_temp_dir() . '/ci-test-' . bin2hex(random_bytes(6));
    mkdir($root . '/scripts', 0777, true);
    mkdir($root . '/bin', 0777, true);

    copy(dirname(__DIR__, 3) . '/scripts/ci-test.sh', $root . '/scripts/ci-test.sh');
    chmod($root . '/scripts/ci-test.sh', 0755);

    $stub = <<<'BASH'
#!/usr/bin/env bash
echo "$*" >> "$STUB_LOG"
if [[ "$1" == "test" ]]; then
    echo "  Tests:    3 passed (3 assertions)"
fi
if [[ "${STUB_FAIL:-}" == "$1" ]]; then
    exit 1
fi
exit 0
BASH;
    file_put_contents($root . '/bin/composer', $stub . "\n");
    chmod($root . '/bin/composer', 0755);

    $log = $root . '/composer.log';
    $env = [
        'PATH' => $root . '/bin:' . (getenv('PATH') ?: '/usr/bin:/bin'),
        'HOME' => (string) getenv('HOME'),
        'STUB_LOG' => $log,
    ];
    if ($stubFail !== null) {
        $env['STUB_FAIL'] = $stubFail;
    }

    $process = proc_open(
        ['bash', $root . '/scripts/ci-test.sh'],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $root,
        $env,
    );
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $code = proc_close($process);

    $lines = array_values(array_filter(
        array_map('trim', explode("\n", $output)),
        static fn (string $line): bool => $line !== '',
    ));
    $logged = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];

    exec('rm -rf ' . escapeshellarg($root));

    return ['code' => $code, 'lines' => $lines, 'log' => $logged];
}

test('ci-test.sh installs when vendor is missing', function () {
    $run = runCiTestScript();

    expect($run['log'][0] ?? null)->toBe('install --prefer-dist --no-progress --no-interaction')
        ->and($run['code'])->toBe(0);
});

test('ci-test.sh ends with the Pest summary and EXIT', function () {
    $run = runCiTestScript();

    expect(array_slice($run['lines'], -2))->toBe(['Tests:    3 passed (3 assertions)', 'EXIT=0']);
});

test('a failing test run ends EXIT=1 before PHPStan', function () {
    $run = runCiTestScript('test');

    expect($run['code'])->toBe(1)
        ->and(end($run['lines']))->toBe('EXIT=1')
        ->and($run['log'])->not->toContain('analyse');
});

test('a failing style check ends EXIT=1 before PHPStan', function () {
    $run = runCiTestScript('lint');

    expect($run['code'])->toBe(1)
        ->and(end($run['lines']))->toBe('EXIT=1')
        ->and($run['log'])->toContain('lint')
        ->and($run['log'])->not->toContain('analyse');
});
