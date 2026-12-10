<?php

declare(strict_types=1);

namespace Bench;

/**
 * A bench fixture: recorded or synthesized HTTP exchanges with a provider, plus the expected outcome.
 *
 * The file format (php-agents-bench/1) is plain JSON so any language can replay it. See bench/README.md.
 */
final class Fixture
{
    public const string FORMAT = 'php-agents-bench/1';

    /**
     * @param list<array{request: array<string, mixed>, response: array{status: int, content_type: string, body: string}}> $exchanges
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $expected
     */
    public function __construct(
        public readonly string $name,
        public readonly string $protocol,
        public readonly array $exchanges,
        public readonly array $meta = [],
        public array $expected = [],
    ) {}

    public static function load(string $path): self
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("cannot read $path");
        }
        /** @var array<string, mixed> $d */
        $d = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (($d['format'] ?? null) !== self::FORMAT) {
            throw new \RuntimeException("$path is not a " . self::FORMAT . ' fixture');
        }

        /** @phpstan-ignore argument.type */
        return new self((string) $d['name'], (string) $d['protocol'], $d['exchanges'], $d['meta'] ?? [], $d['expected'] ?? []);
    }

    public function save(string $path): void
    {
        $json = json_encode([
            'format' => self::FORMAT,
            'name' => $this->name,
            'protocol' => $this->protocol,
            'meta' => $this->meta,
            'exchanges' => $this->exchanges,
            'expected' => $this->expected,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        file_put_contents($path, $json . "\n");
    }

    /** Total response bytes, for throughput figures. */
    public function responseBytes(): int
    {
        return array_sum(array_map(static fn(array $e): int => strlen($e['response']['body']), $this->exchanges));
    }
}
