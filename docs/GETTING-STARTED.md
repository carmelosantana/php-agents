# Getting Started

Install php-agents, configure a provider, and run your first agent in under five minutes.

## Requirements

- PHP 8.4+
- Composer 2.x
- At least one LLM provider (Ollama for local, or an API key for OpenAI/Anthropic)

## Installation

```bash
composer require carmelosantana/php-agents
```

### Optional Dependencies

```bash
# Accurate token counting for OpenAI models
composer require yethee/tiktoken-php
```

## Provider Setup

### Ollama (Local, Free)

1. [Install Ollama](https://ollama.ai/download)
2. Pull a model:
   ```bash
   ollama pull llama3.2
   ```
3. Run [Your First Agent](#your-first-agent) below, which uses `OllamaProvider`.

### OpenAI

```php
use CarmeloSantana\PHPAgents\Provider\OpenAICompatibleProvider;

$provider = new OpenAICompatibleProvider(
    model: 'gpt-4o',
    baseUrl: 'https://api.openai.com/v1',
    apiKey: getenv('OPENAI_API_KEY'),
);
```

### Anthropic (Claude)

```php
use CarmeloSantana\PHPAgents\Provider\AnthropicProvider;

$provider = new AnthropicProvider(
    model: 'claude-sonnet-5-5',
    apiKey: getenv('ANTHROPIC_API_KEY'),
);
```

### Other Providers

OpenRouter, Together, Groq, vLLM, Gemini, xAI, Mistral, llama.cpp's `llama-server` and the `claude`
CLI are covered in [Providers](PROVIDERS.md).

## Your First Agent

Agents combine a provider with tools and run an iterative loop until the task is complete:

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use CarmeloSantana\PHPAgents\Agent\AbstractAgent;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\OllamaProvider;
use CarmeloSantana\PHPAgents\Tool\Tool;
use CarmeloSantana\PHPAgents\Tool\ToolResult;
use CarmeloSantana\PHPAgents\Tool\Parameter\StringParameter;

$agent = new class(provider: new OllamaProvider(model: 'llama3.2'), maxIter: 15) extends AbstractAgent {
    public function name(): string { return 'Note Agent'; }
    public function instructions(): string { return 'You help users manage notes using tools.'; }
};

$agent->addTool(new Tool(
    name: 'save_note',
    description: 'Save a note with a title and body',
    parameters: [
        new StringParameter('title', 'Note title', required: true),
        new StringParameter('body', 'Note content', required: true),
    ],
    callback: fn(array $args): ToolResult => ToolResult::success(
        sprintf('Saved note "%s"', $args['title']),
    ),
));

$output = $agent->run(
    new UserMessage('Save a note titled "reminder" with body "Buy groceries"'),
);

echo $output->content;
```

The agent loop works like this:

1. Your message is sent to the LLM with tool definitions
2. The LLM decides which tool to call (e.g., `save_note`)
3. php-agents executes the tool and feeds the result back
4. The LLM decides if it's done or needs more tool calls
5. When done, it returns a natural language response

## Your First Custom Tool

Create a tool with typed parameters and a callback:

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use CarmeloSantana\PHPAgents\Agent\AbstractAgent;
use CarmeloSantana\PHPAgents\Message\UserMessage;
use CarmeloSantana\PHPAgents\Provider\OllamaProvider;
use CarmeloSantana\PHPAgents\Tool\Tool;
use CarmeloSantana\PHPAgents\Tool\ToolResult;
use CarmeloSantana\PHPAgents\Tool\Parameter\NumberParameter;

$calculator = new Tool(
    name: 'add',
    description: 'Add two numbers together',
    parameters: [
        new NumberParameter('a', 'First number', required: true),
        new NumberParameter('b', 'Second number', required: true),
    ],
    callback: fn(array $args): ToolResult => ToolResult::success(
        (string) ($args['a'] + $args['b']),
    ),
);

// Use it in an anonymous agent (extend AbstractAgent for custom behavior)
$agent = new class(
    provider: new OllamaProvider(model: 'llama3.2'),
) extends AbstractAgent {
    public function instructions(): string
    {
        return 'You are a calculator. Use the add tool to answer math questions.';
    }

    public function name(): string
    {
        return 'Calculator';
    }
};

// Register the tool
$agent->addTool($calculator);

$output = $agent->run(new UserMessage('What is 42 + 58?'));
echo $output->content;
```

## Your First Toolkit

Group related tools into a toolkit with shared guidelines:

```php
<?php

declare(strict_types=1);

namespace Acme\Weather;

use CarmeloSantana\PHPAgents\Contract\ToolkitInterface;
use CarmeloSantana\PHPAgents\Tool\Tool;
use CarmeloSantana\PHPAgents\Tool\ToolResult;
use CarmeloSantana\PHPAgents\Tool\Parameter\StringParameter;

final class WeatherToolkit implements ToolkitInterface
{
    public function tools(): array
    {
        return [
            new Tool(
                name: 'get_weather',
                description: 'Get the current weather for a city',
                parameters: [
                    new StringParameter('city', 'City name', required: true),
                ],
                callback: fn(array $args): ToolResult => ToolResult::success(
                    json_encode($this->fetchWeather($args['city'])),
                ),
            ),
        ];
    }

    public function guidelines(): string
    {
        return 'Use the get_weather tool when the user asks about weather conditions.';
    }

    private function fetchWeather(string $city): array
    {
        // Your API call here
        return ['city' => $city, 'temp' => 72, 'condition' => 'sunny'];
    }
}
```

Register in your agent:

```php
$agent->addToolkit(new WeatherToolkit());
```

To publish a toolkit as a Composer package that host applications discover, see
[Publishing Toolkit Packages](TOOLS-AND-TOOLKITS.md#publishing-toolkit-packages).

## Observing Agent Behavior

Attach an observer to see what the agent is doing. The agent calls `update()` with itself; read
the event name from `lastEvent()` and its payload from `lastEventData()`:

```php
use CarmeloSantana\PHPAgents\Message\UserMessage;

$logger = new class implements SplObserver {
    public function update(SplSubject $subject): void
    {
        $data = $subject->lastEventData();
        match ($subject->lastEvent()) {
            'agent.iteration' => printf("[Iteration %d]\n", $data),
            'agent.tool_call' => printf("  → Calling: %s\n", $data->name),
            'agent.tool_result' => printf("  ← Result: %s\n", substr($data->content, 0, 100)),
            'agent.done' => print("Done!\n"),
            default => null,
        };
    }
};

$agent->attach($logger);
$output = $agent->run(new UserMessage('...'));
```

`CallbackObserver` takes a closure and the event names instead; see
[Streaming tool input and usage](AGENTS.md#streaming-tool-input-and-usage).

## Streaming Responses

For real-time output, use `stream()` on the provider directly. Text arrives one chunk per fragment; the last chunk carries the finish reason, usage and any tool calls:

```php
foreach ($provider->stream($messages, $tools) as $response) {
    if ($response->content !== '') {
        echo $response->content;
    }

    foreach ($response->toolCalls as $toolCall) {
        printf("\n[Tool Call: %s(%s)]\n", $toolCall->name, json_encode($toolCall->arguments));
    }
}
```

`streamEvents()` yields typed events instead, including tool-call arguments as they are written; see [Streaming Events](PROVIDERS.md#streaming-events). Inside an agent, observe `agent.text_delta` and the other events in [Agents](AGENTS.md#events-reference).

## Providers from a Model String

`ProviderFactory` builds a provider from a `provider/model` string. A host that keeps base URLs and
API keys in its own configuration implements `ConfigInterface` and passes it as the second argument;
without one, each provider's default base URL and its `*_API_KEY` environment variable apply (see
[ProviderFactory Environment Variables](PROVIDERS.md#providerfactory-environment-variables)).

```php
use CarmeloSantana\PHPAgents\Provider\ProviderFactory;

$provider = ProviderFactory::fromModelString('ollama/llama3.2');
```

## Next Steps

- [Architecture](ARCHITECTURE.md) — how all the pieces fit together
- [Providers](PROVIDERS.md) — provider feature matrix and configuration
- [Tools & Toolkits](TOOLS-AND-TOOLKITS.md) — parameter types, execution policies, publishing packages
- [Agents](AGENTS.md) — extending AbstractAgent, the run loop, observers, cancellation
- [Memory](MEMORY.md) — vector stores, embedding providers
