<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Mcp\Server;

final readonly class HttpAdapter
{
    private const CHALLENGE = 'Bearer realm="kanboard-mcp", error="invalid_token"';
    private const int MAX_EVENT_TOOL_BYTES = 128;

    /**
     * @param (\Closure(array{user: string|int|null, tool: ?string, outcome: 'ok'|'tool_error'|'invalid'|'denied'|'unauthenticated', ms: float, ip: ?string}): void)|null $onRequest
     * @param ?string $ip Client address supplied by the host for the request.
     */
    public function __construct(
        private Server $server,
        private Authenticator $authenticator,
        private string $profile = 'full',
        private int $maxBodyBytes = 1_048_576,
        private ?\Closure $onRequest = null,
        private ?string $ip = null,
    ) {}

    /**
     * @param array<string, string> $headers HTTP headers keyed by name.
     * @return array{int, array<string, string>, string} Status, headers and body.
     */
    public function handle(string $method, array $headers, string $body): array
    {
        $started = hrtime(true);
        $plainText = ['Content-Type' => 'text/plain; charset=utf-8'];

        if ($method !== 'POST') {
            return $this->respond($started, 'invalid', 405, $plainText + ['Allow' => 'POST'], 'POST required.');
        }

        $headers = array_change_key_case($headers, CASE_LOWER);
        $user = $this->authenticate($headers['authorization'] ?? '');
        if ($user === null) {
            return $this->respond(
                $started,
                'unauthenticated',
                401,
                $plainText + ['WWW-Authenticate' => self::CHALLENGE],
                'Invalid credentials.',
            );
        }

        if (strlen($body) > $this->maxBodyBytes) {
            return $this->respond($started, 'invalid', 413, $plainText, 'Request body too large.', $user);
        }

        $version = $headers['mcp-protocol-version'] ?? null;
        if ($version !== null && !in_array($version, Protocol::VERSIONS, true)) {
            return $this->respond(
                $started,
                'invalid',
                400,
                ['Content-Type' => 'application/json'],
                json_encode(self::unsupportedVersion($body, $version), JSON_THROW_ON_ERROR),
                $user,
            );
        }

        $headerMethod = $headers['mcp-method'] ?? null;
        $headerName = $headers['mcp-name'] ?? null;
        $message = $headerMethod !== null || $headerName !== null || $this->onRequest !== null
            ? json_decode($body)
            : null;
        $requestMethod = $message->method ?? null;
        $requestName = $requestMethod === 'tools/call' ? ($message->params->name ?? null) : null;

        if ($headerMethod !== null && $headerMethod !== $requestMethod) {
            return $this->respond($started, 'invalid', 400, $plainText, 'Mcp-Method must match the request method.', $user);
        }
        if ($headerName !== null && $requestMethod === 'tools/call' && $headerName !== $requestName) {
            return $this->respond($started, 'invalid', 400, $plainText, 'Mcp-Name must match the requested tool.', $user);
        }

        $reply = $this->server->dispatchJson($body, new CallContext($user, $this->profile, $version));
        $tool = $this->onRequest === null ? null : self::eventToolName($requestName);
        if ($reply === null) {
            return $this->respond($started, 'ok', 202, [], '', $user, $tool);
        }

        return $this->respond(
            $started,
            self::outcome($reply),
            200,
            ['Content-Type' => 'application/json'],
            json_encode($reply, JSON_THROW_ON_ERROR),
            $user,
            $tool,
        );
    }

    /**
     * @param array<string, mixed> $reply
     * @return 'ok'|'tool_error'|'invalid'|'denied'
     */
    private static function outcome(array $reply): string
    {
        if (isset($reply['error'])) {
            return 'invalid';
        }

        $result = $reply['result'] ?? null;
        if (!is_array($result) || ($result['isError'] ?? false) !== true) {
            return 'ok';
        }

        // The server uses the same result for missing tools and tools outside the active profile.
        return ($result['content'][0]['text'] ?? null) === Server::UNKNOWN_TOOL ? 'denied' : 'tool_error';
    }

    /**
     * The 2026-07-28 UnsupportedProtocolVersionError. `requested` is echoed only when it is date-shaped,
     * so free header text is never reflected.
     *
     * @return array<string, mixed>
     */
    private static function unsupportedVersion(string $body, string $requested): array
    {
        $message = json_decode($body);
        $id = $message instanceof \stdClass ? ($message->id ?? null) : null;
        if (!is_int($id) && !is_string($id) && !(is_float($id) && is_finite($id))) {
            $id = null;
        }

        $data = ['supported' => Protocol::VERSIONS];
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $requested) === 1) {
            $data['requested'] = $requested;
        }

        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => -32022, 'message' => 'Unsupported protocol version', 'data' => $data],
        ];
    }

    /** @return array<string, mixed>|null */
    private function authenticate(string $header): ?array
    {
        if (preg_match('/\A(Bearer|Basic)[ \t]+([^\x00-\x20\x7f]+)\z/i', trim($header, " \t"), $matches) !== 1) {
            return null;
        }

        $credentials = strcasecmp($matches[1], 'Basic') === 0
            ? base64_decode($matches[2], true)
            : $matches[2];
        if ($credentials === false || preg_match('/[\x00-\x1f\x7f]/', $credentials) !== 0) {
            return null;
        }

        [$user, $token] = explode(':', $credentials, 2) + [1 => ''];
        if ($user === '' || strcasecmp($user, 'jsonrpc') === 0 || trim($token) === '') {
            return null;
        }

        return $this->authenticator->authenticate($user, $token);
    }

    private static function eventToolName(mixed $name): ?string
    {
        if (!is_string($name) || $name === '') {
            return null;
        }

        $end = self::MAX_EVENT_TOOL_BYTES;
        if (strlen($name) <= $end) {
            return $name;
        }

        // Back up over UTF-8 continuation bytes to a character boundary.
        while ((ord($name[$end]) & 0xC0) === 0x80) {
            --$end;
        }

        return substr($name, 0, $end);
    }

    /**
     * @param 'ok'|'tool_error'|'invalid'|'denied'|'unauthenticated' $outcome
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $user
     * @return array{int, array<string, string>, string}
     */
    private function respond(
        int|float $started,
        string $outcome,
        int $status,
        array $headers,
        string $body,
        ?array $user = null,
        ?string $tool = null,
    ): array {
        if ($this->onRequest !== null) {
            $identity = $user['username'] ?? $user['id'] ?? null;
            $event = [
                'user' => is_string($identity) || is_int($identity) ? $identity : null,
                'tool' => $tool,
                'outcome' => $outcome,
                'ms' => (hrtime(true) - $started) / 1_000_000.0,
                'ip' => $this->ip,
            ];
            ($this->onRequest)($event);
        }

        return [$status, ['Cache-Control' => 'no-store'] + $headers, $body];
    }
}
