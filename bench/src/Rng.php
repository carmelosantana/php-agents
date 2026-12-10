<?php

declare(strict_types=1);

namespace Bench;

/** xorshift32: a tiny generator any language can reproduce bit for bit (the fixtures record the seeds). */
final class Rng
{
    private int $x;

    public function __construct(int $seed)
    {
        $this->x = ($seed & 0xFFFFFFFF) ?: 1;
    }

    public function next(): int
    {
        $x = $this->x;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;

        return $this->x = $x;
    }

    public function between(int $min, int $max): int
    {
        return $min + ($this->next() % ($max - $min + 1));
    }
}
