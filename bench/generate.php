<?php

declare(strict_types=1);

/**
 * Writes the synthetic fixtures and every fixture's expected outcome (the parity goldens).
 *
 *   php bench/generate.php            synthetic fixtures + goldens for all fixtures (recorded ones included)
 *   php bench/generate.php --goldens  goldens only
 *
 * Everything derives from SEED, so running it twice gives byte-identical files.
 */

use Bench\Fixture;
use Bench\Golden;
use Bench\Protocols;
use Bench\Replay;
use Bench\Rng;
use Bench\Synth;
use Bench\Tools;
use CarmeloSantana\PHPAgents\Agent\Agent;
use CarmeloSantana\PHPAgents\Message\SystemMessage;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\StrictSchemaNormalizer;
use CarmeloSantana\PHPAgents\Schema\JsonSchemaRepair;

require __DIR__ . '/bootstrap.php';

const SEED = 20261208;
const MODEL = 'synth-1';
$dir = __DIR__ . '/fixtures';
$onlyGoldens = in_array('--goldens', $argv, true);

$words = explode(' ', 'the agent reads the stream and builds each tool call from its fragments while the provider sends '
    . 'tokens reasoning text usage and a finish reason so that the loop can decide whether to call a tool or stop '
    . 'kanban board column swimlane task comment subtask schema json token context window budget message request');
$lorem = static function (Rng $rng, int $n) use ($words): string {
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $out[] = $words[$rng->between(0, count($words) - 1)];
        if ($rng->between(0, 14) === 0) {
            $out[] = "\n\n## " . ucfirst($words[$rng->between(0, count($words) - 1)]) . "\n\n";
        }
    }

    return implode(' ', $out);
};

