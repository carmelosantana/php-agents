<?php

declare(strict_types=1);

/**
 * CPU benchmarks of the library's hot paths, no network: every case replays fixture bytes or works on fixture data.
 *
 *   php bench/run.php [--filter=<regex>] [--repeats=5] [--min-time=1.0] [--warmup=0.5] [--out=<dir>] [--label=<name>]
 *
 * Per case: a warm-up, then --repeats rounds that each run the operation until --min-time seconds have passed,
 * timing every iteration with hrtime. Reported: median, p95, p99, min, max and MAD over all iterations, the median
 * and range of the round medians, ops/s, and the peak memory one operation adds. Writes <out>/<label>.json and .md.
 */

use Bench\Conversations;
use Bench\Fixture;
use Bench\Protocols;
use Bench\Replay;
use Bench\Tools;
use CarmeloSantana\PHPAgents\Agent\Agent;
use CarmeloSantana\PHPAgents\Context\HeuristicCounter;
use CarmeloSantana\PHPAgents\Message\Conversation;
use CarmeloSantana\PHPAgents\Message\SystemMessage;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\Stream\ToolArguments;
use CarmeloSantana\PHPAgents\Provider\StrictSchemaNormalizer;
use CarmeloSantana\PHPAgents\Schema\JsonSchemaRepair;

require __DIR__ . '/bootstrap.php';

$opt = getopt('', ['filter:', 'repeats:', 'min-time:', 'warmup:', 'out:', 'label:']);
$filter = $opt['filter'] ?? null;
$repeats = (int) ($opt['repeats'] ?? 5);
$minTime = (float) ($opt['min-time'] ?? 1.0);
$warmup = (float) ($opt['warmup'] ?? 0.5);
$out = $opt['out'] ?? __DIR__ . '/results';
$label = $opt['label'] ?? 'php' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION . (ini_get('opcache.jit') && ini_get('opcache.jit') !== 'disable' && ini_get('opcache.jit') !== '0' ? '-jit' : '');
$fx = __DIR__ . '/fixtures';

/** @var array<string, array{0: string, 1: \Closure(): mixed, 2?: int}> $cases name => [group, op, bytes per op] */
$cases = [];

// 1. SSE streams through the provider's streamEvents(), and the replay shim alone (to subtract).
foreach (glob("$fx/stream/*.json") ?: [] as $f) {
    $fixture = Fixture::load($f);
    $replay = new Replay($fixture);
    $msgs = [new SystemMessage('You are a concise technical assistant.'), new UserMessage('bench')];
    $tools = ($fixture->meta['tools'] ?? false) ? Tools::agentTools() : [];
    $name = basename($f, '.json');
    $cases["sse.$name"] = ['sse', static function () use ($fixture, $replay, $msgs, $tools): int {
        $p = Protocols::provider($fixture->protocol, 'synth-1', 'https://bench.invalid/v1', $replay->client());
        $n = 0;
        foreach ($p->streamEvents($msgs, $tools) as $_) {
            $n++;
        }

        return $n;
    }, $fixture->responseBytes()];
    $cases["replay.$name"] = ['replay-shim', static function () use ($replay): int {
        $client = $replay->client();
        $r = $client->request('POST', 'https://bench.invalid/x', ['body' => '{}']);
        $n = 0;
        foreach ($client->stream($r) as $chunk) {
            $n += strlen($chunk->getContent());
        }

        return $n;
    }, $fixture->responseBytes()];
}

// 2. Agent loop over replayed turns, deterministic tools included.
foreach (glob("$fx/agent/*.json") ?: [] as $f) {
    $fixture = Fixture::load($f);
    $replay = new Replay($fixture);
    $cases['agent.' . basename($f, '.json')] = ['agent', static function () use ($fixture, $replay): int {
        $agent = new Agent(Protocols::provider($fixture->protocol, 'synth-1', 'https://bench.invalid/v1', $replay->client()),
            (string) $fixture->meta['instructions'], Tools::agentTools());

        return $agent->run(new UserMessage((string) $fixture->meta['input']))->iterations;
    }, $fixture->responseBytes()];
}

// 3. Schema repair and strict normalisation.
$corpus = json_decode((string) file_get_contents("$fx/schema/corpus.json"), true, 512, JSON_THROW_ON_ERROR)['schemas'];
$small = array_diff_key($corpus, ['synth-deep' => 1, 'synth-wide' => 1]);
foreach (['mcp-corpus' => $small, 'synth-deep' => [$corpus['synth-deep']], 'synth-wide' => [$corpus['synth-wide']]] as $name => $set) {
    $cases["schema.repair.$name"] = ['schema', static fn(): int => count(array_map(JsonSchemaRepair::repair(...), $set))];
    $cases["schema.strict.$name"] = ['schema', static fn(): int => count(array_map(StrictSchemaNormalizer::normalize(...), $set))];
}

// 4. Token counting and context fitting.
$convs = Conversations::load("$fx/conversations.json");
$counter = new HeuristicCounter();
foreach (['tokens_1k', 'tokens_32k', 'tokens_128k'] as $name) {
    $messages = Conversations::messages($convs[$name]);
    $conversation = new Conversation();
    foreach ($messages as $m) {
        $conversation->add($m);
    }
    $cases["tokens.heuristic.$name"] = ['tokens', static fn(): int => $counter->countMessages($messages)];
    $cases["tokens.estimate.$name"] = ['tokens', static fn(): int => $conversation->estimateTokens()];
    $cases["context.fit.$name"] = ['tokens', static fn(): int => $conversation->fitWithinBudget(8000)->count()];
}

