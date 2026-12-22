<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Stream;

/** A vendor's pending permission request. Only the issuing turn can answer it. */
final readonly class ApprovalRequest implements StreamEvent
{
    /** @param array<string, mixed> $details Vendor parameters for display and policy checks */
    public function __construct(
        public string|int $id,
        public string $tool,
        public array $details,
    ) {}
}
