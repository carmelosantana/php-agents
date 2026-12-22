<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Cli;

use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Exception\CliAuthException;
use CarmeloSantana\PHPAgents\Exception\PlanLimitException;
use CarmeloSantana\PHPAgents\Provider\Stream\ApprovalRequest;
use CarmeloSantana\PHPAgents\Provider\Stream\Finish;
use CarmeloSantana\PHPAgents\Provider\Stream\NativeToolActivity;
use CarmeloSantana\PHPAgents\Provider\Stream\StreamEvent;
use CarmeloSantana\PHPAgents\Provider\Stream\TextDelta;
use CarmeloSantana\PHPAgents\Provider\Usage;

/** @internal */
final class RpcProtocol
{
    public readonly CliChannel $channel;
    public ?string $sessionId = null;
    /** @var array<array-key, ApprovalRequest> */
    public array $pending = [];
    private ?string $turnId = null;
    private ?Usage $usage = null;
    private string $prompt;
    private bool $interrupted = false;
    /** @var array<string, string> Muse approvals may span multiple requirements. */
    private array $approvalTools = [];
    /** @var array<int, string> */
    private array $outstanding = [];
    private int $nextId = 1;
    private readonly string $sessionKey;
    /** @var array<string, int> Assistant item ID to number of text bytes delivered. */
    private array $delivered = [];

    public function __construct(
        private string $model,
        private readonly string $workspace,
        private readonly ?string $resumeId,
        private readonly bool $muse,
    ) {
        $this->sessionKey = $muse ? 'sessionId' : 'threadId';
        $this->channel = new CliChannel();
    }

    public function start(string $prompt, ?string $binary): CliProcessRequest
    {
        $this->prompt = $prompt;
        $init = ['clientInfo' => ['name' => 'php_agents', 'version' => '1.0.0']];
        if ($this->muse) {
            $this->send('initialize', $init + ['capabilities' => ['requestedCapabilities' => []]]);

            return new CliProcessRequest($binary ?? 'muse', ['serve', '--disable-request-user-input']);
        }
        $this->send('initialize', $init);

        return new CliProcessRequest($binary ?? 'codex', ['app-server', '--stdio',
            '--disable', 'apps', '--disable', 'hooks', '--disable', 'plugins', '-c', 'web_search="disabled"']);
    }

    /** @param array<string, mixed> $params */
    private function send(string $method, array $params): void
    {
        $frame = [];
        if ($method !== 'initialized') {
            $frame['id'] = $this->nextId++;
            $this->outstanding[$frame['id']] = $method;
        }
        if ($this->muse) {
            $frame['jsonrpc'] = '2.0';
            if (isset($frame['id']) && $method !== 'initialize') {
                // MSP commands require a fresh UUIDv7 for each operation.
                $r = bin2hex(random_bytes(9));
                $time = sprintf('%012x', (int) (microtime(true) * 1000));
                $params['commandId'] = sprintf('%.8s-%s-7%.3s-%x%.3s-%s', $time, substr($time, 8),
                    $r, random_int(8, 11), substr($r, 3), substr($r, 6));
            }
        }
        $this->channel->send($frame + ['method' => $method, 'params' => (object) $params]);
    }

    private function open(): void
    {
        if ($this->muse) {
            $params = ['permissionProfile' => ':ask-me'] + ($this->resumeId === null
                ? ['workspaceRoot' => $this->workspace, 'approvalMode' => 'promptUnmatched']
                : ['sessionId' => $this->resumeId, 'excludeItems' => true]);
        } else {
            $params = ['cwd' => $this->workspace, 'sandbox' => 'read-only', 'approvalPolicy' => 'on-request', 'approvalsReviewer' => 'user'];
            if ($this->resumeId !== null) {
                $params += ['threadId' => $this->resumeId, 'excludeTurns' => true];
            }
        }
        if ($this->model !== '') {
            $params[$this->muse ? 'modelId' : 'model'] = $this->model;
        }
        $this->send(($this->muse ? 'session/' : 'thread/') . ($this->resumeId === null ? 'start' : 'resume'), $params);
    }

