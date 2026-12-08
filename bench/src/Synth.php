<?php

declare(strict_types=1);

namespace Bench;

/**
 * The synthetic responder: writes one assistant turn as a provider's SSE body, in each wire format.
 *
 * It produces what recordings can't: any size, Gemini, and vendor behaviour a local server lacks (tool arguments
 * streamed in fragments, as OpenAI and Anthropic send them). Output is deterministic for a given spec and seed, and
 * is saved into fixtures, so replay never runs this code: a port only needs the fixture files.
 *
 * A spec: ['reasoning' => string, 'text' => string, 'tool_calls' => list<['id', 'name', 'args' => array]>,
 *          'usage' => ['prompt' => int, 'completion' => int], 'model' => string]
 */
final class Synth
{
    private const int T0 = 1767225600;

    /** @param array<string, mixed> $spec */
    public static function body(string $protocol, array $spec, int $seed): string
    {
        $rng = new Rng($seed);

        return match ($protocol) {
            'openai-chat' => self::openaiChat($spec, $rng),
            'openai-responses' => self::responses($spec, $rng),
            'anthropic' => self::anthropic($spec, $rng),
            'gemini' => self::gemini($spec, $rng),
            default => throw new \InvalidArgumentException($protocol),
        };
    }

    /**
     * Token-sized pieces (a word and its trailing space), as models stream them.
     *
     * @return list<string>
     */
    public static function tokens(string $text): array
    {
        if ($text === '') {
            return [];
        }

        return preg_split('/(?<=\s)(?=\S)/u', $text) ?: [$text];
    }

    /** @return list<string> arguments JSON cut into 4–24 byte fragments */
    private static function fragments(string $json, Rng $rng): array
    {
        $out = [];
        for ($i = 0, $n = strlen($json); $i < $n;) {
            $len = $rng->between(4, 24);
            $out[] = substr($json, $i, $len);
            $i += $len;
        }

        return $out;
    }

    /** @param array<string, mixed> $d */
    private static function sse(array $d, ?string $event = null): string
    {
        return ($event !== null ? "event: $event\n" : '') . 'data: ' . json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n\n";
    }

