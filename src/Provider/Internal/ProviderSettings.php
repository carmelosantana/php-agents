<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Internal;

use CarmeloSantana\PHPAgents\Contract\UsageListener;
use CarmeloSantana\PHPAgents\Provider\RequestLimits;
use CarmeloSantana\PHPAgents\Provider\UsageReport;

/** @internal Shared by HTTP and command-line providers. */
trait ProviderSettings
{
    private ?UsageListener $usageListener = null;

    public function getModel(): string
    {
        return $this->model;
    }

    public function withModel(string $model): static
    {
        $clone = clone $this;
        $clone->model = $model;

        return $clone;
    }

    /**
     * Return a copy whose later calls use the applicable $limits. The original keeps its limits.
     */
    public function withRequestLimits(RequestLimits $limits): static
    {
        $clone = clone $this;
        $clone->requestLimits = $limits;

        return $clone;
    }

    public function requestLimits(): RequestLimits
    {
        return $this->requestLimits;
    }

    public function withUsageListener(UsageListener $listener): static
    {
        $clone = clone $this;
        $clone->usageListener = $listener;

        return $clone;
    }

    protected function reportUsage(UsageReport $report): void
    {
        try {
            $this->usageListener?->onUsage($report);
        } catch (\Throwable $e) {
            try {
                $this->logger?->warning('Usage listener failed.', ['exception_class' => $e::class]);
            } catch (\Throwable) {
                // Logging is best-effort so inference outcomes are preserved.
            }
        }
    }
}
