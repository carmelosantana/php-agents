<?php

declare(strict_types=1);

use Bench\Fixture;
use Bench\Golden;
use Bench\Protocols;
use Bench\Replay;
use Bench\Tools;
use CarmeloSantana\PHPAgents\Agent\Agent;
use CarmeloSantana\PHPAgents\Message\SystemMessage;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\StrictSchemaNormalizer;
use CarmeloSantana\PHPAgents\Schema\JsonSchemaRepair;

// The bench fixtures are parity goldens: what the library produces from each recorded or synthetic exchange
// is stored with it, so a port can be checked against the same files. These tests keep the goldens true.
require_once __DIR__ . '/../../../bench/bootstrap.php';

$fixtures = __DIR__ . '/../../../bench/fixtures';

/** @return array<string, array{string}> */
function benchFiles(string $glob): array
{
    $out = [];
    foreach (glob($glob) ?: [] as $f) {
        $out[basename($f, '.json')] = [$f];
    }

    return $out;
}

test('a stream fixture replays to its golden at two chunkings', function (string $file) {
    $fx = Fixture::load($file);
    expect($fx->expected)->not->toBe([]);
    foreach ([[64, 512, 1], [16, 64, 7]] as [$min, $max, $seed]) {
        $replay = new Replay($fx, $min, $max, $seed);
        $provider = Protocols::provider($fx->protocol, 'synth-1', 'https://bench.invalid/v1', $replay->client());
        $events = $provider->streamEvents([new SystemMessage('You are a concise technical assistant.'), new UserMessage('bench')],
            ($fx->meta['tools'] ?? false) ? Tools::agentTools() : []);
        expect(Golden::stream($events))->toBe($fx->expected);
    }
})->with(benchFiles("$fixtures/stream/*.json"));

test('an agent fixture replays to its golden', function (string $file) {
    $fx = Fixture::load($file);
    expect($fx->expected)->not->toBe([]);
    $replay = new Replay($fx);
    $agent = new Agent(Protocols::provider($fx->protocol, 'synth-1', 'https://bench.invalid/v1', $replay->client()),
        (string) $fx->meta['instructions'], Tools::agentTools());
    $out = $agent->run(new UserMessage((string) $fx->meta['input']));
    expect(Golden::agent($out, $replay->requests))->toBe($fx->expected);
})->with(benchFiles("$fixtures/agent/*.json"));

test('every schema in the corpus repairs and normalises to its golden', function () use ($fixtures) {
    $c = json_decode((string) file_get_contents("$fixtures/schema/corpus.json"), true, 512, JSON_THROW_ON_ERROR);
    expect($c['expected'] ?? [])->not->toBe([]);
    // Goldens are JSON, so outputs are compared as JSON (an empty object and an empty list stay distinct).
    $json = static fn(mixed $v): string => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $raw = json_decode((string) file_get_contents("$fixtures/schema/corpus.json"), false, 512, JSON_THROW_ON_ERROR);
    foreach ($c['schemas'] as $name => $schema) {
        expect($json(JsonSchemaRepair::repair($schema)))->toBe($json($raw->expected->{$name}->repair), $name)
            ->and($json(StrictSchemaNormalizer::normalize($schema)))->toBe($json($raw->expected->{$name}->strict), $name);
    }
});
