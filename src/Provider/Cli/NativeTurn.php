<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Cli;

use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Provider\ProviderFactory;
use CarmeloSantana\PHPAgents\Provider\Stream\ApprovalRequest;
use CarmeloSantana\PHPAgents\Provider\Stream\Finish;
use CarmeloSantana\PHPAgents\Provider\Stream\StreamEvent;
use CarmeloSantana\PHPAgents\Provider\Stream\Tick;

/** One explicitly requested, vendor-executed turn in a trusted workspace. */
final class NativeTurn
{
    private readonly string $workspace;
    private readonly RpcProtocol|ClaudeProtocol $protocol;
    private bool $started = false;
    private ?float $stopAt = null;
    public ?string $sessionId {
        get => $this->protocol->sessionId;
    }

    public function __construct(
        string $route,
        string $workspace,
        ?string $resumeId = null,
        private readonly NativeCliRuntime $runtime = new NativeCliRuntime(),
        private readonly ?string $binary = null,
    ) {
        if ($workspace === '' || !is_dir($workspace) || !($path = realpath($workspace))) {
            throw new \InvalidArgumentException('Provide an existing workspace.');
        }
        if ($resumeId !== null && !preg_match('/^[a-zA-Z0-9_-]+$/D', $resumeId)) {
            throw new \InvalidArgumentException('Invalid native session ID.');
        }
        $this->workspace = $path;
        [$vendor, $model] = ProviderFactory::parseModelString($route);
        $this->protocol = match ($vendor) {
            'claude-subscription' => new ClaudeProtocol($model, $resumeId),
            'codex-cli', 'muse-cli' => new RpcProtocol($model, $path, $resumeId, $vendor === 'muse-cli'),
            default => throw new \InvalidArgumentException('This route does not support native turns.'),
        };
    }

    /** @return \Generator<int, StreamEvent> */
    public function stream(string $prompt): \Generator
    {
        if ($this->started) {
            throw new \LogicException('A native turn can only run once.');
        }
        $this->started = true;
        if ($this->cancelled()) {
            yield new Finish(ProviderFinishReason::Error, 'cancelled', complete: false);

            return;
        }
        $protocol = $this->protocol;
        $request = $protocol->start($prompt, $this->binary);
        try {
            foreach ($this->runtime->exchange($request, $this->workspace, $protocol->channel) as $line) {
                if ($this->stopAt !== null && hrtime(true) >= $this->stopAt) {
                    $event = new Finish(ProviderFinishReason::Error, 'cancelled', complete: false);
                    break;
                }
                if ($line === null) {
                    yield new Tick();
                    continue;
                }
                $frame = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($frame) || array_is_list($frame)) {
                    throw new \UnexpectedValueException('Expected a CLI object.');
                }
                $events = $protocol instanceof ClaudeProtocol ? $protocol->receive($frame, $line) : [$protocol->receive($frame)];
                foreach ($events as $event) {
                    if ($event instanceof Finish) {
                        break 2;
                    }
                    if ($event !== null && !($event instanceof ApprovalRequest && $this->stopAt !== null)) {
                        yield $event;
                    }
                }
            }
        } finally {
            $protocol->pending = [];
        }
        if (!isset($event) || !$event instanceof Finish) {
            throw new \RuntimeException('CLI disconnected before the turn finished.');
        }
        yield $event;
    }

    private function cancelled(): bool
    {
        return $this->stopAt !== null;
    }

    /** Request cancellation and keep draining until Finish or the two-second grace period. */
    public function interrupt(): void
    {
        if ($this->stopAt === null) {
            $this->stopAt = hrtime(true) + 2e9;
            $this->protocol->interrupt();
        }
    }

    public function respond(ApprovalRequest $request, bool $allow): void
    {
        $pending = $this->protocol->pending;
        if ($this->stopAt !== null || ($pending[$request->id] ?? null) !== $request) {
            throw new \LogicException('This approval is not pending on this turn.');
        }
        $this->protocol->respond($request, $allow);
        unset($this->protocol->pending[$request->id]);
    }
}