    /** @param array<string, mixed> $s */
    private static function openaiChat(array $s, Rng $rng): string
    {
        $base = ['id' => 'chatcmpl-synth', 'object' => 'chat.completion.chunk', 'created' => self::T0, 'model' => $s['model']];
        $chunk = static fn(array $delta, ?string $finish = null): string => self::sse($base + ['choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]]);
        $out = $chunk(['role' => 'assistant', 'content' => '']);
        foreach (self::tokens($s['reasoning']) as $t) {
            $out .= $chunk(['reasoning' => $t]);
        }
        foreach (self::tokens($s['text']) as $t) {
            $out .= $chunk(['content' => $t]);
        }
        foreach ($s['tool_calls'] as $i => $c) {
            $out .= $chunk(['tool_calls' => [['index' => $i, 'id' => $c['id'], 'type' => 'function', 'function' => ['name' => $c['name'], 'arguments' => '']]]]);
            foreach (self::fragments(json_encode($c['args'], JSON_THROW_ON_ERROR), $rng) as $f) {
                $out .= $chunk(['tool_calls' => [['index' => $i, 'function' => ['arguments' => $f]]]]);
            }
        }
        $out .= $chunk([], $s['tool_calls'] ? 'tool_calls' : 'stop');
        $u = $s['usage'];
        $out .= self::sse($base + ['choices' => [], 'usage' => ['prompt_tokens' => $u['prompt'], 'completion_tokens' => $u['completion'], 'total_tokens' => $u['prompt'] + $u['completion']]]);

        return $out . "data: [DONE]\n\n";
    }

    /** @param array<string, mixed> $s */
    private static function responses(array $s, Rng $rng): string
    {
        $resp = ['id' => 'resp_synth', 'object' => 'response', 'created_at' => self::T0, 'model' => $s['model'], 'status' => 'in_progress', 'output' => []];
        $seq = 0;
        $ev = static function (string $type, array $d) use (&$seq): string {
            return self::sse(['type' => $type, 'sequence_number' => $seq++] + $d, $type);
        };
        $out = $ev('response.created', ['response' => $resp]);
        $idx = 0;
        if ($s['reasoning'] !== '') {
            $out .= $ev('response.output_item.added', ['output_index' => $idx, 'item' => ['id' => 'rs_synth', 'type' => 'reasoning', 'summary' => []]]);
            foreach (self::tokens($s['reasoning']) as $t) {
                $out .= $ev('response.reasoning_summary_text.delta', ['item_id' => 'rs_synth', 'output_index' => $idx, 'summary_index' => 0, 'delta' => $t]);
            }
            $out .= $ev('response.output_item.done', ['output_index' => $idx, 'item' => ['id' => 'rs_synth', 'type' => 'reasoning', 'summary' => [['type' => 'summary_text', 'text' => $s['reasoning']]]]]);
            $idx++;
        }
        if ($s['text'] !== '') {
            $out .= $ev('response.output_item.added', ['output_index' => $idx, 'item' => ['id' => 'msg_synth', 'type' => 'message', 'role' => 'assistant', 'content' => []]]);
            foreach (self::tokens($s['text']) as $t) {
                $out .= $ev('response.output_text.delta', ['item_id' => 'msg_synth', 'output_index' => $idx, 'content_index' => 0, 'delta' => $t]);
            }
            $out .= $ev('response.output_item.done', ['output_index' => $idx, 'item' => ['id' => 'msg_synth', 'type' => 'message', 'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => $s['text'], 'annotations' => []]]]]);
            $idx++;
        }
        foreach ($s['tool_calls'] as $c) {
            $args = json_encode($c['args'], JSON_THROW_ON_ERROR);
            $out .= $ev('response.output_item.added', ['output_index' => $idx, 'item' => ['id' => "fc_{$c['id']}", 'type' => 'function_call', 'call_id' => $c['id'], 'name' => $c['name'], 'arguments' => '']]);
            foreach (self::fragments($args, $rng) as $f) {
                $out .= $ev('response.function_call_arguments.delta', ['item_id' => "fc_{$c['id']}", 'output_index' => $idx, 'delta' => $f]);
            }
            $out .= $ev('response.function_call_arguments.done', ['item_id' => "fc_{$c['id']}", 'output_index' => $idx, 'arguments' => $args]);
            $out .= $ev('response.output_item.done', ['output_index' => $idx, 'item' => ['id' => "fc_{$c['id']}", 'type' => 'function_call', 'call_id' => $c['id'], 'name' => $c['name'], 'arguments' => $args]]);
            $idx++;
        }
        $u = $s['usage'];

        return $out . $ev('response.completed', ['response' => ['status' => 'completed',
            'usage' => ['input_tokens' => $u['prompt'], 'output_tokens' => $u['completion'], 'total_tokens' => $u['prompt'] + $u['completion']]] + $resp]);
    }

    /** @param array<string, mixed> $s */
    private static function anthropic(array $s, Rng $rng): string
    {
        $u = $s['usage'];
        $out = self::sse(['type' => 'message_start', 'message' => ['id' => 'msg_synth', 'type' => 'message', 'role' => 'assistant', 'model' => $s['model'],
            'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => $u['prompt'], 'output_tokens' => 1]]], 'message_start');
        $i = 0;
        $block = static function (array $start, string $deltaType, string $key, array $pieces) use (&$i): string {
            $o = self::sse(['type' => 'content_block_start', 'index' => $i, 'content_block' => $start], 'content_block_start');
            foreach ($pieces as $p) {
                $o .= self::sse(['type' => 'content_block_delta', 'index' => $i, 'delta' => ['type' => $deltaType, $key => $p]], 'content_block_delta');
            }
            $o .= self::sse(['type' => 'content_block_stop', 'index' => $i], 'content_block_stop');
            $i++;

            return $o;
        };
        if ($s['reasoning'] !== '') {
            $out .= $block(['type' => 'thinking', 'thinking' => ''], 'thinking_delta', 'thinking', self::tokens($s['reasoning']));
        }
        if ($s['text'] !== '') {
            $out .= $block(['type' => 'text', 'text' => ''], 'text_delta', 'text', self::tokens($s['text']));
        }
        foreach ($s['tool_calls'] as $c) {
            $out .= $block(['type' => 'tool_use', 'id' => $c['id'], 'name' => $c['name'], 'input' => new \stdClass()], 'input_json_delta', 'partial_json',
                self::fragments(json_encode($c['args'], JSON_THROW_ON_ERROR), $rng));
        }
        $out .= self::sse(['type' => 'message_delta', 'delta' => ['stop_reason' => $s['tool_calls'] ? 'tool_use' : 'end_turn', 'stop_sequence' => null],
            'usage' => ['output_tokens' => $u['completion']]], 'message_delta');

        return $out . self::sse(['type' => 'message_stop'], 'message_stop');
    }

    /** @param array<string, mixed> $s */
    private static function gemini(array $s, Rng $rng): string
    {
        $out = '';
        $part = static fn(array $parts): string => self::sse(['candidates' => [['content' => ['role' => 'model', 'parts' => $parts], 'index' => 0]], 'modelVersion' => $s['model']]);
        // Gemini sends a few tokens per event.
        foreach (['reasoning' => true, 'text' => false] as $key => $thought) {
            $tokens = self::tokens($s[$key]);
            for ($k = 0, $n = count($tokens); $k < $n;) {
                $take = $rng->between(2, 6);
                $p = ['text' => implode('', array_slice($tokens, $k, $take))];
                $out .= $part([$thought ? $p + ['thought' => true] : $p]);
                $k += $take;
            }
        }
        if ($s['tool_calls']) {
            $out .= $part(array_map(static fn(array $c): array => ['functionCall' => ['name' => $c['name'], 'args' => $c['args']]], $s['tool_calls']));
        }
        $u = $s['usage'];

        return $out . self::sse(['candidates' => [['content' => ['role' => 'model', 'parts' => []], 'finishReason' => 'STOP', 'index' => 0]],
            'usageMetadata' => ['promptTokenCount' => $u['prompt'], 'candidatesTokenCount' => $u['completion'], 'totalTokenCount' => $u['prompt'] + $u['completion']],
            'modelVersion' => $s['model']]);
    }
}
