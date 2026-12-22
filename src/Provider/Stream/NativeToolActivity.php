<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Stream;

/** Informational only. The vendor owns execution and sends the result to the model. */
final readonly class NativeToolActivity implements StreamEvent
{
    /** @param array<string, mixed> $details */
    public function __construct(
        public string $id,
        public string $tool,
        public string $status,
        public array $details,
    ) {}
}
