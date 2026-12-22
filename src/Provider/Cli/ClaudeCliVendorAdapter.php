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
 * Adapter for the Claude Code CLI (`claude`) run as a headless raw LLM.
 *
 * The binary is invoked in print mode (`-p`) with all built-in tools disabled
 * (`--tools ""`) and MCP/session/hook discovery suppressed, so it behaves like a
 * plain chat completion. The full conversation (including any prior tool history)
 * is flattened into a single prompt on stdin; Coqui's own toolkits and safety
 * model stay in control of the turn.
 *
 * The default mode (`--bare`) authenticates only through `ANTHROPIC_API_KEY` or
 * `apiKeyHelper`. Subscription mode uses the login the Claude binary manages in
 * its config directory. The host must never collect or store those credentials.
 * See https://code.claude.com/docs/en/legal-and-compliance (2026-12-01).
 */
final class ClaudeCliVendorAdapter implements CliVendorAdapterInterface
{
    private const DEFAULT_CONTEXT_WINDOW = 200000;

    public function __construct(
        private readonly string $binary = 'claude',
        private readonly bool $subscription = false,
    ) {}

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
        $systemPrompt = '';
        $prompt = CliProtocol::prompt($messages, $systemPrompt);

        $arguments = [
            '-p',
            '--tools', '',
            '--strict-mcp-config',
            ...($this->subscription ? ['--setting-sources', ''] : ['--bare']),
            '--no-session-persistence',
        ];

        if ($model !== '') {
            $arguments[] = '--model';
            $arguments[] = $model;
        }

        if ($systemPrompt !== '') {
            $arguments[] = '--system-prompt';
            $arguments[] = $systemPrompt;
        }

        if ($stream) {
            $arguments[] = '--output-format';
            $arguments[] = 'stream-json';
            $arguments[] = '--verbose';
            $arguments[] = '--include-partial-messages';
        } else {
            $arguments[] = '--output-format';
            $arguments[] = 'json';
        }

        $schema = $options['json_schema'] ?? null;
        if (is_string($schema) && $schema !== '') {
            $arguments[] = '--json-schema';
            $arguments[] = $schema;
        }

        $timeout = isset($options['timeout']) && is_numeric($options['timeout'])
            ? (float) $options['timeout']
            : null;

