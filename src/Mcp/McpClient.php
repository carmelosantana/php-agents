<?php

declare(strict_types=1);

namespace CarmeloSantana\PHPAgents\Mcp;

use CarmeloSantana\PHPAgents\Mcp\Internal\HeaderValue;
use CarmeloSantana\PHPAgents\Mcp\Internal\HttpExchange;
use CarmeloSantana\PHPAgents\Mcp\Internal\HttpReply;
use CarmeloSantana\PHPAgents\Mcp\Internal\ParamHeaders;
use CarmeloSantana\PHPAgents\Mcp\Internal\ResultMapper;
use CarmeloSantana\PHPAgents\Security\UntrustedText;
use CarmeloSantana\PHPAgents\Tool\ToolResult;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * An MCP client over Streamable HTTP for tools and resources.
 *
 * Detecting the protocol version (the 2026-07-28 streamable-http §Backward Compatibility
 * procedure): with nothing remembered and no pin, the first request is sent as 2026-07-28,
 * with `MCP-Protocol-Version`, `Mcp-Method`/`Mcp-Name` and `params._meta` (protocol
 * version, clientCapabilities, clientInfo). A 400 carrying -32020 or -32021 comes
 * from a 2026-07-28 server and becomes an McpRpcException. A 400 carrying -32022 that
 * lists 2026-07-28 is retried once; a -32022 that is not retried falls back to 2025-11-25
 * when it lists 2025-11-25, and is otherwise McpUnsupportedVersionException, so a server
 * that answers the retry with the same -32022 listing both versions draws the fallback.
 * Any other 400 means "not a 2026-07-28 server", and the client falls back to 2025-11-25. The version found is
 * remembered through the McpSessionStore. A remembered 2026-07-28 that later draws a
 * fallback 400 is forgotten, and detection runs again. McpServer::$protocolVersion pins a
 * version instead: nothing is probed, and a pinned 2026-07-28 that draws a fallback 400 is
 * an error. A 2026-07-28 pin is never written to the store; a 2025-11-25 pin still runs
 * the handshake below, which stores the session it issues.
 *
 * 2026-07-28 calls honour `resultType`:
 * - absent means complete;
 * - `input_required` carrying only `requestState` is retried with the state echoed back,
 *   at most MAX_INPUT_ROUNDS times;
 * - `inputRequests` is refused, because this client provides no input handlers;
 * - anything else is a protocol error.
 * Under 2026-07-28 a tool whose `x-mcp-header` annotations are invalid is left out of
 * listTools(), and a call sends each annotated argument as `Mcp-Param-*`
 * (Internal\ParamHeaders). Since only the listing says which arguments those are,
 * callTool() lists first when this instance hasn't listed yet and the server isn't known
 * to be 2025-11-25. Under 2025-11-25 no tool is dropped for an annotation and no
 * `Mcp-Param-*` is sent, that version having no such annotation.
 *
 * 2025-11-25: once the fallback or a pin has settled on this version, the `initialize`
 * handshake runs, and the client keeps the `Mcp-Session-Id` the server issues (if it
 * issues one) and sends it with `MCP-Protocol-Version` on every request after, the
 * `notifications/initialized` POST included. The session goes to the McpSessionStore, so a
 * new PHP request reuses it instead of shaking hands again — a store entry left by an
 * earlier instance, and recorded under 2025-11-25, means the first request here is the
 * caller's own, with no probe and no handshake before it. session() ignores an entry saved
 * under a version this client does not speak, so detection runs and overwrites it.
 * A 404 to a request that carried a session means the session is gone, but only
 * when the body has no JSON-RPC error or carries -32001/-32005: a 404 can also carry a
 * JSON-RPC error that is about something other than the session, which is what
 * FakeMcpServer's unknown-tool -32003 stands in for. When the body does say the session is
 * gone, the client forgets it, runs the handshake once more and retries once. It never sends
 * DELETE; the server expires the session.
 *
 * The JSON-RPC methods posted from this file are `initialize` and
 * `notifications/initialized`, from initialize(), and tool and resource operations. Each goes out through HttpExchange::post(),
 * which is how this class reaches the network.
 *
 * redact() covers results too, not only exception messages: callTool() hands ResultMapper a
 * closure that runs redact() (every configured header value and every session id held) and
 * then UntrustedText::redactSecrets() (credential-shaped strings) over every content part,
 * before the cap, and over every string key and value in `metadata['mcp']`. An opaque
 * credential that is neither configured here nor matches a pattern is not removed.
 *
 * @see HttpExchange for the request it makes, its limits and its status mapping
 * @see ResultMapper for how a tools/call result becomes a ToolResult
 */
final class McpClient implements McpClientInterface
{
    public const CLIENT_VERSION = '0.26.0';

    private const MAX_PAGES = 100;

    private const EXPIRED_SESSION_ERRORS = [-32001, -32005];

    private const MAX_INPUT_ROUNDS = 3;

    /**
     * The 2026-07-28 error codes spec §2 step 2 answers with McpRpcException.
     * -32022 is not here: modern() handles it on its own.
     */
    private const MODERN_RPC_ERRORS = [-32020, -32021];

    private const REDACTED = '[redacted]';