    /** @param array<string, mixed> $result */
    private function reply(string $method, array $result): void
    {
        if ($this->interrupted && $method !== 'turn/start') {
            return;
        }
        if ($method === 'initialize') {
            $this->send('initialized', []);
            $this->open();
        } elseif (in_array($method, ['thread/start', 'thread/resume', 'session/start', 'session/resume'], true)) {
            $info = $result['session'] ?? $result['thread'] ?? [];
            $session = $info['sessionId'] ?? $info['id'] ?? null;
            if ($this->muse && (isset($info['activeTurnId']) || ($info['approvalMode']['mode'] ?? null) === 'allowAll'
                || realpath($info['workspaceRoot'] ?? '') !== $this->workspace)) {
                throw new \UnexpectedValueException('Muse session is busy or has incompatible workspace or permissions.');
            }
            if (!is_string($session) || $session === '' || ($this->resumeId !== null && $session !== $this->resumeId)) {
                throw new \UnexpectedValueException('Unexpected native session.');
            }
            $this->sessionId = $session;
            $this->model = $result['model'] ?? $info['modelId'] ?? $this->model;
            $this->send('turn/start', [$this->sessionKey => $session, 'input' => [['type' => 'text', 'text' => $this->prompt]]]);
        } elseif ($method === 'turn/start') {
            if ($this->muse && !($result['startedNewTurn'] ?? false)) {
                throw new \UnexpectedValueException('Muse did not start a new turn.');
            }
            $this->turnId = $result['turnId'] ?? $result['turn']['id'] ?? throw new \UnexpectedValueException('Missing turn ID.');
            if ($this->interrupted) {
                $this->interrupt();
            }
        }
    }

    public function interrupt(): void
    {
        $this->interrupted = true;
        if ($this->turnId !== null) {
            $this->send('turn/interrupt', [$this->sessionKey => $this->sessionId, 'turnId' => $this->turnId]);
        }
    }

    public function respond(ApprovalRequest $request, bool $allow): void
    {
        if ($this->muse) {
            foreach ($request->details['availableChoices'] as $choice) {
                if ($choice['scope'] === 'once' && $choice['decision'] === ($allow ? 'approved' : 'denied')) {
                    $this->send('approval/decide', ['sessionId' => $this->sessionId, 'approvalId' => $request->id,
                        'requirementId' => $request->details['currentRequirementId'], 'choiceId' => $choice['choiceId']]);

                    return;
                }
            }
            throw new \LogicException('Muse did not offer this one-time decision.');
        }
        $this->channel->send(['id' => $request->id, 'result' => ['decision' => $allow ? 'accept' : 'decline']]);
    }

    /** @param array<string, mixed> $frame */
    public function receive(array $frame): ?StreamEvent
    {
        $method = $frame['method'] ?? null;
        $id = $frame['id'] ?? null;
        if ($method === null) {
            $request = $this->outstanding[$id] ?? throw new \UnexpectedValueException('Unexpected CLI reply.');
            unset($this->outstanding[$id]);
            if (isset($frame['error'])) {
                throw new \RuntimeException("Native CLI rejected {$request}.");
            }
            $this->reply($request, $frame['result'] ?? []);

            return null;
        }
        $p = $frame['params'] ?? [];
        $sameSession = $this->sessionId !== null && ($p[$this->sessionKey] ?? null) === $this->sessionId;
        $current = $sameSession && $this->turnId !== null
            && ($p['turnId'] ?? $p['turn']['id'] ?? $p['item']['turnId'] ?? null) === $this->turnId;
        if ($id !== null) {
            if (!$this->muse && $current && in_array($method, ['item/commandExecution/requestApproval', 'item/fileChange/requestApproval'], true)) {
                return $this->pending[$id] = new ApprovalRequest($id, explode('/', $method)[1], $p);
            }
            $this->channel->send(['id' => $id, 'error' => ['code' => -32601, 'message' => 'Unsupported request']]);

            return null;
        }
        if (!$sameSession) {
            return null;
        }
        if ($method === 'serverRequest/resolved' || $method === 'approval/resolved') {
            $key = $p['requestId'] ?? $p['approvalId'];
            unset($this->pending[$key], $this->approvalTools[$key]);
        }
        if ($this->muse && ($method === 'approval/updated' || ($current && $method === 'approval/requested'))) {
            $key = $p['approvalId'];
            if ($method === 'approval/requested') {
                $this->approvalTools[$key] = $p['toolName'];
            } elseif (!isset($this->approvalTools[$key])) {
                return null;
            }

            return $this->pending[$key] = new ApprovalRequest($key, $this->approvalTools[$key], $p);
        }
        if ($method === 'item/delta' && isset($this->delivered[$p['itemId']]) && ($p['field'] ?? 'text') === 'text') {
            return $this->delta($p);
        }
        if (!$current) {
            return null;
        }

        return match ($method) {
            'item/agentMessage/delta' => $this->delta($p),
            'item/started', 'item/completed' => $this->item($p['item'], substr($method, 5)),
            'thread/tokenUsage/updated', 'session/tokenUsage' => $this->usage($p['usage'] ?? $p['tokenUsage']['last']),
            'turn/completed' => $this->finish($p),
            default => null,
        };
    }

