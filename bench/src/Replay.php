<?php

declare(strict_types=1);

namespace Bench;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Plays a fixture's responses back, in order, through symfony's MockHttpClient (already a dependency).
 *
 * Each body is cut into chunks of seeded pseudo-random sizes, so stream parsers see the same chunk
 * boundaries on every run and in every language: a xorshift32 generator seeded per exchange.
 * The request bodies the code under test sends are kept in $requests for parity checks.
 */
final class Replay
{
    /** @var list<array{method: string, path: string, body: mixed}> */
    public array $requests = [];

    private int $next = 0;

    /** @var array<int, list<string>> chunks per exchange, cut once */
    private array $chunks = [];

    public function __construct(
        private readonly Fixture $fixture,
        private readonly int $chunkMin = 64,
        private readonly int $chunkMax = 512,
        private readonly int $seed = 1,
    ) {}

    public function client(): MockHttpClient
    {
        $this->next = 0;
        $this->requests = [];

        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $ex = $this->fixture->exchanges[$this->next] ?? throw new \RuntimeException(
                sprintf('fixture %s has no exchange #%d', $this->fixture->name, $this->next),
            );
            $body = $options['body'] ?? '';
            $this->requests[] = [
                'method' => $method,
                'path' => (string) parse_url($url, PHP_URL_PATH) . (($q = parse_url($url, PHP_URL_QUERY)) ? "?$q" : ''),
                'body' => is_string($body) && $body !== '' ? json_decode($body, true) : null,
            ];
            $chunks = $this->chunks[$this->next] ??= self::chunks($ex['response']['body'], $this->chunkMin, $this->chunkMax, $this->seed + $this->next);
            $this->next++;

            return new MockResponse($chunks, [
                'http_code' => $ex['response']['status'],
                'response_headers' => ['content-type' => $ex['response']['content_type']],
            ]);
        });
    }

    /**
     * Split $body into chunks between $min and $max bytes, sizes from xorshift32($seed).
     *
     * @return list<string>
     */
    public static function chunks(string $body, int $min, int $max, int $seed): array
    {
        $out = [];
        $rng = new Rng($seed);
        $len = strlen($body);
        for ($i = 0; $i < $len;) {
            $n = $rng->between($min, $max);
            $out[] = substr($body, $i, $n);
            $i += $n;
        }

        return $out;
    }
}
