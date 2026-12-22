<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Cli;

use CarmeloSantana\PHPAgents\Config\ModelDefinition;
use CarmeloSantana\PHPAgents\Contract\CliRuntimeInterface;
use CarmeloSantana\PHPAgents\Contract\CliVendorAdapterInterface;
use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Exception\CliAuthException;
use CarmeloSantana\PHPAgents\Exception\PlanLimitException;
use CarmeloSantana\PHPAgents\Provider\Response;
use CarmeloSantana\PHPAgents\Provider\Usage;

final readonly class MuseCliVendorAdapter implements CliVendorAdapterInterface
{
    public function __construct(private string $binary = 'muse') {}

    public function binaryName(): string
    {
        return $this->binary;
    }

    public function buildRequest(array $messages, array $tools, array $options, string $model, bool $stream): CliProcessRequest
    {
        $args = ['exec', '--json', '--provider', 'meta', '--preset', 'empty', '--no-session-log',
            '--no-foreign-personal-context', '--disable-web-tools', '--disable-reminders',
            '--disable-request-user-input', '--prompt-file', '{{file:prompt.txt}}'];
        $files = ['prompt.txt' => CliProtocol::prompt($messages)];
        if ($model !== '') {
            array_push($args, '--model', $model);
        }
        $schema = $options['json_schema'] ?? null;
        if (is_string($schema) && $schema !== '') {
            array_push($args, '--output-schema', '{{file:schema.json}}');
            $files['schema.json'] = $schema;
        }

        return new CliProcessRequest($this->binary, $args, timeout: is_numeric($options['timeout'] ?? null)
            ? (float) $options['timeout'] : null, model: $model, files: $files);
    }

    public function parseResult(CliProcessResult $result, string $model): Response
    {
        $carry = [];
        $chunk = new CliProcessChunk($result->stdout, true, $result->exitCode, $result->stderr);

        return $this->parseChunk($chunk, $model, $carry) ?? throw new \RuntimeException('Missing Muse output.');
    }

    public function parseChunk(CliProcessChunk $chunk, string $model, array &$carry): ?Response
    {
        $text = '';
        $usage = null;
        foreach (CliProtocol::events($chunk, $carry) as $event) {
            $payload = $event['payload'] ?? null;
            if (!is_array($payload)) {
                continue;
            }
            $value = is_string($payload['text'] ?? null) ? $payload['text'] : '';
            switch ($event['payload_type'] ?? '') {
                case 'run.output.delta':
                    $text .= $value;
                    $carry['delta'] = true;
                    break;
                case 'run.usage':
                    foreach (is_array($payload['models'] ?? null) ? $payload['models'] : [] as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $in = (int) ($row['input_tokens'] ?? 0);
                        $out = (int) ($row['output_tokens'] ?? 0);
                        $carry['model'] = $row['model'] ?? $model;
                        $usage = ($usage ?? new Usage())->plus(new Usage($in, $out, $in + $out,
                            is_int($row['cached_tokens'] ?? null) ? $row['cached_tokens'] : null,
                            reasoningTokens: is_int($row['reasoning_tokens'] ?? null) ? $row['reasoning_tokens'] : null));
                    }
                    break;
                case 'run.terminal.completed':
                    $carry['completed'] = true;
                    if (!($carry['delta'] ?? false)) {
                        $text = $value;
                    }
                    break;
                case 'run.terminal.failed':
                case 'run.terminal.cancelled':
                    throw $this->failure((string) json_encode($payload));
            }
        }
        if ($chunk->isLast && ($chunk->exitCode !== 0 || !($carry['completed'] ?? false))) {
            throw $this->failure($chunk->error ?? '');
        }

        return $text === '' && $usage === null && !($carry['completed'] ?? false) ? null
            : new Response($text, ProviderFinishReason::Stop,
                model: is_string($carry['model'] ?? null) ? $carry['model'] : $model, usage: $usage);
    }

    private function failure(string $message): \RuntimeException
    {
        return match (true) {
            (bool) preg_match('/login|logged in|unauthorized|authentication/i', $message) => new CliAuthException('Muse'),
            (bool) preg_match('/quota|usage limit|rate limit|allowance exhausted/i', $message) => new PlanLimitException('Muse'),
            default => new \RuntimeException('Muse CLI did not return a completed turn.'),
        };
    }

    public function isStreamingSupported(): bool
    {
        return true;
    }

    public function discoverModels(CliRuntimeInterface $runtime): array
    {
        $result = $runtime->run(new CliProcessRequest($this->binary, ['exec', '--list-models'], timeout: 15));
        if (!$result->isSuccess()) {
            throw $this->failure($result->stderr);
        }

        return array_map(static fn (string $id) => new ModelDefinition($id, $id, 'muse-cli'),
            preg_split('/\s+/', trim($result->stdout), flags: PREG_SPLIT_NO_EMPTY) ?: []);
    }
}
