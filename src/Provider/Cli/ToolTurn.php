<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Cli;

use CarmeloSantana\PHPAgents\Contract\ToolInterface;
use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\RequestLimits;
use CarmeloSantana\PHPAgents\Provider\Response;
use CarmeloSantana\PHPAgents\Provider\Stream\ToolArguments;
use CarmeloSantana\PHPAgents\Tool\ToolCall;

/** @internal One schema-constrained decision per PHP agent iteration. */
final readonly class ToolTurn
{
    /** @param ToolInterface[] $tools */
    public function __construct(private array $tools) {}

    public function prompt(): UserMessage
    {
        $definitions = array_map(static fn (ToolInterface $tool) => $tool->toFunctionSchema()['function'], $this->tools);

        return new UserMessage('Select one PHP tool by name and encode its arguments as a JSON object string. '
            . 'The host runs the tool. When you have the result or need no tool, set tool to "", arguments to "{}", '
            . 'and put your final response in answer. Available tools: ' . json_encode(array_values($definitions), JSON_THROW_ON_ERROR));
    }

    public function schema(): string
    {
        return '{"type":"object","properties":{"tool":{"type":"string"},"arguments":{"type":"string"},"answer":{"type":"string"}},'
            . '"required":["tool","arguments","answer"],"additionalProperties":false}';
    }

    public function decode(Response $response, RequestLimits $limits): Response
    {
        $data = json_decode($response->content, true);
        $name = $data['tool'] ?? null;
        $args = $data['arguments'] ?? null;
        $answer = $data['answer'] ?? null;
        $reason = ProviderFinishReason::Error;
        $calls = [];
        if ($response->finishReason === ProviderFinishReason::Stop && is_string($answer) && is_string($args)) {
            if ($name === '') {
                $reason = ProviderFinishReason::Stop;
            } elseif (is_string($name) && array_any($this->tools, static fn ($tool) => $tool->name() === $name)
                && ($arguments = ToolArguments::decode($args, $limits)) !== null) {
                $calls[] = new ToolCall('cli_' . bin2hex(random_bytes(12)), $name, $arguments);
                $reason = ProviderFinishReason::ToolUse;
            }
        }

        return new Response($reason === ProviderFinishReason::Stop ? $answer : '', $reason, $calls, $response->model, $response->usage);
    }
}
