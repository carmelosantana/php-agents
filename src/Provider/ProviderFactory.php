<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Provider;

use CarmeloSantana\PHPAgents\Contract\CliRuntimeInterface;
use CarmeloSantana\PHPAgents\Contract\ConfigInterface;
use CarmeloSantana\PHPAgents\Contract\LocalModelRuntimeInterface;
use CarmeloSantana\PHPAgents\Contract\ProviderInterface;
use CarmeloSantana\PHPAgents\Enum\ReasoningEffort;
use CarmeloSantana\PHPAgents\Provider\Cli\ClaudeCliVendorAdapter;
use CarmeloSantana\PHPAgents\Provider\Cli\CodexCliVendorAdapter;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Creates provider instances from OpenClaw-style model strings.
 *
 * Routes to the correct provider class based on provider name, config,
 * and model auto-detection. Supports explicit API selection via the
 * `api` field in provider config (e.g. `"api": "openai-responses"`).
 */
final class ProviderFactory
{
    private const ALIASES = [
        'llamacpp' => 'llama-cpp',
        'llama-server' => 'llama-cpp',
        'google' => 'gemini',
        'claudecli' => 'claude-cli',
        'codexcli' => 'codex-cli',
    ];

    /** @return array<string, array{apiKeyEnvVar?: string, defaultBaseUrl: string}> */
    private static function providerDescriptors(): array
    {
        return [
            'ollama' => ['defaultBaseUrl' => 'http://localhost:11434/v1'],
            'ollama-cloud' => ['apiKeyEnvVar' => 'OLLAMA_API_KEY', 'defaultBaseUrl' => 'https://ollama.com/v1'],
            'openai' => ['apiKeyEnvVar' => 'OPENAI_API_KEY', 'defaultBaseUrl' => 'https://api.openai.com/v1'],
            'anthropic' => ['apiKeyEnvVar' => 'ANTHROPIC_API_KEY', 'defaultBaseUrl' => 'https://api.anthropic.com/v1'],
            'opencode-go' => ['apiKeyEnvVar' => 'OPENCODE_GO_API_KEY', 'defaultBaseUrl' => 'https://opencode.ai/inference/go/openai/v1'],
            'openrouter' => ['apiKeyEnvVar' => 'OPENROUTER_API_KEY', 'defaultBaseUrl' => 'https://openrouter.ai/api/v1'],
            'xai' => ['apiKeyEnvVar' => 'XAI_API_KEY', 'defaultBaseUrl' => 'https://api.x.ai/v1'],
            'gemini' => ['apiKeyEnvVar' => 'GEMINI_API_KEY', 'defaultBaseUrl' => 'https://generativelanguage.googleapis.com/v1beta'],
            'mistral' => ['apiKeyEnvVar' => 'MISTRAL_API_KEY', 'defaultBaseUrl' => 'https://api.mistral.ai/v1'],
            'minimax' => ['apiKeyEnvVar' => 'MINIMAX_API_KEY', 'defaultBaseUrl' => 'https://api.minimaxi.com/v1'],
            'llama-cpp' => ['defaultBaseUrl' => ''],
        ];
    }

    /**
     * @param LocalModelRuntimeInterface|null $localModelRuntime Accepted and ignored: no provider uses
     *     a local model runtime since 0.20. A `llama-cpp` model needs a `baseUrl` for llama-server.
     */
    public function __construct(
        private readonly ?ConfigInterface $config = null,
        private readonly ?HttpClientInterface $httpClient = null,
        private readonly ?LocalModelRuntimeInterface $localModelRuntime = null,
        private readonly ?CliRuntimeInterface $cliRuntime = null,
    ) {}

    /**
     * Create a provider from a model string using injected config.
     *
     * Preferred over the static method when you have a factory instance,
     * since the config is already bound and doesn't need to be passed each time.
     */
    public function create(string $modelString): ProviderInterface
    {
        return self::fromModelString($modelString, $this->config, $this->httpClient, $this->localModelRuntime, $this->cliRuntime);
    }

    /**
     * Create a provider from an OpenClaw-style model string.
     *
     * @param string $modelString e.g., "ollama/llama3.2:latest"
     * @param ConfigInterface|null $config OpenClaw config for baseUrl/apiKey lookups
     * @param LocalModelRuntimeInterface|null $localModelRuntime Accepted and ignored since 0.20; a
     *     `llama-cpp` model needs a `baseUrl` for llama-server
     */

