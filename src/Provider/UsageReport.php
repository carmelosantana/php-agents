<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider;

use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;

/** Usage and request metadata for a single inference request. */
final readonly class UsageReport
{
    /** @internal Carries the public operation to the request site. */
    public const string OPERATION_OPTION = '__php_agents_usage_operation';

    /**
     * @param ?bool $complete true: the provider's end marker was read.
     *                       false: the stream ended before it, through EOF, a throw, or the consumer abandoning the generator.
     *                       null: the source can't tell.
     */
    public function __construct(
        public string $operation,
        public string $provider,
        public string $requestedModel,
        public string $model,
        public ?Usage $usage,
        public ?string $requestId,
        public ?string $responseId,
        public ProviderFinishReason $finishReason,
        public int $durationMs,
        public bool $failed,
        public ?bool $complete = null,
    ) {}
}