if (!$onlyGoldens) {
    // 1. Streams: small, large (long reasoning + text + five tool calls with big arguments), in all four protocols.
    $rng = new Rng(SEED);
    $big = static fn(int $i): array => ['query' => "section $i", 'limit' => 10, 'note' => $lorem(new Rng(SEED + $i), 1500)];
    $specs = [
        'synth_small' => ['reasoning' => $lorem(new Rng(SEED + 1), 40), 'text' => $lorem(new Rng(SEED + 2), 30), 'tool_calls' => [],
            'usage' => ['prompt' => 120, 'completion' => 70], 'model' => MODEL],
        'synth_large' => ['reasoning' => $lorem(new Rng(SEED + 3), 800), 'text' => $lorem(new Rng(SEED + 4), 2500),
            'tool_calls' => array_map(static fn(int $i): array => ['id' => "call_$i", 'name' => 'search_docs', 'args' => $big($i)], range(1, 5)),
            'usage' => ['prompt' => 9000, 'completion' => 6000], 'model' => MODEL],
    ];
    foreach (Protocols::ALL as $p) {
        foreach ($specs as $name => $spec) {
            $body = Synth::body($p, $spec, SEED);
            (new Fixture("$p.$name", $p, [[
                'request' => ['method' => 'POST', 'path' => '', 'body' => null],
                'response' => ['status' => 200, 'content_type' => 'text/event-stream', 'body' => $body],
            ]], ['source' => 'synthetic', 'seed' => SEED, 'mode' => 'stream', 'tools' => $spec['tool_calls'] !== []]))->save("$dir/stream/$p.$name.json");
        }
    }

    // 2. Agent runs: 1, 5 and 20 turns; every turn but the last calls one tool, the last answers.
    foreach ([1, 5, 20] as $turns) {
        foreach (Protocols::ALL as $p) {
            $ex = [];
            for ($t = 1; $t <= $turns; $t++) {
                $r = new Rng(SEED + 100 * $turns + $t);
                $call = match ($t % 3) {
                    0 => ['id' => "call_t$t", 'name' => 'add', 'args' => ['a' => $r->between(1, 99), 'b' => $r->between(1, 99)]],
                    1 => ['id' => "call_t$t", 'name' => 'get_weather', 'args' => ['city' => ['Paris', 'Tokyo', 'Lima', 'Oslo'][$t % 4]]],
                    default => ['id' => "call_t$t", 'name' => 'search_docs', 'args' => ['query' => "topic $t", 'limit' => 3]],
                };
                $last = $t === $turns;
                $spec = ['reasoning' => $lorem($r, 60), 'text' => $last ? $lorem($r, 120) : '', 'tool_calls' => $last ? [] : [$call],
                    'usage' => ['prompt' => 400 + 150 * $t, 'completion' => 90], 'model' => MODEL];
                $ex[] = ['request' => ['method' => 'POST', 'path' => '', 'body' => null],
                    'response' => ['status' => 200, 'content_type' => 'text/event-stream', 'body' => Synth::body($p, $spec, SEED + $t)]];
            }
            (new Fixture("$p.synth_agent_$turns", $p, $ex, ['source' => 'synthetic', 'seed' => SEED, 'mode' => 'agent',
                'instructions' => 'You are a concise technical assistant. Use the tools when they help.',
                'input' => 'Work through the task step by step with the tools, then summarise.']))->save("$dir/agent/$p.synth_agent_$turns.json");
        }
    }

    // 3. Schemas: the repo's MCP corpus plus a deep and a wide one.
    $corpus = [];
    foreach (glob(__DIR__ . '/../tests/Fixtures/mcp-schemas/*.json') ?: [] as $f) {
        $corpus[basename($f, '.json')] = json_decode((string) file_get_contents($f), true, 512, JSON_THROW_ON_ERROR);
    }
    $deep = ['type' => 'string'];
    for ($d = 0; $d < 12; $d++) {
        $deep = ['type' => 'object', 'properties' => ['level' => ['type' => 'integer'], 'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
            'child' => $deep], 'required' => ['level']];
    }
    $corpus['synth-deep'] = $deep + ['$defs' => ['leaf' => ['type' => ['string', 'null']]]];
    $wide = ['type' => 'object', 'properties' => [], 'required' => []];
    $r = new Rng(SEED);
    for ($k = 0; $k < 300; $k++) {
        $wide['properties']["field_$k"] = match ($k % 6) {
            0 => ['type' => 'string', 'description' => "Field $k", 'maxLength' => 200],
            1 => ['type' => 'integer', 'minimum' => 0],
            2 => ['type' => 'string', 'enum' => ['a', 'b', 'c', $k]],
            3 => ['type' => ['number', 'null']],
            4 => ['oneOf' => [['type' => 'string'], ['type' => 'object', 'properties' => ['v' => ['type' => 'number']]]]],
            default => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'additionalProperties' => true]],
        };
        if ($r->between(0, 2) === 0) {
            $wide['required'][] = "field_$k";
        }
    }
    $corpus['synth-wide'] = $wide;
    file_put_contents("$dir/schema/corpus.json", json_encode(['format' => Fixture::FORMAT, 'schemas' => $corpus], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

    // 4. Conversations for token counting and request building: ~1k, ~32k, ~128k tokens; 10, 100, 1000 messages.
    $convs = [];
    foreach (['tokens_1k' => [8, 120], 'tokens_32k' => [64, 500], 'tokens_128k' => [200, 640], 'messages_10' => [10, 40],
        'messages_100' => [100, 40], 'messages_1000' => [1000, 40]] as $name => [$n, $wordsPer]) {
        $r = new Rng(SEED + crc32($name));
        $msgs = [['role' => 'system', 'content' => 'You are a concise technical assistant.']];
        for ($i = 1; $i < $n; $i++) {
            $msgs[] = match ($i % 4) {
                1 => ['role' => 'user', 'content' => $lorem($r, $wordsPer)],
                2 => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => "call_$i", 'name' => 'search_docs', 'arguments' => ['query' => $lorem($r, 4), 'limit' => 3]]]],
                3 => ['role' => 'tool', 'tool_call_id' => "call_" . ($i - 1), 'content' => $lorem($r, $wordsPer)],
                default => ['role' => 'assistant', 'content' => $lorem($r, $wordsPer)],
            };
        }
        $convs[$name] = $msgs;
    }
    file_put_contents("$dir/conversations.json", json_encode(['format' => Fixture::FORMAT, 'conversations' => $convs], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
}

// Goldens: the schema corpus's repair and strict-normalisation outputs.
$corpusFile = "$dir/schema/corpus.json";
$c = json_decode((string) file_get_contents($corpusFile), true, 512, JSON_THROW_ON_ERROR);
$c['expected'] = [];
foreach ($c['schemas'] as $name => $schema) {
    $c['expected'][$name] = ['repair' => JsonSchemaRepair::repair($schema), 'strict' => StrictSchemaNormalizer::normalize($schema)];
}
file_put_contents($corpusFile, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

// Goldens: replay every stream and agent fixture through the library and store the outcome.
foreach (glob("$dir/stream/*.json") ?: [] as $f) {
    $fx = Fixture::load($f);
    $replay = new Replay($fx);
    $provider = Protocols::provider($fx->protocol, MODEL, 'https://bench.invalid/v1', $replay->client());
    $msgs = [new SystemMessage('You are a concise technical assistant.'), new UserMessage('bench')];
    $fx->expected = Golden::stream($provider->streamEvents($msgs, ($fx->meta['tools'] ?? false) ? Tools::agentTools() : []));
    $fx->save($f);
    printf("%-44s %9d bytes  text=%d reasoning=%d calls=%d finish=%s\n", basename($f), $fx->responseBytes(),
        strlen($fx->expected['text']), strlen($fx->expected['reasoning']), count($fx->expected['tool_calls']), $fx->expected['finish']);
}
foreach (glob("$dir/agent/*.json") ?: [] as $f) {
    $fx = Fixture::load($f);
    $replay = new Replay($fx);
    $agent = new Agent(Protocols::provider($fx->protocol, MODEL, 'https://bench.invalid/v1', $replay->client()),
        (string) $fx->meta['instructions'], Tools::agentTools());
    $out = $agent->run(new UserMessage((string) $fx->meta['input']));
    $fx->expected = Golden::agent($out, $replay->requests);
    $fx->save($f);
    printf("%-44s %9d bytes  turns=%d finish=%s\n", basename($f), $fx->responseBytes(), $out->iterations, $out->finishReason->value);
}
