<?php

declare(strict_types=1);

namespace Bench;

use CarmeloSantana\PHPAgents\Contract\MessageInterface;
use CarmeloSantana\PHPAgents\Message\AssistantMessage;
use CarmeloSantana\PHPAgents\Message\SystemMessage;
use CarmeloSantana\PHPAgents\Message\ToolResultMessage;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Tool\ToolCall;
use CarmeloSantana\PHPAgents\Tool\ToolResult;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The conversation fixtures as library messages, and a provider that answers chat() with a fixed tiny reply. */
final class Conversations
{
    /** Smallest valid non-streamed reply per protocol: request building dominates what chat() costs. */
    public const array CANNED = [
        'openai-chat' => '{"id":"c","object":"chat.completion","created":0,"model":"synth-1","choices":[{"index":0,"message":{"role":"assistant","content":"ok"},"finish_reason":"stop"}],"usage":{"prompt_tokens":1,"completion_tokens":1,"total_tokens":2}}',
        'openai-responses' => '{"id":"r","object":"response","status":"completed","model":"synth-1","output":[{"type":"message","id":"m","role":"assistant","content":[{"type":"output_text","text":"ok","annotations":[]}]}],"usage":{"input_tokens":1,"output_tokens":1,"total_tokens":2}}',
        'anthropic' => '{"id":"m","type":"message","role":"assistant","model":"synth-1","content":[{"type":"text","text":"ok"}],"stop_reason":"end_turn","usage":{"input_tokens":1,"output_tokens":1}}',
        'gemini' => '{"candidates":[{"content":{"role":"model","parts":[{"text":"ok"}]},"finishReason":"STOP"}],"usageMetadata":{"promptTokenCount":1,"candidatesTokenCount":1,"totalTokenCount":2}}',
    ];

    /** @return array<string, list<array<string, mixed>>> */
    public static function load(string $file): array
    {
        /** @var array{conversations: array<string, list<array<string, mixed>>>} $d */
        $d = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

        return $d['conversations'];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<MessageInterface>
     */
    public static function messages(array $rows): array
    {
        return array_map(static fn(array $m): MessageInterface => match ($m['role']) {
            'system' => new SystemMessage((string) $m['content']),
            'user' => new UserMessage((string) $m['content']),
            'assistant' => new AssistantMessage((string) $m['content'], array_map(
                static fn(array $c): ToolCall => new ToolCall((string) $c['id'], (string) $c['name'], (array) $c['arguments']),
                $m['tool_calls'] ?? [],
            )),
            'tool' => new ToolResultMessage(ToolResult::success((string) $m['content'])->withCallId((string) $m['tool_call_id'])),
            default => throw new \InvalidArgumentException((string) $m['role']),
        }, $rows);
    }

    /**
     * A MockHttpClient that answers every request with the protocol's canned reply and keeps the last request body.
     *
     * @param array{body: string} $last
     */
    public static function client(string $protocol, array &$last): MockHttpClient
    {
        return new MockHttpClient(static function (string $m, string $u, array $o) use ($protocol, &$last): MockResponse {
            $last['body'] = (string) ($o['body'] ?? '');

            return new MockResponse(self::CANNED[$protocol], ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
        });
    }
}
