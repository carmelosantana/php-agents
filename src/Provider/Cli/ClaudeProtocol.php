<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Cli;

use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Provider\Stream\ApprovalRequest;
use CarmeloSantana\PHPAgents\Provider\Stream\Finish;
use CarmeloSantana\PHPAgents\Provider\Stream\NativeToolActivity;
use CarmeloSantana\PHPAgents\Provider\Stream\StreamEvent;
use CarmeloSantana\PHPAgents\Provider\Stream\TextDelta;

/** @internal Claude Code stream-json control protocol. */
final class ClaudeProtocol
{
    public ?string $sessionId = null;
    /** @var array<array-key, ApprovalRequest> */
    public array $pending = [];
    /** @var array<string, mixed> */
    private array $carry = [];
    /** @var array<array-key, string> */
    private array $inputs = [];
    private bool $interrupted = false;

    public function __construct(
        private string $model,
        private readonly ?string $resumeId,
        public readonly CliChannel $channel = new CliChannel(),
        private readonly ClaudeCliVendorAdapter $adapter = new ClaudeCliVendorAdapter(subscription: true),
    ) {}

    public function start(string $prompt, ?string $binary): CliProcessRequest
    {
        $this->channel->send(['type' => 'user', 'message' => ['role' => 'user', 'content' => $prompt],
            'parent_tool_use_id' => null, 'session_id' => $this->resumeId ?? '']);

        return new CliProcessRequest($binary ?? 'claude', [
            '-p', '--input-format', 'stream-json', '--output-format', 'stream-json', '--verbose',
            '--include-partial-messages', '--permission-prompt-tool', 'stdio', '--permission-mode', 'default',
            '--strict-mcp-config', '--setting-sources', '',
            ...($this->model === '' ? [] : ['--model', $this->model]),
            ...($this->resumeId === null ? [] : ['--resume', $this->resumeId]),
        ]);
    }

    public function interrupt(): void
    {
        $this->interrupted = true;
        $this->channel->send(['type' => 'control_request', 'request_id' => bin2hex(random_bytes(12)),
            'request' => ['subtype' => 'interrupt']]);
    }

    public function respond(ApprovalRequest $request, bool $allow): void
    {
        // Decode the original input as objects so an approval preserves {} and nested lists exactly.
        $response = $allow ? ['behavior' => 'allow', 'updatedInput' => json_decode($this->inputs[$request->id])->request->input]
            : ['behavior' => 'deny', 'message' => 'Denied by host.'];
        unset($this->inputs[$request->id]);
        $this->channel->send(['type' => 'control_response', 'response' => [
            'subtype' => 'success', 'request_id' => $request->id, 'response' => $response,
        ]]);
    }

    /**
     * @param array<string, mixed> $frame
     * @return iterable<StreamEvent>
     */
    public function receive(array $frame, string $line): iterable
    {
        $type = $frame['type'] ?? '';
        $id = $frame['request_id'] ?? '';
        if ($type === 'control_cancel_request') {
            unset($this->pending[$id], $this->inputs[$id]);
        }
        if ($type === 'control_request') {
            $p = $frame['request'];
            if (($p['subtype'] ?? '') !== 'can_use_tool' || $id === '' || !isset($p['input'], $p['tool_name'])) {
                $this->channel->send(['type' => 'control_response', 'response' => [
                    'subtype' => 'error', 'request_id' => $id, 'error' => 'Unsupported request',
                ]]);

                return;
            }
            $this->inputs[$id] = $line;
            yield $this->pending[$id] = new ApprovalRequest($id, $p['tool_name'], $p);

            return;
        }
        if (($frame['parent_tool_use_id'] ?? null) !== null) {
            return;
        }
        if ($type === 'system' && ($frame['subtype'] ?? '') === 'init') {
            $this->model = $frame['model'] ?? $this->model;
        }
        if (isset($frame['session_id']) && $frame['session_id'] !== '') {
            if ($frame['session_id'] !== ($this->sessionId ?? $this->resumeId ?? $frame['session_id'])) {
                throw new \UnexpectedValueException('Unexpected Claude session.');
            }
            $this->sessionId = $frame['session_id'];
        }
        if ($type === 'assistant' || $type === 'user') {
            $content = $frame['message']['content'] ?? [];
            foreach (is_array($content) ? $content : [] as $block) {
                if ($block['type'] === 'tool_use') {
                    yield new NativeToolActivity($block['id'], $block['name'], 'started', $block);
                } elseif ($block['type'] === 'tool_result') {
                    yield new NativeToolActivity($block['tool_use_id'], 'tool_result', 'completed', $block);
                }
            }
        }
        if ($type === 'result' && $this->interrupted) {
            yield new Finish(ProviderFinishReason::Error, 'interrupted', model: $this->model, complete: true);

            return;
        }
        $response = $this->adapter->parseEvent($frame, $this->model, $this->carry);
        if ($response === null) {
            return;
        }
        if ($response->content !== '') {
            yield new TextDelta($response->content);
        }
        if ($type === 'result') {
            yield new Finish($response->finishReason, $frame['stop_reason'] ?? $frame['subtype'] ?? '',
                $response->usage, $response->model, complete: true);
        }
    }
}
