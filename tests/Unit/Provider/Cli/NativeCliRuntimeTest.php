<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Provider\Cli\CliProcessRequest;
use CarmeloSantana\PHPAgents\Provider\Cli\NativeCliRuntime;

test('native runtime isolates files, environment and argv and drains both pipes', function () {
    $runtime = new NativeCliRuntime(['PROFILE_NAME' => 'blue']);
    expect($runtime->isAvailable(PHP_BINARY))->toBeTrue()
        ->and($runtime->isAvailable('missing-php-agents-cli'))->toBeFalse();
    $result = $runtime->run(new CliProcessRequest(PHP_BINARY, [
        '-r', <<<'CODE'
        fwrite(STDERR, str_repeat('!', 128000));
        echo json_encode([getcwd(), getenv('PROFILE_NAME'), getenv('EXTRA'), $argv[2],
            file_get_contents($argv[1]), strlen(stream_get_contents(STDIN))]);
        CODE,
        '{{file:schema.json}}', '$(echo nope)',
    ], str_repeat('a', 200000), ['EXTRA' => 'yes'], files: ['schema.json' => 'schema']));
    $rest = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
    $dir = array_shift($rest);
    expect($result->exitCode)->toBe(0)->and($rest)->toBe(['blue', 'yes', '$(echo nope)', 'schema', 200000])
        ->and(is_dir($dir))->toBeFalse()->and(getenv('PROFILE_NAME'))->toBeFalse();
});

test('native runtime bounds stalled children and releases abandoned streams', function () {
    $runtime = new NativeCliRuntime();
    $request = new CliProcessRequest(PHP_BINARY, ['-r', 'echo getcwd(); sleep(5);'], timeout: 0.2);
    $stream = $runtime->stream($request);
    $path = $stream->current()->content;
    expect(is_dir($path))->toBeTrue();
    unset($stream);
    expect(is_dir($path))->toBeFalse();
    expect(fn () => $runtime->run($request))->toThrow(RuntimeException::class, 'timed out');
});

test('a failed process preserves exit status but does not leak stderr through a subscription', function () {
    $runtime = new NativeCliRuntime();
    $result = $runtime->run(new CliProcessRequest(PHP_BINARY, ['-r', 'fwrite(STDERR,"private"); exit(23);']));
    expect($result->exitCode)->toBe(23);
    $adapter = new CarmeloSantana\PHPAgents\Provider\Cli\ClaudeCliVendorAdapter(subscription: true);
    expect(fn () => $adapter->parseResult($result, 'sonnet'))->toThrow(RuntimeException::class, 'Claude CLI reported an error.');
});

test('native runtime excludes ambient billing keys and limits output before buffering it', function () {
    $key = getenv('ANTHROPIC_API_KEY');
    try {
        putenv('ANTHROPIC_API_KEY=ambient');
        $runtime = new NativeCliRuntime(maxBytes: 3);
        expect($runtime->run(new CliProcessRequest(PHP_BINARY, ['-r', 'echo getenv("ANTHROPIC_API_KEY") ?: "ok";']))->stdout)->toBe('ok');
        expect(fn () => $runtime->run(new CliProcessRequest(PHP_BINARY, ['-r', 'echo "long";'])))
            ->toThrow(CarmeloSantana\PHPAgents\Exception\ProviderException::class, 'response exceeded 3 bytes');
    } finally {
        putenv($key === false ? 'ANTHROPIC_API_KEY' : 'ANTHROPIC_API_KEY=' . $key);
    }
});

test('duplex CLI exchanges large frames while draining stderr and leaves the caller workspace intact', function () {
    $channel = new CarmeloSantana\PHPAgents\Provider\Cli\CliChannel();
    $channel->send(['prompt' => str_repeat('a', 200000)]);
    $request = new CliProcessRequest(PHP_BINARY, ['-r', <<<'CODE'
        fwrite(STDERR, str_repeat('!', 180000));
        $prompt = json_decode(fgets(STDIN), true)['prompt'];
        echo json_encode(['length' => strlen($prompt), 'cwd' => getcwd()]) . "\n";
        echo fgets(STDIN);
        CODE]);
    $responses = [];
    foreach ((new NativeCliRuntime(timeout: 3))->exchange($request, __DIR__, $channel) as $frame) {
        if ($frame !== null) {
            $responses[] = json_decode($frame, true, flags: JSON_THROW_ON_ERROR);
            if (count($responses) === 1) {
                $channel->send(['ok' => true]);
            }
        }
    }
    expect($responses)->toBe([['length' => 200000, 'cwd' => __DIR__], ['ok' => true]])
        ->and(is_dir(__DIR__))->toBeTrue();
});
