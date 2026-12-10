<?php

declare(strict_types=1);

/**
 * Records real provider traffic into bench fixtures: the library's own providers and Agent run against a live,
 * OpenAI-, Responses- and Anthropic-compatible server (Ollama), and every exchange is saved byte for byte.
 *
 *   BENCH_BASE_URL=http://<ollama-host>:11434/v1 BENCH_MODEL=qwen3.5:9b php bench/record.php [protocol ...]
 *
 * The base URL and model come from the environment and are not written into the fixtures' requests.
 */

use Bench\Fixture;
use Bench\Protocols;
use Bench\Tools;
use CarmeloSantana\PHPAgents\Agent\Agent;
use CarmeloSantana\PHPAgents\Message\SystemMessage;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require __DIR__ . '/bootstrap.php';

$base = getenv('BENCH_BASE_URL') ?: exit("BENCH_BASE_URL is required (an OpenAI-compatible /v1 base)\n");
$model = getenv('BENCH_MODEL') ?: 'qwen3.5:9b';
$protocols = array_slice($argv, 1) ?: ['openai-chat', 'openai-responses', 'anthropic'];
$real = HttpClient::create(['timeout' => 600, 'max_duration' => 1200]);

/** @var list<array<string, mixed>> $log */
$log = [];
$recorder = new MockHttpClient(static function (string $method, string $url, array $options) use ($real, &$log): MockResponse {
    $headers = [];
    foreach ($options['normalized_headers'] ?? [] as $lines) {
        foreach ($lines as $line) {
            [$k, $v] = explode(': ', $line, 2);
            $headers[$k] = $v;
        }
    }
    $r = $real->request($method, $url, ['headers' => $headers, 'body' => $options['body'] ?? '']);
    $body = $r->getContent(false);
    $type = $r->getHeaders(false)['content-type'][0] ?? 'application/octet-stream';
    $log[] = [
        'request' => ['method' => $method, 'path' => (string) parse_url($url, PHP_URL_PATH), 'body' => json_decode((string) ($options['body'] ?? 'null'), true)],
        'response' => ['status' => $r->getStatusCode(), 'content_type' => $type, 'body' => $body],
    ];

    return new MockResponse($body, ['http_code' => $r->getStatusCode(), 'response_headers' => ['content-type' => $type]]);
});

$system = new SystemMessage('You are a concise technical assistant.');
$cases = [
    'text_small' => [[new UserMessage('Reply with one short, friendly sentence about Kanban boards.')], false],
    'text_large' => [[new UserMessage('Write a detailed, roughly 1,200-word technical explanation of TCP congestion control: '
        . 'slow start, congestion avoidance, fast retransmit and recovery, CUBIC and BBR. Use markdown headings and a bullet list in each section.')], false],
    'tool_call' => [[new UserMessage('What is the weather in Paris right now? Use the get_weather tool.')], true],
];

foreach ($protocols as $protocol) {
    foreach ($cases as $name => [$messages, $withTools]) {
        $log = [];
        $provider = Protocols::provider($protocol, $model, $base, $recorder);
        $t = microtime(true);
        foreach ($provider->streamEvents([$system, ...$messages], $withTools ? Tools::agentTools() : []) as $_) {
        }
        (new Fixture("$protocol.$name", $protocol, $log, [
            'source' => 'recorded', 'model' => $model, 'recorded_at' => gmdate('c'), 'mode' => 'stream', 'tools' => $withTools,
        ]))->save(__DIR__ . "/fixtures/stream/$protocol.$name.json");
        printf("%-34s %3d exchange(s) %8d bytes %6.1fs\n", "$protocol.$name", count($log), strlen($log[0]['response']['body']), microtime(true) - $t);
    }

    // A real agent run with tools: several turns, each one exchange.
    $log = [];
    $agent = new Agent(Protocols::provider($protocol, $model, $base, $recorder), 'You are a concise technical assistant. Use the tools when they help.', Tools::agentTools());
    $t = microtime(true);
    $out = $agent->run(new UserMessage('Look up the weather in Paris and in Tokyo with get_weather, then add the two temp_c values with the add tool, and report the sum in one sentence.'));
    (new Fixture("$protocol.agent_tools", $protocol, $log, [
        'source' => 'recorded', 'model' => $model, 'recorded_at' => gmdate('c'), 'mode' => 'agent',
        'instructions' => 'You are a concise technical assistant. Use the tools when they help.',
        'input' => 'Look up the weather in Paris and in Tokyo with get_weather, then add the two temp_c values with the add tool, and report the sum in one sentence.',
    ]))->save(__DIR__ . "/fixtures/agent/$protocol.agent_tools.json");
    printf("%-34s %3d exchange(s) iterations=%d finish=%s %6.1fs\n", "$protocol.agent_tools", count($log), $out->iterations, $out->finishReason->value, microtime(true) - $t);
}
