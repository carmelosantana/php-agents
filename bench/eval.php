<?php

declare(strict_types=1);

use Bench\SubscriptionEval;
use CarmeloSantana\PHPAgents\Provider\ProviderFactory;

require __DIR__ . '/bootstrap.php';

$route = $argv[1] ?? '';
$repeat = filter_var($argv[2] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
$budget = filter_var($argv[3] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
$cases = ['chat', 'stream', 'schema', 'tool'];
$resume = ($argv[4] ?? '') === 'resume';
if ($resume && preg_match('~^(claude-subscription|codex-cli|muse-cli)/~', $route)) {
    $cases[] = 'resume';
}
if (!str_contains($route, '/') || !$repeat || $budget === false || (isset($argv[4]) && !in_array($argv[4], $cases, true))) {
    fwrite(STDERR, "Usage: php bench/eval.php provider/model [runs 1..20] [p95_ms or 0] [chat|stream|schema|tool|resume]\n");
    exit(2);
}

$provider = $resume ? null : ProviderFactory::fromModelString($route);
$failed = false;
foreach (isset($argv[4]) ? [$argv[4]] : $cases as $case) {
    $samples = [];
    for ($i = 0; $i < $repeat; ++$i) {
        $samples[] = $resume ? SubscriptionEval::resume($route) : SubscriptionEval::sample($provider, $case);
    }
    $score = SubscriptionEval::score($samples, $budget);
    echo json_encode(['route' => $route, 'os' => PHP_OS_FAMILY, 'case' => $case, 'samples' => $samples] + $score, JSON_THROW_ON_ERROR), "\n";
    $failed = $failed || !$score['pass'];
}
exit((int) $failed);
