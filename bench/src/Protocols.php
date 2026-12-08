<?php

declare(strict_types=1);

namespace Bench;

use CarmeloSantana\PHPAgents\Provider\AbstractProvider;
use CarmeloSantana\PHPAgents\Provider\AnthropicProvider;
use CarmeloSantana\PHPAgents\Provider\GeminiProvider;
use CarmeloSantana\PHPAgents\Provider\OpenAICompatibleProvider;
use CarmeloSantana\PHPAgents\Provider\OpenAIResponsesProvider;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** The four wire protocols the bench covers, mapped to the library's providers. */
final class Protocols
{
    public const array ALL = ['openai-chat', 'openai-responses', 'anthropic', 'gemini'];

    public static function provider(string $protocol, string $model, string $baseUrl, HttpClientInterface $client): AbstractProvider
    {
        return match ($protocol) {
            'openai-chat' => new OpenAICompatibleProvider($model, $baseUrl, 'bench', $client),
            'openai-responses' => new OpenAIResponsesProvider($model, $baseUrl, 'bench', $client),
            'anthropic' => new AnthropicProvider($model, $baseUrl, 'bench', $client),
            'gemini' => new GeminiProvider($model, $baseUrl, 'bench', $client),
            default => throw new \InvalidArgumentException("unknown protocol $protocol"),
        };
    }
}
