<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Mcp\Server;

final readonly class Server
{
    public const string UNKNOWN_TOOL = 'unknown tool';
    /** How long a client may reuse a discover result; the versions and capabilities change only on deploy. */
    private const int DISCOVER_TTL_MS = 300_000;

    public function __construct(
        private ToolRegistry $registry,
        private string $name = 'kanboard-mcp-php',
        private string $version = '0.1.0',
        private int $maxResultBytes = 16_777_216,
    ) {
        if ($maxResultBytes < 1) {
            throw new \InvalidArgumentException('maxResultBytes must be positive');
        }
    }

    /**
     * Decode a single request, preserving the distinction between JSON objects and arrays.
     *
     * @return array<string, mixed>|null
     */
    public function dispatchJson(string $body, CallContext $ctx): ?array
    {
        try {
            $msg = json_decode($body, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error(null, -32700, 'Parse error');
        }

        return $this->dispatch($msg instanceof \stdClass ? get_object_vars($msg) : [], $ctx);
    }

    /**
     * Return a JSON-RPC response, or null for a notification.
     * Tool-call replies are checked for JSON encoding before they are returned.
     *
     * @param array<array-key, mixed> $msg
     * @return array<string, mixed>|null
     */
    public function dispatch(array $msg, CallContext $ctx): ?array
    {
        $id = $msg['id'] ?? null;
        $method = $msg['method'] ?? null;
        if (
            ($msg['jsonrpc'] ?? null) !== '2.0'
            || !is_string($method)
            || ($id !== null && !is_int($id) && !is_string($id) && !(is_float($id) && is_finite($id)))
        ) {
            return $this->error(null, -32600, 'Invalid request');
        }

        if (!array_key_exists('id', $msg)) {
            return null;
        }

        $params = array_key_exists('params', $msg) ? $msg['params'] : new \stdClass();
        if (!is_array($params) && !$params instanceof \stdClass) {
            return $this->error($id, -32602, 'params must be an object or array');
        }

        return match ($method) {
            'initialize' => $this->result($id, [
                'protocolVersion' => Protocol::negotiate(((array) $params)['protocolVersion'] ?? null),
            ] + $this->metadata()),
            // The 2026-07-28 DiscoverResult. serverInfo also stays at the top level, where earlier builds put it.
            'server/discover' => $this->result($id, [
                'resultType' => 'complete',
                'supportedVersions' => Protocol::VERSIONS,
            ] + $this->metadata() + [
                'ttlMs' => self::DISCOVER_TTL_MS,
                'cacheScope' => 'private',
                '_meta' => ['io.modelcontextprotocol/serverInfo' => $this->metadata()['serverInfo']],
            ]),
            'ping' => $this->result($id, new \stdClass()),
            'tools/list' => $this->result($id, $this->listTools((array) $params, $ctx)),
            'tools/call' => $this->callTool($id, $params, $ctx),
            default => $this->error($id, -32601, 'Method not found'),
        };
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     */
    private function listTools(array $params, CallContext $ctx): array
    {
        $tools = array_map(
            static fn (Tool $tool): array => $tool->definition(),
            $this->registry->forProfile($ctx->profile)->list(),
        );
        $meta = (array) ($params['_meta'] ?? []);
        $version = $meta['io.modelcontextprotocol/protocolVersion'] ?? $ctx->transportVersion;
        if ($version !== '2026-07-28') {
            return ['tools' => $tools];
        }

        return ['resultType' => 'complete', 'tools' => $tools, 'ttlMs' => 0, 'cacheScope' => 'private'];
    }

    /** @return array<string, mixed> */
    private function metadata(): array
    {
        return [
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => $this->name, 'version' => $this->version],
        ];
    }

    /**
     * @param array<array-key, mixed>|\stdClass $params
     * @return array<string, mixed>
     */
    private function callTool(int|float|string|null $id, array|\stdClass $params, CallContext $ctx): array
    {
        $params = (array) $params;
        $name = $params['name'] ?? null;
        if (!is_string($name) || $name === '') {
            return $this->error($id, -32602, 'name must be a non-empty string');
        }

        $args = array_key_exists('arguments', $params) ? $params['arguments'] : new \stdClass();
        if (SchemaValidator::validate(['type' => 'object'], $args) !== null) {
            return $this->error($id, -32602, 'arguments must be an object');
        }

        $tool = $this->registry->forProfile($ctx->profile)->find($name);
        if ($tool === null) {
            return $this->result($id, $this->toolResult(self::UNKNOWN_TOOL, true));
        }

        $error = SchemaValidator::validate($tool->inputSchema, $args);
        if ($error !== null) {
            return $this->error($id, -32602, $error);
        }

        try {
            $output = ($tool->handler)(self::normalizeArguments((array) $args), $ctx);
            $text = json_encode($output, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (strlen($text) > $this->maxResultBytes) {
                return $this->result($id, $this->toolResult('tool result too large', true));
            }

            $result = $this->toolResult($text, false);
            if ($tool->outputSchema !== null && is_array($output)) {
                $result['structuredContent'] = $output;
            }
        } catch (ToolError $e) {
            $result = $this->toolResult($e->getMessage(), true);
            if ($e->errorCode !== null) {
                $result['structuredContent'] = ['code' => $e->errorCode, 'message' => $e->getMessage()];
                try {
                    json_encode($e->data, JSON_THROW_ON_ERROR);
                    $result['structuredContent']['data'] = $e->data;
                } catch (\Throwable) {
                    // Keep the error code and message if its data cannot be encoded.
                }
            }
        } catch (\Throwable) {
            return $this->result($id, $this->toolResult('tool failed', true));
        }

        $reply = $this->result($id, $result);
        try {
            json_encode($reply, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return $this->result($id, $this->toolResult('tool failed', true));
        }

        return $reply;
    }

    /**
     * @param array<array-key, mixed> $args
     * @return array<array-key, mixed>
     */
    private static function normalizeArguments(array $args): array
    {
        return array_map(
            static fn (mixed $value): mixed => is_array($value) || $value instanceof \stdClass
                ? self::normalizeArguments((array) $value)
                : $value,
            $args,
        );
    }

    /** @return array<string, mixed> */
    private function toolResult(string $text, bool $isError): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError];
    }

    /** @return array<string, mixed> */
    private function result(int|float|string|null $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string, mixed> */
    private function error(int|float|string|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
