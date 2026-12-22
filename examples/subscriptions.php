<?php

declare(strict_types=1);

use CarmeloSantana\PHPAgents\Exception\CliAuthException;
use CarmeloSantana\PHPAgents\Exception\PlanLimitException;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\ProviderFactory;
use CarmeloSantana\PHPAgents\Provider\Stream\Finish;
use CarmeloSantana\PHPAgents\Provider\Stream\TextDelta;
use CarmeloSantana\PHPAgents\Provider\StructuredOutput;

use function PHPAgentsExamples\sanitizeTerminal;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/helpers.php';

if (!isset($argv[1]) || !in_array($argv[2] ?? '', ['stream', 'schema', 'models'], true)) {
    fwrite(STDERR, "Usage: php examples/subscriptions.php provider/model stream|schema|models\n");
    exit(2);
}

$provider = ProviderFactory::fromModelString($argv[1]);
try {
    if ($argv[2] === 'models') {
        foreach ($provider->models() as $model) {
            echo sanitizeTerminal($model->id), "\n";
        }
    } elseif ($argv[2] === 'schema') {
        $result = StructuredOutput::extract($provider, [new UserMessage('Return the capital of Japan as city.')], [
            'type' => 'object', 'properties' => ['city' => ['type' => 'string']],
            'required' => ['city'], 'additionalProperties' => false,
        ]);
        if (!is_string($result['city'] ?? null) || count($result) !== 1) {
            throw new RuntimeException('Unexpected shape');
        }
        echo sanitizeTerminal($result['city']), "\n";
    } else {
        foreach ($provider->streamEvents([new UserMessage('Explain a solar eclipse in one sentence.')]) as $event) {
            if ($event instanceof TextDelta) {
                echo sanitizeTerminal($event->delta);
            } elseif ($event instanceof Finish) {
                echo "\n", $event->reason->value, ' · tokens ', $event->usage?->totalTokens ?? 'unknown', "\n";
            }
        }
    }
} catch (CliAuthException | PlanLimitException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Provider request failed (' . $error::class . ").\n");
    exit(1);
}
