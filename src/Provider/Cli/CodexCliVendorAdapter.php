<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Cli;

use CarmeloSantana\PHPAgents\Config\ModelDefinition;
use CarmeloSantana\PHPAgents\Contract\CliRuntimeInterface;
use CarmeloSantana\PHPAgents\Contract\CliVendorAdapterInterface;
use CarmeloSantana\PHPAgents\Contract\MessageInterface;
use CarmeloSantana\PHPAgents\Enum\ModelCapability;
use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Enum\Role;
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
    public function binaryName(): string
    {
        return 'codex';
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
            stdin: $this->flattenConversation($messages),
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
        $buffer = $carry['buffer'] ?? '';
        $lines = explode("\n", (is_string($buffer) ? $buffer : '') . $chunk->content);
        $carry['buffer'] = $chunk->isLast ? '' : array_pop($lines);

        $content = '';
        $usage = null;
        $completed = false;

        foreach ($lines as $line) {
            $event = json_decode($line, true);
            if (!is_array($event)) {
                continue;
            }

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

    /** @param MessageInterface[] $messages */
    private function flattenConversation(array $messages): string
    {
        $system = '';
        $transcript = [];

        foreach ($messages as $message) {
            $text = $this->stringifyContent($message->content());
            switch ($message->role()) {
                case Role::System:
                    $system = $text;
                    break;
                case Role::User:
                    if ($text !== '') {
                        $transcript[] = "User: {$text}";
                    }
                    break;
                case Role::Assistant:
                    $parts = $text !== '' ? ["Assistant: {$text}"] : [];
                    foreach ($message->toolCalls() as $call) {
                        $arguments = json_encode($call->arguments, JSON_UNESCAPED_SLASHES);
                        $parts[] = sprintf('Assistant called tool %s with %s', $call->name, $arguments !== false ? $arguments : '{}');
                    }
                    if ($parts !== []) {
                        $transcript[] = implode("\n", $parts);
                    }
                    break;
                case Role::Tool:
                    $id = $message->toolCallId();
                    $label = $id !== null && $id !== '' ? " (call {$id})" : '';
                    $transcript[] = "Tool result{$label}: {$text}";
                    break;
            }
        }

        if ($system !== '') {
            array_unshift($transcript, $system);
        }

        return implode("\n\n", $transcript);
    }

    /** @param string|array<array<string, mixed>> $content */
    private function stringifyContent(string|array $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        $parts = [];
        foreach ($content as $block) {
            if (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $parts[] = $block['text'];
            }
        }

        return implode("\n", $parts);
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