    /** @param array<string, mixed> $p */
    private function delta(array $p): TextDelta
    {
        $this->delivered[$p['itemId']] = ($this->delivered[$p['itemId']] ?? 0) + strlen($p['delta']);

        return new TextDelta($p['delta']);
    }

    /** @param array<string, mixed> $item */
    private function item(array $item, string $status): ?StreamEvent
    {
        $id = $item['itemId'] ?? $item['id'];
        $kind = $item['kind'] ?? $item['type'];
        if ($kind === 'agentMessage') {
            if ($status === 'started') {
                $this->delivered[$id] = 0;
            } else {
                $tail = substr($item['text'] ?? '', $this->delivered[$id] ?? 0);
                unset($this->delivered[$id]);

                return $tail === '' ? null : new TextDelta($tail);
            }
        }
        if (in_array($kind, ['commandExecution', 'fileChange', 'mcpToolCall', 'webSearch', 'toolCall', 'userShell'], true)) {
            return new NativeToolActivity($id, $item['toolName'] ?? $kind, $status, $item);
        }

        return null;
    }

    /** @param array<string, mixed> $u */
    private function usage(array $u): null
    {
        $in = $u['inputTokens'];
        $out = $u['outputTokens'];
        $this->usage = new Usage($in, $out, $u['totalTokens'] ?? $in + $out, $u['cachedInputTokens'] ?? $u['cacheReadTokens'] ?? $u['cachedTokens'] ?? null,
            $u['cacheWriteInputTokens'] ?? $u['cacheWriteTokens'] ?? null, $u['reasoningOutputTokens'] ?? $u['reasoningTokens'] ?? null);

        return null;
    }

    /** @param array<string, mixed> $p */
    private function finish(array $p): Finish
    {
        if (isset($p['usage'])) {
            $this->usage($p['usage']);
        }
        $error = $p['error'] ?? $p['turn']['error'] ?? [];
        $kind = $error['kind'] ?? $error['codexErrorInfo'] ?? null;
        $vendor = $this->muse ? 'Muse' : 'Codex';
        if (in_array($kind, ['authRequired', 'unauthorized'], true)) {
            throw new CliAuthException($vendor);
        }
        if (isset($error['quota']) || in_array($kind, ['usageLimitExceeded', 'rateLimitExceeded'], true)) {
            $reset = $error['quota']['resetsAtMs'] ?? null;
            throw new PlanLimitException($vendor, is_int($reset) ? intdiv($reset, 1000) : null);
        }
        $status = $p['terminal'] ?? $p['turn']['status'];

        return new Finish($status === 'completed' ? ProviderFinishReason::Stop : ProviderFinishReason::Error,
            $status, $this->usage, $this->model, complete: true);
    }
}