    /** Lower-cased names of the headers redact() also trims and splits. */
    private const AUTH_HEADERS = ['authorization', 'proxy-authorization'];

    /** SP, HTAB, LF, VT, FF and CR: the bytes PCRE's \s matches, measured over all 256. */
    private const AUTH_SPACE = " \t\n\x0B\f\r";

    /** RFC 9110 §11.4 on a trimmed value: a scheme token, AUTH_SPACE bytes, the credentials. */
    private const AUTH_CREDENTIALS = '/\A[!#$%&\'*+\-.^_`|~0-9A-Za-z]+[' . self::AUTH_SPACE . ']+(.+)\z/s';

    private readonly HttpExchange $exchange;

    private ?McpSession $session = null;

    /** @var list<string> every session id this instance has held, kept for redact() alone */
    private array $held = [];

    private bool $loaded = false;

    private int $nextId = 1;

    /** @var array<string, list<array{path: list<string>, header: string}>>|null tool name => x-mcp-header map, from the last listing */
    private ?array $paramHeaders = null;

    private bool $listLimitExceeded = false;

    public function __construct(
        private readonly McpServer $server,
        HttpClientInterface $http,
        private readonly ?McpSessionStore $sessions = null,
    ) {
        $this->exchange = new HttpExchange($server, $http);
    }

    public function listTools(): array
    {
        $tools = [];
        $paramHeaders = [];
        foreach ($this->pages('tools/list') as $result) {
            // Read after call(), which is what settles the version on the first page.
            $modern = $this->session?->protocolVersion === McpServer::PROTOCOL_2026;
            $pageTools = [];
            $remainingTools = $this->server->maxListTools - count($tools);
            foreach (is_array($result['tools'] ?? null) ? $result['tools'] : [] as $raw) {
                $definition = $this->definition($raw);
                if ($definition === null) {
                    continue;
                }
                if ($modern) {
                    $map = ParamHeaders::extract($definition->inputSchema);
                    if ($map === null) {
                        continue;
                    }
                    $paramHeaders[$definition->name] = $map;
                }
                if (count($pageTools) >= $remainingTools) {
                    $this->listLimitExceeded = true;
                    throw new McpProtocolException(sprintf('MCP tools/list returned more than %d tools.', $this->server->maxListTools));
                }
                $pageTools[] = $definition;
            }
            array_push($tools, ...$pageTools);
        }
        $this->paramHeaders = $paramHeaders;
        $this->listLimitExceeded = false;

        return $tools;
    }

    /** @return list<array<array-key, mixed>> */
    public function listResources(): array
    {
        return $this->resourceList('resources/list', 'resources', 'uri');
    }

    /** @return list<array<array-key, mixed>> */
    public function listResourceTemplates(): array
    {
        return $this->resourceList('resources/templates/list', 'resourceTemplates', 'uriTemplate');
    }

    /** @return list<array<array-key, mixed>> */
    private function resourceList(string $method, string $field, string $key): array
    {
        $items = [];
        foreach ($this->pages($method) as $result) {
            $entries = $result[$field] ?? null;
            if (!is_array($entries) || !array_is_list($entries)) {
                throw new McpProtocolException("MCP {$method} returned an invalid list.");
            }
            if (count($items) + count($entries) > $this->server->maxListResources) {
                throw new McpProtocolException(sprintf('MCP %s returned more than %d entries.', $method, $this->server->maxListResources));
            }
            foreach ($entries as $entry) {
                if (!is_array($entry) || !is_string($entry['name'] ?? null) || $entry['name'] === ''
                    || !is_string($entry[$key] ?? null) || $entry[$key] === '') {
                    throw new McpProtocolException("MCP {$method} returned an invalid entry.");
                }
                $items[] = $this->redactData($entry);
            }
        }

        return $items;
    }

    /** @return \Generator<int, array<array-key, mixed>> */
    private function pages(string $method): \Generator
    {
        $cursor = null;
        $listBytes = 0;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            [$result, $bodyBytes] = $this->call($method, $cursor === null ? [] : ['cursor' => $cursor]);
            $listBytes += $bodyBytes;
            if ($listBytes > $this->server->maxListBytes) {
                if ($method === 'tools/list') {
                    $this->listLimitExceeded = true;
                }
                throw new McpProtocolException(sprintf('MCP %s returned more than %d bytes.', $method, $this->server->maxListBytes));
            }
            yield $result;
            $cursor = $result['nextCursor'] ?? null;
            if (!is_string($cursor) || $cursor === '') {
                return;
            }
        }

