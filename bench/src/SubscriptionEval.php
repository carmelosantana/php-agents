<?php

declare(strict_types=1);

namespace Bench;

use CarmeloSantana\PHPAgents\Contract\ProviderInterface;
use CarmeloSantana\PHPAgents\Contract\UsageListener;
use CarmeloSantana\PHPAgents\Contract\UsageReporting;
use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Message\AssistantMessage;
use CarmeloSantana\PHPAgents\Message\ToolResultMessage;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\Cli\NativeTurn;
use CarmeloSantana\PHPAgents\Provider\Stream\ApprovalRequest;
use CarmeloSantana\PHPAgents\Provider\Stream\Finish;
use CarmeloSantana\PHPAgents\Provider\Stream\NativeToolActivity;
use CarmeloSantana\PHPAgents\Provider\Stream\TextDelta;
use CarmeloSantana\PHPAgents\Provider\StructuredOutput;
use CarmeloSantana\PHPAgents\Provider\UsageReport;
use CarmeloSantana\PHPAgents\Tool\Parameter\StringParameter;
use CarmeloSantana\PHPAgents\Tool\Tool;
use CarmeloSantana\PHPAgents\Tool\ToolResult;

final class SubscriptionEval
{
    public static function score(array $samples, int $budgetMs = 0): array
    {
        $statuses = array_count_values(array_column($samples, 'status'));
        $times = array_column($samples, 'ms');
        sort($times);
        $p95 = $times[(int) ceil(count($times) * .95) - 1];
        $correct = $statuses['pass'] ?? 0;

        return [
            'available' => count($samples) - ($statuses['error'] ?? 0),
            'correct' => $correct,
            'p95_ms' => $p95,
            'pass' => $correct * 2 > count($samples) && (!$budgetMs || $p95 <= $budgetMs),
        ];
    }

    public static function resume(string $route, ?string $binary = null): array
    {
        $workspace = sys_get_temp_dir() . '/agents-eval-' . bin2hex(random_bytes(10));
        $marker = strtoupper(bin2hex(random_bytes(6)));
        $prompts = [
            "Remember the code $marker for the next turn. Reply only OK. Do not use tools.",
            'Repeat only the code from my previous message. Do not use tools.',
        ];
        $start = hrtime(true);
        $elapsed = static fn () => (int) ((hrtime(true) - $start) / 1e6);
        $first = $error = $id = null;
        $requests = [];
        $status = 'wrong';
        if (!mkdir($workspace, 0700)) {
            throw new \RuntimeException('Cannot create eval directory.');
        }
        try {
            foreach ($prompts as $index => $prompt) {
                $turn = new NativeTurn($route, $workspace, $id, binary: $binary);
                $text = '';
                $finish = null;
                foreach ($turn->stream($prompt) as $event) {
                    if ($event instanceof TextDelta) {
                        $first ??= $elapsed();
                        $text .= $event->delta;
                    } elseif ($event instanceof ApprovalRequest || $event instanceof NativeToolActivity) {
                        $turn->interrupt();
                    } elseif ($event instanceof Finish) {
                        $finish = $event;
                    }
                }
                $requests[] = ['model' => $finish->model, 'tokens' => $finish->usage?->totalTokens,
                    'finish' => $finish->reason->value, 'complete' => $finish->complete];
                if (!$finish->complete || $finish->reason !== ProviderFinishReason::Stop || !$turn->sessionId
                    || ($id !== null && $turn->sessionId !== $id) || trim($text) !== ($index ? $marker : 'OK')) {
                    break;
                }
                $id = $turn->sessionId;
                if ($index === 1) {
                    $status = 'pass';
                }
            }
        } catch (\Throwable $e) {
            $error = $e::class;
            $status = 'error';
        } finally {
            @rmdir($workspace);
        }

        return ['status' => $status, 'ms' => $elapsed(), 'first_ms' => $first, 'error' => $error, 'requests' => $requests];
    }

    public static function sample(ProviderInterface $provider, string $case): array
    {
        $listener = new class implements UsageListener {
            public array $requests = [];

            public function onUsage(UsageReport $report): void
            {
                $this->requests[] = [
                    'model' => $report->model,
                    'tokens' => $report->usage?->totalTokens,
                    'finish' => $report->finishReason->value,
                    'complete' => $report->complete,
                ];
            }
        };
        if ($provider instanceof UsageReporting) {
            $provider = $provider->withUsageListener($listener);
        }
        $start = hrtime(true);
        $elapsed = static fn () => (int) ((hrtime(true) - $start) / 1e6);
        $first = $error = null;
        try {
            $messages = [new UserMessage('Return only the sum of 18 and 24 as digits.')];
            switch ($case) {
                case 'chat':
                    $reply = $provider->chat($messages);
                    $ok = trim($reply->content) === '42' && $reply->finishReason === ProviderFinishReason::Stop;
                    break;
                case 'stream':
                    $text = '';
                    $finish = null;
                    foreach ($provider->streamEvents($messages) as $event) {
                        if ($event instanceof TextDelta) {
                            $first ??= $elapsed();
                            $text .= $event->delta;
                        } elseif ($event instanceof Finish) {
                            $finish = $event;
                        }
                    }
                    $ok = trim($text) === '42' && $finish?->complete === true && $finish->reason === ProviderFinishReason::Stop;
                    break;
                case 'schema':
                    $result = StructuredOutput::extract($provider, [new UserMessage('Return JSON with sum equal to 18 plus 24.')], [
                        'type' => 'object', 'properties' => ['sum' => ['type' => 'integer']],
                        'required' => ['sum'], 'additionalProperties' => false,
                    ]);
                    $ok = $result === ['sum' => 42];
                    break;
                case 'tool':
                    $messages = [new UserMessage('Use lookup for code X7 exactly once. Return only the value it gives you.')];
                    $tool = new Tool('lookup', 'Find the value of a code.', [new StringParameter('code', 'Code')],
                        static fn () => ToolResult::success('LIME92'));
                    $reply = $provider->chat($messages, [$tool]);
                    $call = $reply->toolCalls[0] ?? null;
                    $ok = $reply->finishReason === ProviderFinishReason::ToolUse && count($reply->toolCalls) === 1
                        && $call->name === 'lookup' && $call->arguments === ['code' => 'X7'];
                    if ($ok) {
                        $messages[] = new AssistantMessage($reply->content, [$call]);
                        $messages[] = new ToolResultMessage($tool->execute($call->arguments)->withCallId($call->id));
                        $reply = $provider->chat($messages, [$tool]);
                        $ok = $reply->finishReason === ProviderFinishReason::Stop && trim($reply->content) === 'LIME92';
                    }
                    break;
                default:
                    throw new \InvalidArgumentException('Unknown eval case.');
            }
            $status = $ok ? 'pass' : 'wrong';
        } catch (\Throwable $e) {
            $error = $e::class;
            $status = 'error';
        }

        return ['status' => $status, 'ms' => $elapsed(), 'first_ms' => $first, 'error' => $error, 'requests' => $listener->requests];
    }
}