        return new CliProcessRequest(
            binary: $this->binary,
            arguments: $arguments,
            stdin: $prompt,
            timeout: $timeout,
            model: $model,
        );
    }

    public function parseResult(CliProcessResult $result, string $model): Response
    {
        $data = json_decode(trim($result->stdout), true);

        // The CLI may exit non-zero yet still emit a structured result (e.g.
        // "Not logged in"). Prefer the JSON's own error message when present.
        if (is_array($data) && ($data['is_error'] ?? false) === true) {
            throw $this->classifyError(is_string($data['result'] ?? null) ? $data['result'] : '');
        }

        if ($this->subscription && !$result->isSuccess()) {
            throw $this->classifyError($result->stderr);
        }

        if (!$result->isSuccess() && !is_array($data)) {
            throw new \RuntimeException(sprintf(
                'claude CLI exited with code %d: %s',
                $result->exitCode,
                trim($result->stderr) !== '' ? trim($result->stderr) : trim($result->stdout),
            ));
        }

        if (!is_array($data)) {
            throw new \RuntimeException('claude CLI did not return valid JSON output.');
        }

        $content = is_string($data['result'] ?? null) ? $data['result'] : '';
        if (is_array($data['structured_output'] ?? null)) {
            if (($data['stop_reason'] ?? null) === 'tool_use') {
                $data['stop_reason'] = 'end_turn';
            }
            $content = json_encode($data['structured_output'], JSON_THROW_ON_ERROR);
        }

        $resolvedModel = is_string($data['model'] ?? null) && $data['model'] !== '' ? $data['model'] : $model;

        return new Response(
            content: $content,
            finishReason: $this->mapStopReason($data['stop_reason'] ?? null),
            model: $resolvedModel,
            usage: $this->extractUsage(is_array($data['usage'] ?? null) ? $data['usage'] : null),
        );
    }

    public function parseChunk(CliProcessChunk $chunk, string $model, array &$carry): ?Response
    {
        $responses = [];
        foreach (CliProtocol::events($chunk, $carry) as $event) {
            $response = $this->parseEvent($event, $model, $carry);
            if ($response !== null) {
                $responses[] = $response;
            }
        }

        if ($this->subscription && $chunk->isLast && $chunk->exitCode !== 0) {
            throw $this->classifyError($chunk->error ?? '');
        }

        return $responses === [] ? null : $this->mergeResponses($responses, $model);
    }

    /**
     * @internal
     * @param array<array-key, mixed> $event
     * @param array<string, mixed> $carry
     */
    public function parseEvent(array $event, string $model, array &$carry): ?Response
    {
        return match ($event['type'] ?? '') {
            'stream_event' => $this->parseStreamEvent($event, $model, $carry),
            'assistant' => $this->parseAssistantEvent($event, $model, $carry),
            'result' => $this->parseResultEvent($event, $model, $carry),
            default => null,
        };
    }

    public function isStreamingSupported(): bool
    {
        return true;
    }

    public function discoverModels(CliRuntimeInterface $runtime): array
    {
        // The `claude` CLI has NO machine-readable model-list command — it only
        // accepts `--model <alias|id>`. There is therefore no way to query the
        // live model catalog from the binary; this curated list is the source of
        // truth and is intentionally limited to the stable aliases the CLI
        // resolves at request time. Any full id (e.g. `claude-opus-4-8`) also
        // works via the model string and Coqui's openclaw.json catalog.
        $curated = [
            ['id' => 'fable', 'name' => 'Claude Fable (CLI)', 'maxTokens' => 64000],
            ['id' => 'opus', 'name' => 'Claude Opus (CLI)', 'maxTokens' => 32000],
            ['id' => 'sonnet', 'name' => 'Claude Sonnet (CLI)', 'maxTokens' => 16000],
            ['id' => 'haiku', 'name' => 'Claude Haiku (CLI)', 'maxTokens' => 8192],
        ];

        return array_map(
            fn(array $entry): ModelDefinition => new ModelDefinition(
                id: $entry['id'],
                name: $entry['name'],
                provider: 'claude-cli',
                capabilities: [ModelCapability::Text, ModelCapability::Reasoning],
                reasoning: true,
                contextWindow: self::DEFAULT_CONTEXT_WINDOW,
                maxTokens: $entry['maxTokens'],
                family: 'claude',
                thinking: true,
                metadataSource: 'static-fallback',
                fieldSources: [
                    'contextWindow' => 'static-fallback',
                    'maxTokens' => 'static-fallback',
                ],
            ),
            $curated,
        );
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $carry
     */
    private function parseStreamEvent(array $event, string $model, array &$carry): ?Response
    {
        $delta = $event['event']['delta'] ?? null;
        if (!is_array($delta) || ($delta['type'] ?? '') !== 'text_delta' || !is_string($delta['text'] ?? null)) {
            return null;
        }

        // Mark that incremental deltas are flowing so the terminal full-text
        // events know not to re-emit the same content.
        $carry['saw_delta'] = true;

        return new Response(
            content: $delta['text'],
            finishReason: ProviderFinishReason::Stop,
            model: $model,
        );
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $carry
     */
    private function parseAssistantEvent(array $event, string $model, array &$carry): ?Response
    {
        $message = is_array($event['message'] ?? null) ? $event['message'] : [];
        $resolvedModel = is_string($message['model'] ?? null) && $message['model'] !== '' && $message['model'] !== '<synthetic>'
            ? $message['model']
            : $model;

        // When partial deltas already streamed the text, don't repeat it — but
        // still surface usage if the assistant message carries it.
        $content = ($carry['saw_delta'] ?? false)
            ? ''
            : CliProtocol::stringifyContent(is_array($message['content'] ?? null) ? $message['content'] : []);

        $usage = $this->extractUsage(is_array($message['usage'] ?? null) ? $message['usage'] : null);

        if ($content !== '') {
            $carry['saw_assistant_text'] = true;
        }

        if ($content === '' && $usage === null) {
            return null;
        }

        return new Response(
            content: $content,
            finishReason: ProviderFinishReason::Stop,
            model: $resolvedModel,
            usage: $usage,
        );
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $carry
     */
    private function parseResultEvent(array $event, string $model, array &$carry): Response
    {
        if (($event['is_error'] ?? false) === true) {
            throw $this->classifyError(is_string($event['result'] ?? null) ? $event['result'] : '');
        }

        $carry['completed'] = true;
        // The result event restates the full text; only use it as a fallback when
        // neither streamed deltas nor the assistant event produced content.
        $content = ($carry['saw_delta'] ?? false) || ($carry['saw_assistant_text'] ?? false)
            ? ''
            : (is_string($event['result'] ?? null) ? $event['result'] : '');

        return new Response(
            content: $content,
            finishReason: $this->mapStopReason($event['stop_reason'] ?? null),
            model: is_string($event['model'] ?? null) && $event['model'] !== '' ? $event['model'] : $model,
            usage: $this->extractUsage(is_array($event['usage'] ?? null) ? $event['usage'] : null),
        );
    }

    private function classifyError(string $text): \RuntimeException
    {
        if (!$this->subscription) {
            $message = $text !== '' ? $text : 'claude CLI reported an error.';

            return new \RuntimeException("claude CLI error: {$message}");
        }

        if (preg_match('/not logged in|please run \/login|invalid api key|authentication/i', $text) === 1) {
            return new CliAuthException('Claude');
        }

        if (preg_match('/usage limit|limit reached|rate limit/i', $text) === 1) {
            $resetsAt = preg_match('/\|(\d{9,11})$/', $text, $matches) === 1 ? (int) $matches[1] : null;

            return new PlanLimitException('Claude', $resetsAt);
        }

        return new \RuntimeException('Claude CLI reported an error.');
    }

    /**
     * @param Response[] $responses
     */
    private function mergeResponses(array $responses, string $model): Response
    {
        $content = '';
        $finishReason = ProviderFinishReason::Stop;
        $usage = null;
        $resolvedModel = $model;

        foreach ($responses as $response) {
            $content .= $response->content;
            $finishReason = $response->finishReason;
            $usage = $response->usage ?? $usage;
            $resolvedModel = $response->model !== '' ? $response->model : $resolvedModel;
        }

        return new Response(
            content: $content,
            finishReason: $finishReason,
            model: $resolvedModel,
            usage: $usage,
        );
    }

    /**
     * @param array<string, mixed>|null $usage
     */
    private function extractUsage(?array $usage): ?Usage
    {
        if ($usage === null) {
            return null;
        }

        $input = $this->intValue($usage['input_tokens'] ?? null)
            + $this->intValue($usage['cache_read_input_tokens'] ?? null)
            + $this->intValue($usage['cache_creation_input_tokens'] ?? null);
        $output = $this->intValue($usage['output_tokens'] ?? null);

        if ($input === 0 && $output === 0) {
            return null;
        }

        return new Usage(
            promptTokens: $input,
            completionTokens: $output,
            totalTokens: $input + $output,
            cacheReadTokens: isset($usage['cache_read_input_tokens']) ? $this->intValue($usage['cache_read_input_tokens']) : null,
            cacheWriteTokens: isset($usage['cache_creation_input_tokens']) ? $this->intValue($usage['cache_creation_input_tokens']) : null,
        );
    }

    private function intValue(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }

    private function mapStopReason(mixed $stopReason): ProviderFinishReason
    {
        return match ($stopReason) {
            'max_tokens' => ProviderFinishReason::MaxTokens,
            'tool_use' => ProviderFinishReason::ToolUse,
            'error', 'error_during_execution' => ProviderFinishReason::Error,
            default => ProviderFinishReason::Stop,
        };
    }
}
