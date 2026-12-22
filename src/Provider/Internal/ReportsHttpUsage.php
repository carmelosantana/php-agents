<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider\Internal;

use CarmeloSantana\PHPAgents\Enum\ProviderFinishReason;
use CarmeloSantana\PHPAgents\Provider\AnthropicProvider;
use CarmeloSantana\PHPAgents\Provider\LlamaServerProvider;
use CarmeloSantana\PHPAgents\Provider\OllamaProvider;
use CarmeloSantana\PHPAgents\Provider\Usage;
use CarmeloSantana\PHPAgents\Provider\UsageReport;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** @internal */
trait ReportsHttpUsage
{
    private function reportHttpUsage(
        string $operation,
        int $start,
        ?ResponseInterface $response,
        mixed $responseId,
        mixed $model,
        ?Usage $usage,
        ProviderFinishReason $reason,
        ?bool $complete,
    ): void {
        $durationMs = $this->elapsedMs($start);
        $requested = $this->getModel();
        $failed = self::finishedFailed($reason);
        $hasModel = is_string($model) && ($model !== '' || $this instanceof AnthropicProvider);
        $this->reportUsage(new UsageReport(
            operation: $operation,
            provider: (new \ReflectionClass($this))->getShortName(),
            requestedModel: $requested,
            model: !$failed && $hasModel ? $model : $requested,
            usage: $usage,
            requestId: $this->receivedRequestId($response),
            responseId: is_string($responseId) ? $responseId : null,
            finishReason: $reason,
            durationMs: $durationMs,
            failed: $failed,
            complete: $complete,
        ));
    }

    private function receivedRequestId(?ResponseInterface $response): ?string
    {
        if (!$response || $this instanceof OllamaProvider || $this instanceof LlamaServerProvider) {
            return null;
        }

        // Read received headers without advancing the response or masking inference errors.
        try {
            $headers = $response->getInfo('response_headers');
        } catch (\Throwable) {
            return null;
        }

        $prefix = $this instanceof AnthropicProvider ? 'request-id:' : 'x-request-id:';
        foreach (is_array($headers) ? array_reverse($headers) : [] as $header) {
            if (is_string($header) && stripos($header, $prefix) === 0) {
                return trim(substr($header, strlen($prefix)));
            }
        }

        return null;
    }
}
