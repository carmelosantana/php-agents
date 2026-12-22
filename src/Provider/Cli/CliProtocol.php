<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Cli;

use CarmeloSantana\PHPAgents\Contract\MessageInterface;
use CarmeloSantana\PHPAgents\Enum\Role;

/** @internal */
final class CliProtocol
{
    /** @param array<string, mixed> $carry
     * @return iterable<array<array-key, mixed>>
     */
    public static function events(CliProcessChunk $chunk, array &$carry): iterable
    {
        $lines = explode("\n", (string) ($carry['buffer'] ?? '') . $chunk->content);
        $carry['buffer'] = $chunk->isLast ? '' : array_pop($lines);
        foreach ($lines as $line) {
            $event = json_decode($line, true);
            if (is_array($event)) {
                yield $event;
            }
        }
    }

    /**
     * @param MessageInterface[] $messages
     * @param-out string $system
     */
    public static function prompt(array $messages, ?string &$system = null): string
    {
        $separate = $system !== null;
        $system = '';
        $transcript = [];

        foreach ($messages as $message) {
            $text = self::stringifyContent($message->content());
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

        if (!$separate && $system !== '') {
            array_unshift($transcript, $system);
        }

        return implode("\n\n", $transcript);
    }

    /** @param string|array<array<string, mixed>> $content */
    public static function stringifyContent(string|array $content): string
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
}
