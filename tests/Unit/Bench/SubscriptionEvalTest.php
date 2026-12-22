<?php

declare(strict_types=1);

use Bench\SubscriptionEval;

require_once __DIR__ . '/../../../bench/bootstrap.php';

test('eval counts unavailable samples separately and fails ties or slow runs', function () {
    $good = ['status' => 'pass', 'ms' => 12];
    $wrong = ['status' => 'wrong', 'ms' => 10];
    $bad = ['status' => 'error', 'ms' => 1];
    $summary = SubscriptionEval::score([$good, $wrong, $bad]);
    expect($summary['available'])->toBe(2)->and($summary['correct'])->toBe(1)
        ->and($summary['pass'])->toBeFalse()->and($summary['p95_ms'])->toBe(12)
        ->and(SubscriptionEval::score([$good, $good, $bad])['pass'])->toBeTrue()
        ->and(SubscriptionEval::score([$good], 8)['pass'])->toBeFalse();
});

test('eval records actual model, usage and termination without response or prompt data', function () {
    $runtime = (new Tests\Support\Runtime\FakeCliRuntime())->withResult(new CarmeloSantana\PHPAgents\Provider\Cli\CliProcessResult(
        0, '{"result":"42","model":"resolved","usage":{"input_tokens":3,"output_tokens":2}}',
    ));
    $provider = CarmeloSantana\PHPAgents\Provider\ProviderFactory::fromModelString('claude-subscription/sonnet', cliRuntime: $runtime);
    $sample = SubscriptionEval::sample($provider, 'chat');
    expect($sample['status'])->toBe('pass')->and($sample['requests'])->toBe([
        ['model' => 'resolved', 'tokens' => 5, 'finish' => 'stop', 'complete' => true],
    ]);
});

test('resume eval verifies fresh recall across processes and never prints the marker or session', function () {
    $binary = tempnam(sys_get_temp_dir(), 'test-eval-');
    try {
        file_put_contents($binary, '#!' . PHP_BINARY . "\n<?php\n" . <<<'CODE'
            $prompt = json_decode(fgets(STDIN), true)['message']['content'];
            $resume = array_search('--resume', $argv, true);
            if ($resume === false) {
                if (!preg_match('/\b[A-F0-9]{12}\b/', $prompt, $m)) exit(15);
                $id = 'private-' . $m[0];
                $reply = 'OK';
            } else {
                $id = $argv[$resume + 1];
                $reply = substr($id, 8);
                if (str_contains($prompt, $reply)) exit(16);
            }
            echo json_encode(['type' => 'result', 'session_id' => $id, 'stop_reason' => 'end_turn',
                'result' => $reply, 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]) . "\n";
            CODE);
        chmod($binary, 0700);
        $sample = SubscriptionEval::resume('claude-subscription/sonnet', $binary);
        expect($sample['status'])->toBe('pass')
            ->and(array_column($sample['requests'], 'tokens'))->toBe([3, 3])
            ->and(json_encode($sample))->not->toContain('private-')->not->toMatch('/[A-F0-9]{12}/');
    } finally {
        unlink($binary);
    }
});