        throw new McpProtocolException(sprintf('MCP %s returned more than %d pages.', $method, self::MAX_PAGES));
    }

    public function callTool(string $name, array $arguments): ToolResult
    {
        if ($this->listLimitExceeded || ($this->paramHeaders === null && $this->session()?->protocolVersion !== McpServer::PROTOCOL_2025)) {
            $this->listTools();
        }
        $params = ['name' => $name, 'arguments' => $arguments === [] ? new \stdClass() : $arguments];
        return ResultMapper::toToolResult(
            $this->complete('tools/call', $params, $name, $arguments),
            $this->server->maxResultBytes,
            $this->redactText(...),
        );
    }

    /**
     * Return the complete, untrusted resources/read result, including contents and _meta.
     * The URI is an argument to the configured server. It is never opened locally.
     *
     * @return array<array-key, mixed>
     */
    public function readResource(string $uri): array
    {
        if (trim($uri) === '') {
            throw new \InvalidArgumentException('MCP resource URI must not be empty.');
        }
        $result = $this->redactData($this->complete('resources/read', ['uri' => $uri]));
        $contents = $result['contents'] ?? null;
        if (!is_array($contents) || !array_is_list($contents)) {
            throw new McpProtocolException('MCP resources/read returned invalid contents.');
        }
        foreach ($contents as $item) {
            if (!is_array($item) || !is_string($item['uri'] ?? null) || $item['uri'] === ''
                || array_key_exists('text', $item) === array_key_exists('blob', $item)
                || !(is_string($item['text'] ?? null) || (is_string($item['blob'] ?? null) && base64_decode($item['blob'], true) !== false))) {
                throw new McpProtocolException('MCP resources/read returned an invalid resource.');
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $arguments
     * @return array<array-key, mixed>
     */
    private function complete(string $method, array $params, ?string $toolName = null, array $arguments = []): array
    {
        for ($round = 0; ; $round++) {
            [$result] = $this->call($method, $params, $toolName, $arguments);
            $type = $result['resultType'] ?? 'complete';
            if ($type === 'complete') {
                return $result;
            }
            if ($type !== 'input_required') {
                throw new McpProtocolException("MCP {$method} returned an unknown resultType.");
            }
            if (array_key_exists('inputRequests', $result)) {
                throw new McpProtocolException("MCP {$method} asked for client input, which this client does not provide.");
            }
            if (!is_string($result['requestState'] ?? null) || $round >= self::MAX_INPUT_ROUNDS) {
                throw new McpProtocolException("MCP {$method} did not complete.");
            }
            $params['requestState'] = $result['requestState'];
        }
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $arguments the tool arguments, for the Mcp-Param headers
     * @return array{array<array-key, mixed>, int} the result and its HTTP body length in bytes
     */
    private function call(string $method, array $params, ?string $toolName = null, array $arguments = []): array
    {
        $session = $this->session();
        if ($session === null) {
            return $this->probe($method, $params, $toolName, $arguments);
        }
        if ($session->protocolVersion === McpServer::PROTOCOL_2025) {
            return $this->legacy($method, $params);
        }

        $outcome = $this->modern($method, $params, $toolName, $arguments);
        if (is_array($outcome)) {
            return $outcome;
        }
        if ($this->server->protocolVersion !== null) {
            // A pin refuses the fallback: the 400 is the answer, not a signal.
            throw $this->statusError($method, $outcome, $outcome->message(0));
        }
        $this->forget();

        return $this->probe($method, $params, $toolName, $arguments);
    }

    /**
     * Spec §2 steps 1-3: one 2026-07-28 request, and the 2025-11-25 handshake behind it.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $arguments
     * @return array{array<array-key, mixed>, int}
     */
    private function probe(string $method, array $params, ?string $toolName, array $arguments): array
    {
        $outcome = $this->modern($method, $params, $toolName, $arguments);
        if (is_array($outcome)) {
            $this->remember(new McpSession(McpServer::PROTOCOL_2026));

            return $outcome;
        }
        $this->initialize();

        return $this->legacy($method, $params);
    }

    /**
     * One 2026-07-28 request, plus a single retry when a -32022 still lists 2026-07-28.
     *
     * `Mcp-Name` goes through HeaderValue; `Mcp-Method` does not. The `=?base64?…?=`
     * sentinel is defined for `Mcp-Name` and `Mcp-Param-*` (Internal\HeaderValue; MCP
     * 2026-07-28 streamable-http §Request Metadata, in Value Encoding and again in Server
     * Validation, which names those two as the headers a server MUST decode), and
     * FakeMcpServer compares `Mcp-Method` raw while decoding `Mcp-Name`. This repo's spec
     * §2 step 1 used to put both under the encoding; that line was the one this file
     * departed from, and it now records the raw `Mcp-Method` instead (amendment 6,
     * 2026-09-22). No request this client sends can tell the two apart: measured,
     * HeaderValue::encode() returns each of the method names the class docblock lists
     * unchanged.
     *
     * The -32020 HeaderMismatch arm is a deliberate, documented deviation from upstream
     * too, and it is spec §2 step 2 that is implemented: upstream's 2026-07-28 Streamable
     * HTTP text, under Client Behavior, says a client SHOULD call `tools/list` to check for
     * changes to the tool's `inputSchema` and then retry, and this client throws
     * McpRpcException instead. Upstream says SHOULD, not MUST. The case its SHOULD names is
     * a tool's `inputSchema` changing between this client's listing and its call, and a
     * re-list does answer that one; upstream's Server Validation also lets a -32020 mean a
     * header value this client sent is missing, mismatched or carries invalid characters,
     * which a re-list does not answer. Nothing in the error tells the two apart, so the
     * client hands the error to the host, which can catch McpRpcException and build a fresh
     * toolkit — a new McpToolkit lists again. McpClientModernTest's "a modern header error
     * is an RPC error, never a fallback" pins the throw.
     *
     * Nothing in this repo exercises this arm against a real server.
     * tests/Integration/Mcp/McpLiveTest.php reaches one only when PHP_AGENTS_MCP_URL names
     * it, and skips with a message otherwise.
     * Spec §2 step 3 records, from a reading of the WordPress MCP Adapter's source at trunk
     * 4ff9806, that the Adapter answers a 2026-07-28 probe with a 400 carrying a JSON-RPC
     * "Invalid Request" (HttpSessionValidator's missing-Mcp-Session-Id branch, through
     * McpErrorFactory::invalid_request) and so takes the fallback path; that reading is not
     * something this repo executes.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $arguments
     * @return array{array<array-key, mixed>, int}|HttpReply the result and body length, or the 400 that signals fallback
     */
    private function modern(string $method, array $params, ?string $toolName, array $arguments): array|HttpReply
    {
        $params['_meta'] = [
            'io.modelcontextprotocol/protocolVersion' => McpServer::PROTOCOL_2026,
            'io.modelcontextprotocol/clientCapabilities' => $this->capabilities(),
            'io.modelcontextprotocol/clientInfo' => self::clientInfo(),
        ];
        $headers = ['MCP-Protocol-Version' => McpServer::PROTOCOL_2026, 'Mcp-Method' => $method];
        if ($toolName !== null) {
            $headers['Mcp-Name'] = HeaderValue::encode($toolName);
            $headers += ParamHeaders::headers($this->paramHeaders[$toolName] ?? [], $arguments);
        } elseif ($method === 'resources/read') {
            $headers['Mcp-Name'] = HeaderValue::encode($params['uri']);
        }

        $retried = false;
        while (true) {
            $id = $this->nextId++;
            $reply = $this->exchange->post($method, self::request($id, $method, $params), $headers);
            $message = $reply->message($id);
            if ($reply->isSuccess()) {
                return [$this->result($method, $message, $reply->status), strlen($reply->body)];
            }
            if ($reply->status !== 400) {
                throw $this->statusError($method, $reply, $message);
            }
            $code = self::errorCode($message);
            if ($code === -32022) {
                $supported = self::supportedVersions($message);
                if (in_array(McpServer::PROTOCOL_2026, $supported, true) && !$retried) {
                    $retried = true;
                    continue;
                }
                if (in_array(McpServer::PROTOCOL_2025, $supported, true)) {
                    return $reply;
                }

                throw new McpUnsupportedVersionException(sprintf('MCP %s: the server supports none of the protocol versions this client speaks.', $method));
            }
            if (in_array($code, self::MODERN_RPC_ERRORS, true)) {
                throw $this->statusError($method, $reply, $message);
            }

            return $reply;
        }
    }

    /**
     * The version this instance is already speaking, or null when detection still owes an
     * answer. A stored entry is adopted only when its version is one of the two this client
     * speaks and no pin contradicts it.
     *
     * hold() records the id any entry carries, adopted or not: this instance never ran the
     * handshake that issued it, so that line is what records it, and a server can still
     * reflect it back in an error text whether the entry was adopted, dropped for
     * contradicting a pin, or ignored for a version this client does not speak (spec §2,
     * amendment 3). The tests that fail when that line goes are McpClientLegacyTest's "a
     * session id resumed from the store is redacted after it goes stale" and
     * McpClientModernTest's two "a stored session id … is redacted" cases.
     */
    private function session(): ?McpSession
    {
        if (!$this->loaded) {
            $this->loaded = true;
            $pin = $this->server->protocolVersion;
            $stored = $this->sessions?->load($this->server->sessionKey());
            // Held before the adoption decision, not inside it: an entry this client
            // discards — for contradicting a pin, or for a version it does not speak — still
            // names an id the server issued and can reflect back into an error text.
            $this->hold($stored?->sessionId);
            $known = $stored !== null && in_array($stored->protocolVersion, [McpServer::PROTOCOL_2026, McpServer::PROTOCOL_2025], true);
            if ($known && ($pin === null || $stored->protocolVersion === $pin)) {
                $this->session = $stored;
            } elseif ($pin === McpServer::PROTOCOL_2026) {
                $this->session = new McpSession(McpServer::PROTOCOL_2026);
            } elseif ($pin === McpServer::PROTOCOL_2025) {
                $this->initialize();
            }
        }

        return $this->session;
    }

    /**
     * One 2025-11-25 request, with at most one handshake-and-retry when the server says the
     * session is gone. $reinitialized is what stops a server that answers every request with
     * a stale-session 404 from looping.
     *
     * @param array<string, mixed> $params
     * @return array{array<array-key, mixed>, int}
     */
    private function legacy(string $method, array $params): array
    {
        $reinitialized = false;
        while (true) {
            $sessionId = $this->session?->sessionId;
            $id = $this->nextId++;
            $reply = $this->exchange->post($method, self::request($id, $method, $params), self::sessionHeaders($sessionId));
            $message = $reply->message($id);
            if ($reply->isSuccess()) {
                return [$this->result($method, $message, $reply->status), strlen($reply->body)];
            }
            if ($reply->status === 404 && $sessionId !== null && !$reinitialized && self::sessionExpired($message)) {
                $reinitialized = true;
                $this->forget();
                $this->initialize();
                continue;
            }

            throw $this->statusError($method, $reply, $message);
        }
    }

    /**
     * The 2025-11-25 handshake spec §2 step 3 describes: `initialize`, then the
     * `notifications/initialized` POST, then the caller's own request. Both carry
     * `MCP-Protocol-Version`; the notification carries the session id the response just
     * issued as well, when it issued one.
     *
     * That step says the notification answers 202, and spec §2's status table accepts a 202
     * from it alone. This method compares no status itself: it tests isSuccess() on both
     * replies and passes `initialize`'s status to result(), which is where a 202 to any method
     * but the notification is refused. So the notification is accepted on any 2xx (a server
     * answering 200 is tolerated) and a 202 to `initialize` is not. A non-2xx on either becomes
     * the same error a data request would get.
     */
    private function initialize(): McpSession
    {
        $id = $this->nextId++;
        $reply = $this->exchange->post('initialize', self::request($id, 'initialize', [
            'protocolVersion' => McpServer::PROTOCOL_2025,
            'capabilities' => $this->capabilities(),
            'clientInfo' => self::clientInfo(),
        ]), self::sessionHeaders(null));
        // Held before anything below can throw: a server may publish the id it has just
        // minted in the same answer that carries a JSON-RPC error, on a 2xx or a 400 alike,
        // and redact() can only remove an id hold() has recorded.
        $sessionId = $reply->header('mcp-session-id');
        $this->hold($sessionId);
        $message = $reply->message($id);
        if (!$reply->isSuccess()) {
            throw $this->statusError('initialize', $reply, $message);
        }
        $result = $this->result('initialize', $message, $reply->status);
        if (($result['protocolVersion'] ?? null) !== McpServer::PROTOCOL_2025) {
            throw new McpUnsupportedVersionException('MCP initialize negotiated a protocol version this client does not speak.');
        }

        $session = new McpSession(McpServer::PROTOCOL_2025, $sessionId === null || $sessionId === '' ? null : $sessionId);
        $ack = $this->exchange->post(
            'notifications/initialized',
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            self::sessionHeaders($session->sessionId),
        );
        if (!$ack->isSuccess()) {
            // $this->session is null here, so the id this answer is about is $session's,
            // stored only by remember(), and the hold() that ran before the status was
            // judged is what keeps the redaction able to see it. Probed rather than argued
            // from the call graph: a temporary throw at the
            // top of this method when $this->session !== null left the whole suite green.
            throw $this->statusError('notifications/initialized', $ack, $ack->message(0));
        }
        $this->remember($session);

        return $session;
    }

    /**
     * The per-request headers of a 2025-11-25 request. $sessionId is null before the server
     * has issued one, and on every request to a server that issues none at all.
     *
     * @return array<string, string>
     */
    private static function sessionHeaders(?string $sessionId): array
    {
        $headers = ['MCP-Protocol-Version' => McpServer::PROTOCOL_2025];
        if ($sessionId !== null) {
            $headers['Mcp-Session-Id'] = $sessionId;
        }

        return $headers;
    }

    private function remember(McpSession $session): void
    {
        $this->session = $session;
        $this->sessions?->save($this->server->sessionKey(), $session);
    }

    /**
     * Records a session id for the redaction, and for nothing else. Its callers hold an id on
     * the line it first becomes readable, before any branch that can throw: session() as the
     * store hands the entry over and before it decides whether to adopt it, and initialize()
     * as the reply arrives and before its status or its body is judged. Nothing removes an
     * entry — forget() stops the client *sending* an id, while a server that echoes that same
     * id back in a later error text must still not reach an exception message (spec §2).
     */
    private function hold(?string $sessionId): void
    {
        if ($sessionId !== null && $sessionId !== '' && !in_array($sessionId, $this->held, true)) {
            $this->held[] = $sessionId;
        }
    }

    private function forget(): void
    {
        $this->session = null;
        $this->sessions?->forget($this->server->sessionKey());
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function request(int $id, string $method, array $params): array
    {
        $request = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];
        if ($params !== []) {
            $request['params'] = $params;
        }

        return $request;
    }

    private function capabilities(): \stdClass
    {
        return (object) ($this->server->apps ? [
            'extensions' => ['io.modelcontextprotocol/ui' => ['mimeTypes' => ['text/html;profile=mcp-app']]],
        ] : []);
    }

    /** @return array{name: string, version: string} */
    private static function clientInfo(): array
    {
        return ['name' => 'php-agents', 'version' => self::CLIENT_VERSION];
    }

    /**
     * The `result` of a successful response, or the exception its `error` object deserves.
     *
     * The 202 arm is spec §2's status table: "202 Accepted, but only for the
     * `notifications/initialized` POST". It is checked before the body, so a 202 carrying a
     * complete JSON-RPC result — or a JSON-RPC error — is refused on the status alone. This
     * method is not called for the notification today — legacy(), modern() and initialize()
     * call it — so the method test is what keeps the rule true rather than the call graph.
     * Each HTTP status this class compares is a spec §2 row: the 404 of the stale-session
     * rule in legacy(), the 400 modern() reads as the negotiation signal, the 400 of the
     * rejected-request rule in statusError(), and the 202 here.
     *
     * `isset($message['error'])` is deliberate, and differs from the array_key_exists()
     * HttpReply::message() uses to recognise an envelope: a body of `{"error": null}` carries
     * the key but no error object, and JSON-RPC has no error there to report. The same
     * reading runs in statusError() and sessionExpired().
     *
     * The resultType arm is 2026-07-28's. complete() handles `input_required` for
     * `tools/call` and `resources/read`.
     * Every other method is held to `complete`, under either protocol version: a 2025-11-25
     * server that volunteers another resultType is refused here too.
     *
     * @param array<array-key, mixed>|null $message
     * @param int $status the 2xx the reply arrived with; it is McpRpcException::$httpStatus
     * @return array<array-key, mixed>
     */
    private function result(string $method, ?array $message, int $status): array
    {
        if ($status === 202 && $method !== 'notifications/initialized') {
            throw new McpProtocolException(sprintf('MCP %s returned HTTP 202, which only notifications/initialized may answer.', $method));
        }
        if ($message === null) {
            throw new McpProtocolException(sprintf('MCP %s returned no response.', $method));
        }
        if (isset($message['error'])) {
            throw $this->rpcError($method, $message, $status);
        }
        $result = $message['result'] ?? null;
        if (!is_array($result)) {
            throw new McpProtocolException(sprintf('MCP %s returned a malformed response.', $method));
        }
        if (!in_array($method, ['tools/call', 'resources/read'], true) && ($result['resultType'] ?? 'complete') !== 'complete') {
            throw new McpProtocolException(sprintf('MCP %s returned an unexpected resultType.', $method));
        }

        return $result;
    }

    /**
     * The exception for a reply HttpExchange handed back rather than threw on. Every call
     * site has already found the status unsuccessful, and HttpExchange::post() returns a
     * reply for a 2xx, a 400 or a 404 alone, so what arrives here is a 400 or a 404: 401,
     * 403, 3xx and every other status are exceptions before they reach here, and a 2xx never
     * comes this way.
     *
     * @param array<array-key, mixed>|null $message
     */
    private function statusError(string $method, HttpReply $reply, ?array $message): McpException
    {
        if (is_array($message) && isset($message['error'])) {
            return $this->rpcError($method, $message, $reply->status);
        }
        if ($reply->status === 400) {
            return new McpProtocolException(sprintf('MCP %s was rejected with HTTP 400.', $method));
        }

        return new McpTransportException(sprintf('MCP %s returned HTTP %d.', $method, $reply->status));
    }

    /**
     * Builds the McpRpcException, redacting the server's text first — `grep -rn 'new
     * McpRpcException' src/` returns this method's line and nothing else, so that redaction
     * is not one path among several. HttpExchange and HttpReply hand the decoded envelope
     * back untouched to keep it that way, so the redaction happens before the exception
     * exists (spec §2, amendment 3, 2026-09-21). McpRpcException formats and cuts its
     * message inside its constructor, so there is no later seam to redact in.
     *
     * @param array<array-key, mixed> $message
     */
    private function rpcError(string $method, array $message, int $status): McpRpcException
    {
        $error = is_array($message['error'] ?? null) ? $message['error'] : [];

        return new McpRpcException(
            $method,
            is_int($error['code'] ?? null) ? $error['code'] : 0,
            $this->redact(is_string($error['message'] ?? null) ? $error['message'] : ''),
            $error['data'] ?? null,
            $status,
        );
    }

    /**
     * Replaces the secrets this client holds with `[redacted]` wherever they occur literally
     * in a server's own error text. Spec §2 promises that no exception message carries a
     * header value or the session id, and McpRpcException's message is the one place server
     * text reaches a message at all: every other message in this file, in HttpExchange and in
     * HttpReply is formatted from the method name, the HTTP status and this client's own
     * configured limits (maxResponseBytes and MAX_PAGES are interpolated; nothing the server
     * sent is). redact() does not reach a previous exception: the previous HttpExchange chains
     * to a transport failure is the HTTP client's own exception, and its message can quote the
     * URL or the host (HttpExchange's docblock).
     *
     * What this covers, exactly:
     * - every non-empty value in McpServer::$headers, whatever the header is named. An empty
     *   value is skipped. strtr() would not splice the marker between every character for it —
     *   it ignores an empty needle — but it says so with a diagnostic, "strtr(): Ignoring
     *   replacement of empty string", which PHPUnit raises as a test warning and a host would
     *   find in its log. Dropping the guard is what that costs; the text is unchanged either
     *   way. The mechanism that does splice a marker between every character is an empty
     *   *alternative* in a regular expression: measured, preg_replace('/|Bearer t/', '[R]',
     *   'abc Bearer t') gives "[R]a[R]b[R]c[R] [R][R][R]". str_replace() does not splice on an
     *   empty needle either; only the preg draft this guard was first written for could.
     * - for `Authorization` and `Proxy-Authorization`, the name matched case-insensitively,
     *   the value trimmed of AUTH_SPACE at both ends and the credentials part of that trimmed
     *   value, beside the value as configured (spec §2, amendment 13, 2026-09-24). AUTH_SPACE
     *   is SP, HTAB, LF, VT, FF and CR, the bytes PCRE's `\s` matches. The trimmed value is a
     *   needle when it is not empty. RFC 9110 §5.5 leaves SP and HTAB out of a field value, and
     *   measured, Node reads `Bearer sk-live-123 `, ` Bearer sk-live-123` and
     *   `Bearer sk-live-123\t` alike as `Bearer sk-live-123`. VT and FF reach the wire as
     *   well, and measured, a Python http.server handler that reads the token with str.split()
     *   names `sk-x` alone for `Bearer sk-x\x0B`, `\x0BBearer sk-x` and `Bearer\x0Csk-x`. LF
     *   and CR never reach a server: measured, a value holding either fails with
     *   McpTransportException and no connection is opened. The credentials part catches a
     *   server that names a token without its scheme. Following RFC 9110 §11.4, with every
     *   AUTH_SPACE byte accepted beside SP, the trimmed value has a credentials part when it is
     *   an auth-scheme token, then one or more AUTH_SPACE bytes, then at least one more byte;
     *   the part runs from the first byte after those to the end of the trimmed value and
     *   keeps every byte inside it, so `Bearer \t sk-multi` gives `sk-multi` and
     *   `Digest username="u", response="r"` gives `username="u", response="r"`. `Bearer`, and
     *   `Bearer` followed by AUTH_SPACE bytes alone, have none; a value whose trimmed form does
     *   not open with a token followed by an AUTH_SPACE byte — a `/` or a quote in the scheme —
     *   has none either. A value of AUTH_SPACE bytes alone trims to nothing, and nothing empty
     *   becomes a needle. The credentials part is a needle whatever its length, and a short
     *   one takes every occurrence with it: measured, `Bearer t` turns the server text
     *   "plain text" into "plain [redacted]ex[redacted]".
     * - every session id this instance has ever held — $held, filled by hold() as the store
     *   hands an entry over and as an `initialize` reply arrives, whatever this client then
     *   does with either, and never emptied. forget() stops the client sending an id; it does
     *   not stop a server echoing that id back afterwards, and spec §2's promise covers the
     *   message either way. Tests cover an id from either source, including an entry this
     *   client discards for contradicting a pin or for a version it does not speak, and a
     *   reply carrying both a new id and a JSON-RPC error. Making hold() record nothing reds
     *   out those tests and nothing else in the suite — re-run that after adding a seam.
     *
     * strtr() with a needle map, rather than a regular expression or str_replace():
     * - it scans once and never re-reads what it has written, so a secret occurring inside the
     *   marker cannot rewrite a marker already placed. str_replace() with an array of needles
     *   does re-read, which is why it is not used here: str_replace(['Bearer abc', 'c'],
     *   '[redacted]', 'sent Bearer abc') gives "sent [reda[redacted]ted]", the `c` matching
     *   inside the marker `Bearer abc` had just been replaced with. A header value of `red`
     *   hits the same defect at another offset, turning a marker already written into
     *   "[[redacted]acted]". An early draft of this method redacted with str_replace and failed
     *   this way; it was never committed, so the probe above is the evidence, not the repo;
     * - at each position it tries the longest needle first, whatever order the map is in
     *   (measured both ways), so a value of `Bearer` beside a credential of `Bearer abc` cannot
     *   match first and leave the tail published, and the credentials part `abc` cannot match
     *   inside `Bearer abc` and leave "Bearer [redacted]". Nothing here sorts; that guarantee
     *   is strtr's and tests pin both cases;
     * - it is byte-wise, so a configured header value may be any byte string, valid UTF-8 or not;
     * - a secret of digits only becomes an *integer* array key, which strtr() still matches as
     *   its decimal string. Pinned, because the coercion is PHP's and not obvious;
     * - it has no compile step, so there is no pattern for an engine to refuse. The preg_replace()
     *   alternation this replaced did have one, and PCRE's ceiling is far lower than that draft
     *   assumed: measured on this box (PCRE2 10.42), a single literal stops compiling past
     *   32 764 bytes, and the limit moves with the number of alternations too — 1 985 values of
     *   15 bytes compile and 1 986 do not, 500 of 64 bytes compile and 501 do not. A 32 KiB byte
     *   threshold sat *above* the first ceiling and was blind to the second. Cost instead is a
     *   single scan of the text, and it is not a concern at the sizes this class works at:
     *   redact() runs once per JSON-RPC error, over the headers one server is configured with.
     *   No timing figure is quoted here, deliberately — each one that was written here turned
     *   out to be a best case that a differently shaped text falsified.
     *
     * What it does not cover:
     * - McpRpcException::$data. rpcError() passes that property through untouched, and no
     *   part of it reaches any message, which is what spec §2 constrains. A host that logs
     *   $data itself can still log something a server reflected into it.
     * - anything but a literal occurrence. A server that decodes a credential before
     *   reflecting it — a Basic credential echoed as `user:pass` where the header carries
     *   `Basic dXNlcjpwYXNz` — or that base64-encodes, URL-encodes, cases differently or
     *   truncates one, is not caught by substring replacement.
     * - the tail or the trimmed form of any other header. Only `Authorization` and
     *   `Proxy-Authorization` are trimmed and split: `X-Api-Key: Token abc123` redacts `Token
     *   abc123` and a bare `abc123` in the text stays, and `X-Api-Key: Token abc123 `, with its
     *   trailing space, leaves "sent Token abc123" as it is.
     * - the tail of an authorization value without a credentials part as defined above:
     *   with `Bear/er sk-x`, the whole value is redacted and a bare `sk-x` stays.
     * - a piece of a credentials part. The part is one needle: with `Digest username="u",
     *   response="r"`, that string after the scheme is redacted, and `r` named alone stays.
     * - a byte outside AUTH_SPACE that a server splits on. McpClient sends 0x1C to 0x1F,
     *   0x85 and 0xA0 as configured, and Python's str.split() splits on each of them:
     *   measured, a Python http.server handler that reads the token with str.split() names
     *   `sk-x` alone for `Bearer sk-x\x1C`, `\xA0Bearer sk-x` and `Bearer\x85sk-x`, and the
     *   message keeps it, since none of the needles those values give is `sk-x`.
     * - a session id this client never received. What it removes is what hold() recorded,
     *   and hold() is called with the store's entry and with the `Mcp-Session-Id` of an
     *   `initialize` reply. A server that puts that header on a reply this client does not
     *   read it from — a `tools/list` reply, the `notifications/initialized` ack, any
     *   2026-07-28 reply — and then names that id in its own error text publishes it.
     *   Probed against MockHttpClient: an `initialize` issuing no id, then a `tools/list`
     *   answering 200 with `Mcp-Session-Id: LEAKY` and a JSON-RPC error reading "session
     *   LEAKY is not yours", gives the message "MCP tools/list failed with JSON-RPC error
     *   -32000: session LEAKY is not yours". Not a defect: MCP assigns the session id on the
     *   `InitializeResult`, so an id this client never received, never stored and never
     *   sends is not the session id spec §2 promises about (spec §2, amendment 9,
     *   2026-09-22).
     */
    private function redact(string $text): string
    {
        $secrets = [];
        foreach ($this->held as $sessionId) {
            $secrets[$sessionId] = self::REDACTED;
        }
        foreach ($this->server->headers as $name => $value) {
            if ($value === '') {
                continue;
            }
            $secrets[$value] = self::REDACTED;
            if (!in_array(strtolower((string) $name), self::AUTH_HEADERS, true)) {
                continue;
            }
            $trimmed = trim($value, self::AUTH_SPACE);
            if ($trimmed !== '') {
                $secrets[$trimmed] = self::REDACTED;
            }
            if (preg_match(self::AUTH_CREDENTIALS, $trimmed, $match) === 1) {
                $secrets[$match[1]] = self::REDACTED;
            }
        }

        return $secrets === [] ? $text : strtr($text, $secrets);
    }

    /**
     * The string entries of a -32022's `error.data.supported`, in order; any other entry is
     * dropped, so `[1, "2025-11-25"]` yields `["2025-11-25"]`. A value that is not an array,
     * or holds no string, yields none, which modern() reads as "no version in common".
     *
     * @param array<array-key, mixed>|null $message
     * @return list<string>
     */
    private static function supportedVersions(?array $message): array
    {
        $error = is_array($message['error'] ?? null) ? $message['error'] : [];
        $supported = is_array($error['data']['supported'] ?? null) ? $error['data']['supported'] : [];

        return array_values(array_filter($supported, 'is_string'));
    }

    /** @param array<array-key, mixed>|null $message */
    private static function errorCode(?array $message): ?int
    {
        $code = is_array($message['error'] ?? null) ? ($message['error']['code'] ?? null) : null;

        return is_int($code) ? $code : null;
    }

    /** @param array<array-key, mixed>|null $message */
    private static function sessionExpired(?array $message): bool
    {
        return !isset($message['error']) || in_array(self::errorCode($message), self::EXPIRED_SESSION_ERRORS, true);
    }

    private function redactText(string $text): string
    {
        return UntrustedText::redactSecrets($this->redact($text));
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function redactData(array $data): array
    {
        return ResultMapper::redactAll($data, $this->redactText(...));
    }

    private function definition(mixed $raw): ?McpToolDefinition
    {
        if (!is_array($raw) || !is_string($raw['name'] ?? null) || $raw['name'] === '' || !is_array($raw['inputSchema'] ?? null)) {
            return null;
        }
        $schema = $raw['inputSchema'];
        if ($schema !== [] && array_is_list($schema)) {
            return null;
        }
        $annotations = is_array($raw['annotations'] ?? null) ? $raw['annotations'] : [];
        $title = is_string($raw['title'] ?? null) ? $raw['title'] : (is_string($annotations['title'] ?? null) ? $annotations['title'] : null);

        return new McpToolDefinition(
            $raw['name'],
            is_string($raw['description'] ?? null) ? $raw['description'] : '',
            $schema,
            $annotations,
            $title,
            is_array($raw['_meta'] ?? null) ? $this->redactData($raw['_meta']) : [],
        );
    }
}