    public static function fromModelString(
        string $modelString,
        ?ConfigInterface $config = null,
        ?HttpClientInterface $httpClient = null,
        ?LocalModelRuntimeInterface $localModelRuntime = null,
        ?CliRuntimeInterface $cliRuntime = null,
    ): ProviderInterface {
        [$requested, $model] = self::parseModelString($modelString);
        $name = self::ALIASES[$requested] ?? $requested;
        $settings = $config?->getProviderConfig($requested) ?? [];
        if (!$settings && $name !== $requested) {
            $settings = $config?->getProviderConfig($name) ?? [];
        }
        if (in_array($name, ['claude-cli', 'claude-subscription', 'codex-cli', 'muse-cli'], true)) {
            return self::makeCliProvider($model, $name, $settings, $cliRuntime);
        }

        $descriptor = self::providerDescriptors()[$name] ?? [
            'apiKeyEnvVar' => strtoupper($name) . '_API_KEY',
            'defaultBaseUrl' => '',
        ];
        $baseUrl = is_string($settings['baseUrl'] ?? null) ? $settings['baseUrl'] : $descriptor['defaultBaseUrl'];
        if ($name === 'ollama') {
            $host = getenv('OLLAMA_HOST');
            if ($host !== false && $host !== '') {
                $baseUrl = rtrim($host, '/') . '/v1';
            }

            return self::makeOllamaProvider($model, $baseUrl, $config, $httpClient);
        }

        $key = isset($descriptor['apiKeyEnvVar']) ? getenv($descriptor['apiKeyEnvVar']) : false;
        if ($key === false || $key === '') {
            $key = is_string($settings['apiKey'] ?? null) ? $settings['apiKey'] : '';
        }

        return match ($name) {
            'llama-cpp' => $baseUrl !== ''
                ? new LlamaServerProvider($model, $baseUrl, $key, $httpClient, discoveredProviderName: $name)
                : throw new \InvalidArgumentException('llama-cpp provider requires a baseUrl for llama-server (e.g. http://localhost:8080/v1); it makes a LlamaServerProvider. The in-process llama.cpp FFI provider was removed in 0.20.'),
            'anthropic' => new AnthropicProvider($model, $baseUrl, $key, $httpClient),
            'gemini' => new GeminiProvider($model, $baseUrl, $key, $httpClient),
            'xai' => new XAIProvider($model, $baseUrl, $key, $httpClient),
            'mistral' => new MistralProvider($model, $baseUrl, $key, $httpClient),
            default => ($settings['api'] ?? null) === 'openai-responses' || str_contains(strtolower($model), 'codex')
                ? new OpenAIResponsesProvider($model, $baseUrl, $key, $httpClient, discoveredProviderName: $name)
                : new OpenAICompatibleProvider($model, $baseUrl, $key, $httpClient, discoveredProviderName: $name),
        };
    }

    private static function makeOllamaProvider(
        string $model,
        string $baseUrl,
        ?ConfigInterface $config,
        ?HttpClientInterface $httpClient = null,
    ): OllamaProvider {
        // Definitions may be keyed by bare id or by "provider/id"
        // (OpenClaw config uses the prefixed form) — try both.
        $modelDef = $config?->getModelDefinition($model)
            ?? $config?->getModelDefinition("ollama/{$model}");
        $effort = $modelDef?->extras['reasoningEffort'] ?? null;
        $options = $modelDef?->numCtx === null ? [] : ['numCtx' => $modelDef->numCtx];

        return new OllamaProvider($model, $baseUrl, $httpClient, ...$options,
            reasoningEffort: is_string($effort) ? ReasoningEffort::tryFrom(strtolower($effort)) : null);
    }

    /** @param array<string, mixed> $providerConfig */
    private static function makeCliProvider(
        string $model,
        string $providerName,
        array $providerConfig,
        ?CliRuntimeInterface $cliRuntime,
    ): CliProvider {
        $subscription = $providerName === 'claude-subscription' || ($providerConfig['subscription'] ?? false) === true;
        if ($cliRuntime === null && $providerName === 'claude-cli' && !$subscription) {
            throw new \InvalidArgumentException('cli provider requires an injected CLI runtime.');
        }
        $binary = is_string($providerConfig['binary'] ?? null) && $providerConfig['binary'] !== ''
            ? $providerConfig['binary']
            : null;
        $adapter = match ($providerName) {
            'codex-cli' => new CodexCliVendorAdapter($binary ?? 'codex'),
            'muse-cli' => new Cli\MuseCliVendorAdapter($binary ?? 'muse'),
            default => new ClaudeCliVendorAdapter($binary ?? 'claude', $subscription),
        };

        return new CliProvider(
            model: $model,
            adapter: $adapter,
            runtime: $cliRuntime ?? new Cli\NativeCliRuntime(),
            hostTools: $providerName !== 'claude-cli' || $subscription,
        );
    }

    /**
     * Parse "provider/model-name" into [provider, model].
     *
     * @return array{0: string, 1: string}
     */
    public static function parseModelString(string $modelString): array
    {
        $slash = strpos($modelString, '/');

        if ($slash === false) {
            return ['ollama', $modelString];
        }

        return [
            substr($modelString, 0, $slash),
            substr($modelString, $slash + 1),
        ];
    }
}
