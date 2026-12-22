<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Cli;

use CarmeloSantana\PHPAgents\Config\ModelDefinition;
use CarmeloSantana\PHPAgents\Contract\CliRuntimeInterface;
use CarmeloSantana\PHPAgents\Contract\CliVendorAdapterInterface;
use CarmeloSantana\PHPAgents\Enum\ModelCapability;
use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Exception\CliAuthException;
use CarmeloSantana\PHPAgents\Exception\PlanLimitException;
use CarmeloSantana\PHPAgents\Provider\Response;
use CarmeloSantana\PHPAgents\Provider\Usage;

/**
 * Adapter for `codex exec --json` using the login managed by the Codex CLI.
 *
 * Streaming emits text per completed agent-message item. When a runtime
 * fragment contains multiple completed items, their text is returned together.
 */
final class CodexCliVendorAdapter implements CliVendorAdapterInterface
{
    public function __construct(private readonly string $binary = 'codex') {}

    public function binaryName(): string
    {
        return $this->binary;
    }

    public function buildRequest(
        array $messages,
        array $tools,
        array $options,
        string $model,
        bool $stream,
    ): CliProcessRequest {
        $arguments = [
            'exec', '--json', '--ephemeral', '--skip-git-repo-check',
            '-s', 'read-only', '--ignore-user-config',
        ];

        if ($model !== '') {
            $arguments[] = '-m';
            $arguments[] = $model;
        }

        $files = [];
        $schema = $options['json_schema'] ?? null;
        if (is_string($schema) && $schema !== '') {
            $arguments[] = '--output-schema';
            $arguments[] = '{{file:schema.json}}';
            $files['schema.json'] = $schema;
        }
        $arguments[] = '-';

        $timeout = $options['timeout'] ?? null;

        return new CliProcessRequest(
            binary: $this->binaryName(),
            arguments: $arguments,
            stdin: CliProtocol::prompt($messages),
            timeout: is_numeric($timeout) ? (float) $timeout : null,
            model: $model,
            files: $files,
        );
    }

    public function parseResult(CliProcessResult $result, string $model): Response
    {
        $carry = [];
        $chunk = new CliProcessChunk($result->stdout, true, $result->exitCode, $result->stderr);

        return $this->parseEvents($chunk, $model, $carry, finalMessageOnly: true)
            ?? throw new \RuntimeException('Codex CLI did not return a completed turn.');
    }

    public function parseChunk(CliProcessChunk $chunk, string $model, array &$carry): ?Response
    {
        return $this->parseEvents($chunk, $model, $carry, finalMessageOnly: false);
    }

    /** @param array<string, mixed> $carry */
    private function parseEvents(
        CliProcessChunk $chunk,
        string $model,
        array &$carry,
        bool $finalMessageOnly,
    ): ?Response {
        $content = '';
        $usage = null;
        $completed = false;

        foreach (CliProtocol::events($chunk, $carry) as $event) {
            switch ($event['type'] ?? null) {
                case 'item.completed':
                    $item = $event['item'] ?? null;
                    if (is_array($item) && ($item['type'] ?? null) === 'agent_message' && is_string($item['text'] ?? null)) {
                        $content = $finalMessageOnly ? $item['text'] : $content . $item['text'];
                    }
                    break;
                case 'turn.completed':
                    $completed = $carry['completed'] = true;
                    $usage = $this->extractUsage($event['usage'] ?? null);
                    break;
                case 'turn.failed':
                    $error = $event['error'] ?? null;
                    throw $this->classifyError(is_array($error) ? $error : []);
                case 'error':
                    $message = $event['message'] ?? null;
                    if (!is_string($message) || !str_starts_with($message, 'Reconnecting...')) {
                        $carry['error'] = $event;
                    }
                    break;
            }
        }

        if ($chunk->isLast && !($carry['completed'] ?? false)) {
            $error = $carry['error'] ?? null;
            if (is_array($error)) {
                throw $this->classifyError($error);
            }

            if ($chunk->error !== null && trim($chunk->error) !== '') {
                throw $this->classifyError(['message' => $chunk->error]);
            }

            throw new \RuntimeException('Codex CLI did not return a completed turn.');
        }

        if ($content === '' && !$completed) {
            return null;
        }

        return new Response(
            content: $content,
            finishReason: ProviderFinishReason::Stop,
            model: $model,
            usage: $usage,
        );
    }

    public function isStreamingSupported(): bool
    {
        return true;
    }

    public function discoverModels(CliRuntimeInterface $runtime): array
    {
        return array_map(
            static fn (string $id, string $name): ModelDefinition => new ModelDefinition(
                id: $id,
                name: $name,
                provider: 'codex-cli',
                capabilities: [ModelCapability::Text, ModelCapability::Reasoning],
                reasoning: true,
                thinking: true,
                metadataSource: 'static-fallback',
            ),
            ['gpt-5.5-codex', 'gpt-5.5'],
            ['GPT-5.5 Codex (CLI)', 'GPT-5.5 (CLI)'],
        );
    }

    private function extractUsage(mixed $usage): ?Usage
    {
        if (!is_array($usage)) {
            return null;
        }

        // Codex includes cached and reasoning tokens in the reported totals.
        $input = $this->tokenCount($usage['input_tokens'] ?? null) ?? 0;
        $output = $this->tokenCount($usage['output_tokens'] ?? null) ?? 0;

        return new Usage(
            promptTokens: $input,
            completionTokens: $output,
            totalTokens: $input + $output,
            cacheReadTokens: $this->tokenCount($usage['cached_input_tokens'] ?? null),
            cacheWriteTokens: $this->tokenCount($usage['cache_write_input_tokens'] ?? null),
            reasoningTokens: $this->tokenCount($usage['reasoning_output_tokens'] ?? null),
        );
    }

    private function tokenCount(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    /** @param array<array-key, mixed> $error */
    private function classifyError(array $error): \RuntimeException
    {
        $message = is_string($error['message'] ?? null) ? strtolower($error['message']) : '';
        if (str_contains($message, '401 unauthorized') || str_contains($message, 'not signed in') || str_contains($message, 'not logged in')) {
            return new CliAuthException('Codex');
        }

        if (str_contains($message, 'usage limit') || str_contains($message, 'rate limit')) {
            $resetsAt = $error['resets_at'] ?? null;

            return new PlanLimitException('Codex', is_int($resetsAt) ? $resetsAt : null);
        }

        return new \RuntimeException('Codex CLI reported an error.');
    }
}