// 5. Message serialisation: build each protocol's request from a conversation (chat() against a canned reply).
foreach (['messages_10', 'messages_100', 'messages_1000'] as $name) {
    $rows = $convs[$name];
    $cases["messages.objects.$name"] = ['messages', static fn(): int => count(Conversations::messages($rows))];
    $messages = Conversations::messages($rows);
    foreach (Protocols::ALL as $p) {
        $last = ['body' => ''];
        $provider = Protocols::provider($p, 'synth-1', 'https://bench.invalid/v1', Conversations::client($p, $last));
        $cases["messages.request.$p.$name"] = ['messages', static function () use ($provider, $messages, &$last): int {
            $provider->chat($messages);

            return strlen($last['body']);
        }];
    }
}

// 6. Tool dispatch: find the tool by name, decode its JSON arguments, validate and run it; 64 calls per op.
foreach ([10, 100] as $n) {
    $registry = Tools::noopTools($n);
    $names = array_keys($registry);
    $calls = [];
    for ($i = 0; $i < 64; $i++) {
        $calls[] = [$names[($i * 7) % $n], json_encode(['id' => "rec-$i", 'count' => $i, 'note' => str_repeat('x', $i)], JSON_THROW_ON_ERROR)];
    }
    $cases["tools.dispatch.$n"] = ['tools', static function () use ($registry, $calls): int {
        $ok = 0;
        foreach ($calls as [$name, $json]) {
            $args = ToolArguments::decode($json) ?? [];
            $ok += $registry[$name]->execute($args)->content === 'ok' ? 1 : 0;
        }

        return $ok;
    }];
}

/** @param list<float> $s sorted */
function pct(array $s, float $p): float
{
    return $s[(int) min(count($s) - 1, max(0, ceil($p / 100 * count($s)) - 1))];
}

$results = [];
foreach ($cases as $name => $case) {
    if ($filter !== null && !preg_match("/$filter/", $name)) {
        continue;
    }
    [$group, $op] = $case;
    $bytes = $case[2] ?? null;
    $t = hrtime(true);
    do {
        $op();
    } while ((hrtime(true) - $t) / 1e9 < $warmup);
    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();
    $op();
    $peak = memory_get_peak_usage() - $before;
    $all = [];
    $roundMedians = [];
    for ($r = 0; $r < $repeats; $r++) {
        $round = [];
        $start = hrtime(true);
        do {
            $a = hrtime(true);
            $op();
            $round[] = (hrtime(true) - $a) / 1e3;   // µs
        } while ((hrtime(true) - $start) / 1e9 < $minTime);
        sort($round);
        $roundMedians[] = pct($round, 50);
        array_push($all, ...$round);
    }
    sort($all);
    sort($roundMedians);
    $med = pct($all, 50);
    $dev = array_map(static fn(float $x): float => abs($x - $med), $all);
    sort($dev);
    $results[$name] = ['group' => $group, 'n' => count($all), 'median_us' => round($med, 2), 'p95_us' => round(pct($all, 95), 2),
        'p99_us' => round(pct($all, 99), 2), 'min_us' => round($all[0], 2), 'max_us' => round(end($all), 2), 'mad_us' => round(pct($dev, 50), 2),
        'round_median_us' => round(pct($roundMedians, 50), 2), 'round_min_us' => round($roundMedians[0], 2), 'round_max_us' => round(end($roundMedians), 2),
        'ops_per_s' => round(1e6 / $med, 1), 'peak_kb' => round($peak / 1024, 1), 'bytes' => $bytes,
        'mb_per_s' => $bytes ? round($bytes / $med, 2) : null];
    fprintf(STDERR, "%-52s %12.1f µs  p99 %12.1f  (%d iters)  %8.1f KB\n", $name, $med, $results[$name]['p99_us'], count($all), $peak / 1024);
}

$env = ['label' => $label, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'zts' => PHP_ZTS, 'os' => php_uname(),
    'opcache' => ['enable_cli' => ini_get('opcache.enable_cli'), 'jit' => ini_get('opcache.jit'), 'jit_buffer_size' => ini_get('opcache.jit_buffer_size')],
    'extensions' => get_loaded_extensions(), 'git' => getenv('BENCH_GIT') ?: trim((string) shell_exec('git -C ' . escapeshellarg(__DIR__) . ' rev-parse --short=12 HEAD 2>/dev/null')),
    'cpu' => trim((string) shell_exec("grep -m1 'model name' /proc/cpuinfo | cut -d: -f2")), 'date' => gmdate('c'),
    'repeats' => $repeats, 'min_time_s' => $minTime, 'warmup_s' => $warmup, 'fixtures_seed' => 20261208, 'chunking' => '64-512 bytes, xorshift32 seed 1 + exchange'];
@mkdir($out, 0777, true);
file_put_contents("$out/$label.json", json_encode(['env' => $env, 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
$md = ["# php-agents bench: $label\n", "PHP {$env['php']}, JIT " . ($env['opcache']['jit'] ?: 'off') . ", {$env['cpu']}, git {$env['git']}\n",
    '| Case | median µs | p95 | p99 | rounds (min–max) | ops/s | MB/s | peak KB |', '|---|---|---|---|---|---|---|---|'];
foreach ($results as $n => $r) {
    $md[] = sprintf('| %s | %s | %s | %s | %s–%s | %s | %s | %s |', $n, $r['median_us'], $r['p95_us'], $r['p99_us'], $r['round_min_us'], $r['round_max_us'],
        $r['ops_per_s'], $r['mb_per_s'] ?? '—', $r['peak_kb']);
}
file_put_contents("$out/$label.md", implode("\n", $md) . "\n");
fprintf(STDERR, "wrote %s/%s.{json,md}\n", $out, $label);
