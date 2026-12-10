<?php

declare(strict_types=1);

namespace Bench;

use CarmeloSantana\PHPAgents\Tool\Parameter\NumberParameter;
use CarmeloSantana\PHPAgents\Tool\Parameter\StringParameter;
use CarmeloSantana\PHPAgents\Tool\Tool;
use CarmeloSantana\PHPAgents\Tool\ToolResult;

/** Deterministic tools: the same arguments give the same result in every run and every language. */
final class Tools
{
    /** @return list<Tool> */
    public static function agentTools(): array
    {
        return [
            new Tool('add', 'Add two numbers and return the sum.', [
                new NumberParameter('a', 'First number', required: true),
                new NumberParameter('b', 'Second number', required: true),
            ], static fn(array $x): ToolResult => ToolResult::success(self::num($x['a']) + self::num($x['b']) . '')),
            new Tool('get_weather', 'Current weather for a city, as JSON.', [
                new StringParameter('city', 'City name', required: true),
            ], static fn(array $x): ToolResult => ToolResult::success(self::weather((string) $x['city']))),
            new Tool('search_docs', 'Search the documentation and return matching passages.', [
                new StringParameter('query', 'Search query', required: true),
                new NumberParameter('limit', 'Maximum passages', required: false),
            ], static fn(array $x): ToolResult => ToolResult::success(self::passages((string) $x['query'], (int) ($x['limit'] ?? 3)))),
        ];
    }

    /**
     * $n tools with the same shape, for dispatch: lookup by name among many.
     *
     * @return array<string, Tool>
     */
    public static function noopTools(int $n): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $name = sprintf('tool_%03d', $i);
            $out[$name] = new Tool($name, "No-op tool $i.", [
                new StringParameter('id', 'Record id', required: true),
                new NumberParameter('count', 'How many', required: false),
                new StringParameter('note', 'Free text', required: false),
            ], static fn(array $x): ToolResult => ToolResult::success('ok'));
        }

        return $out;
    }

    public static function weather(string $city): string
    {
        $h = crc32(strtolower($city));

        return json_encode(['city' => $city, 'temp_c' => $h % 35, 'condition' => ['sunny', 'cloudy', 'rain', 'snow'][$h % 4]], JSON_THROW_ON_ERROR);
    }

    public static function passages(string $query, int $limit): string
    {
        $out = [];
        for ($i = 1; $i <= max(1, min($limit, 10)); $i++) {
            $out[] = sprintf('[%d] %s: %s', $i, $query, str_repeat('Passage text about the topic. ', 8));
        }

        return implode("\n", $out);
    }

    private static function num(mixed $v): float|int
    {
        return is_int($v) || is_float($v) ? $v : (float) $v;
    }
}
