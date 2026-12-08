<?php

declare(strict_types=1);

namespace Bench;

use CarmeloSantana\PHPAgents\Agent\Output;
use CarmeloSantana\PHPAgents\Provider\Stream\Finish;
use CarmeloSantana\PHPAgents\Provider\Stream\ReasoningDelta;
use CarmeloSantana\PHPAgents\Provider\Stream\TextDelta;
use CarmeloSantana\PHPAgents\Provider\Stream\Tick;
use CarmeloSantana\PHPAgents\Provider\Stream\ToolInputDelta;
use CarmeloSantana\PHPAgents\Provider\Stream\ToolInputEnd;
use CarmeloSantana\PHPAgents\Provider\Stream\ToolInputStart;

/**
 * Reduces what the library produced to a language-neutral outcome: the parity golden a port must match.
 */
final class Golden
{
    /**
     * @param iterable<mixed> $events streamEvents() output
     * @return array<string, mixed>
     */
    public static function stream(iterable $events): array
    {
        $g = ['text' => '', 'reasoning' => '', 'text_deltas' => 0, 'reasoning_deltas' => 0, 'tool_input_deltas' => 0,
            'tool_calls' => [], 'finish' => null, 'raw_finish' => null, 'usage' => null];
        foreach ($events as $e) {
            match (true) {
                $e instanceof TextDelta => [$g['text'] .= $e->delta, $g['text_deltas']++],
                $e instanceof ReasoningDelta => [$g['reasoning'] .= $e->delta, $g['reasoning_deltas']++],
                $e instanceof ToolInputDelta => $g['tool_input_deltas']++,
                $e instanceof ToolInputEnd => $g['tool_calls'][] = ['id' => $e->id, 'name' => $e->name, 'arguments' => $e->arguments],
                $e instanceof Finish => [$g['finish'] = $e->reason->value, $g['raw_finish'] = $e->rawReason,
                    $g['usage'] = $e->usage === null ? null : ['prompt' => $e->usage->promptTokens, 'completion' => $e->usage->completionTokens,
                        'total' => $e->usage->totalTokens, 'reasoning' => $e->usage->reasoningTokens]],
                $e instanceof ToolInputStart, $e instanceof Tick => null,
                default => null,
            };
        }
        $g['text_sha256'] = hash('sha256', $g['text']);

        return $g;
    }

    /**
     * @param list<array{method: string, path: string, body: mixed}> $requests
     * @return array<string, mixed>
     */
    public static function agent(Output $out, array $requests): array
    {
        return [
            'content' => $out->content,
            'iterations' => $out->iterations,
            'finish' => $out->finishReason->value,
            'tool_results' => array_map(static fn($r): string => hash('sha256', $r->content), $out->toolResults),
            'requests' => count($requests),
            // What the agent sent each turn: the message-serialisation golden.
            'request_bodies_sha256' => array_map(static fn(array $r): string => hash('sha256', json_encode($r['body'], JSON_THROW_ON_ERROR)), $requests),
        ];
    }
}
