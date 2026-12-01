<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Exception;

final class PlanLimitException extends \RuntimeException
{
    public function __construct(
        private readonly string $vendor,
        private readonly ?int $resetsAt = null,
    ) {
        parent::__construct("{$vendor} plan limit reached");
    }

    public function vendor(): string
    {
        return $this->vendor;
    }

    public function resetsAt(): ?int
    {
        return $this->resetsAt;
    }
}
