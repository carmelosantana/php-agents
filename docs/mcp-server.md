# Hosting the MCP server

`Mcp\Server` exposes host-defined tools over stateless HTTP. Clients using the
2026-07-28 protocol can start with `server/discover`. Older clients use
`initialize` to negotiate a version. Each HTTP request carries its own
credentials, and the server keeps no session state between requests.

The `server/discover` result follows 2026-07-28: `resultType: "complete"`,
`supportedVersions`, `capabilities`, `ttlMs` (five minutes), `cacheScope:
"private"`, and the server's name and version under
`_meta["io.modelcontextprotocol/serverInfo"]` (also kept as top-level
`serverInfo`). A request whose `MCP-Protocol-Version` header names a version
outside `supportedVersions` gets HTTP 400 with a JSON-RPC `-32022` error whose
`data.supported` lists the versions; `data.requested` echoes the header only
when it is date-shaped.

The entire component lives under `src/Mcp/Server/`. It requires PHP 8.4 and
`ext-json` and has no Composer package dependencies or imports from the rest of
php-agents.

## Tool discovery and deferred loading

`server/discover` describes the server's capabilities. Clients can go straight
to [`tools/list`](https://modelcontextprotocol.io/specification/2026-07-28/server/tools#listing-tools)
to get the definitions available on the route, in registration order, without
aliases. They invoke a selected tool with `tools/call`.

For 2026-07-28, even an empty list has `resultType: "complete"`, `ttlMs: 0`
and `cacheScope: "private"` alongside `tools`. The
[cache hints](https://modelcontextprotocol.io/specification/2026-07-28/server/utilities/caching)
mark the list immediately stale and forbid sharing it across authorization
contexts. The five-minute TTL applies only to `server/discover`.
The server reads `params._meta["io.modelcontextprotocol/protocolVersion"]`
and falls back to the `MCP-Protocol-Version` header when absent. Older and
unversioned requests still receive just `tools`. The server accepts requests
without `_meta`, and other results such as `tools/call` still omit `resultType`.

Deferred loading is a client choice about which schemas enter the model's
context. A client can search the catalog locally and supply selected schemas
on demand. Setting `hot` adds the vendor-specific `anthropic/alwaysLoad` hint
to a tool's `_meta`. It leaves the list and access rules unchanged.

In php-agents, `McpClient::listTools()` reads all pages and discards per-tool
`_meta` and list cache hints. On first use, `McpToolkit::tools()` or
`McpToolkit::definition()` builds the full set of fingerprint-approved tools
and keeps it for the life of that toolkit. There is no built-in catalog search,
per-tool deferred loading or TTL-based refresh. Create a new toolkit to
refresh the list or switch authorization contexts.

## Wire an HTTP route

Implement `Authenticator::authenticate(string $user, string $token): ?array`
using the host's credential store. Return an identity array when verification
succeeds or `null` when it fails. Keep credentials out of that array, exception
messages, and tool responses.

Register tools once in a `ToolRegistry`, then share a `Server` across routes.
Construct one `HttpAdapter` per request with the route's profile. The client
`ip` and `onRequest` are constructor arguments. Reusing an adapter can log the
wrong IP because it keeps the address from construction. A tool is listed and
callable on a route only when its `profiles` includes that route's
profile. Tool handlers receive the authenticated identity and profile through
`CallContext`. Enforce resource permissions in the host's handlers and restrict
access to privileged routes using the host's authorization rules.

The example assumes the host supplies `$verifyIdentity` as a callable and
`$method`, `$headers`, and `$body` from the HTTP request. Pass `$headers` as an
`array<string, string>` with lower-cased names, including `authorization`, and
pass the raw request body. PSR-7-style array values are not accepted. For a
PSR-7 request, use `getHeaderLine()` to obtain each header's string value.

```php
use CarmeloSantana\PHPAgents\Mcp\Server\Authenticator;
use CarmeloSantana\PHPAgents\Mcp\Server\CallContext;
use CarmeloSantana\PHPAgents\Mcp\Server\HttpAdapter;
use CarmeloSantana\PHPAgents\Mcp\Server\Server;
use CarmeloSantana\PHPAgents\Mcp\Server\Tool;
use CarmeloSantana\PHPAgents\Mcp\Server\ToolRegistry;

$authenticator = new class (\Closure::fromCallable($verifyIdentity)) implements Authenticator {
    public function __construct(private readonly \Closure $verifyIdentity) {}

    public function authenticate(string $user, string $token): ?array
    {
        return ($this->verifyIdentity)($user, $token);
    }
};

$registry = new ToolRegistry();
$registry->add(new Tool(
    name: 'whoami',
    description: 'Return the authenticated username.',
    inputSchema: ['type' => 'object'],
    handler: static fn (array $args, CallContext $ctx): array => ['username' => $ctx->user['username']],
    profiles: ['core'],
));

$server = new Server($registry, name: 'my-host', version: '1.0.0');
$adapter = new HttpAdapter($server, $authenticator, profile: 'core');
[$status, $responseHeaders, $responseBody] = $adapter->handle($method, $headers, $body);
```

### Constructor arguments

| Class | Argument | Default | Meaning |
| --- | --- | --- | --- |
| `Server` | `registry` | — | The `ToolRegistry` to serve |
| `Server` | `name` | `'kanboard-mcp-php'` | `serverInfo.name`; pass your host's name |
| `Server` | `version` | `'0.1.0'` | `serverInfo.version`; pass your host's version |
| `Server` | `maxResultBytes` | `16_777_216` | Cap on a tool result's encoded text (below) |
| `HttpAdapter` | `server` | — | The shared `Server` |
| `HttpAdapter` | `authenticator` | — | The host's `Authenticator` |
| `HttpAdapter` | `profile` | `'full'` | The route's profile; only tools whose `profiles` include it are listed and callable |
| `HttpAdapter` | `maxBodyBytes` | `1_048_576` | A larger request body gets HTTP 413 `Request body too large.` |
| `HttpAdapter` | `onRequest` | `null` | Request outcome callback ([Log request outcomes](#log-request-outcomes)) |
| `HttpAdapter` | `ip` | `null` | The client IP, passed to `onRequest` |
| `CallContext` | `user` | — | Authenticated identity from the host |
| `CallContext` | `profile` | — | Route profile used for listing and calling tools |
| `CallContext` | `transportVersion` | `null` | Protocol version supplied by the transport, used when request metadata omits it |
| `Tool` | `name` | — | Tool name |
| `Tool` | `description` | — | Tool description |
| `Tool` | `inputSchema` | — | JSON Schema the server validates arguments against |
| `Tool` | `handler` | — | `\Closure(array $args, CallContext $ctx): mixed`; its return value is sent as JSON text |
| `Tool` | `outputSchema` | `null` | Listed with the tool; when set, an array result is also sent as `structuredContent` |
| `Tool` | `annotations` | `readOnlyHint` `false`, `destructiveHint` `true`, `idempotentHint` `false` | MCP tool annotations, listed as given |
| `Tool` | `profiles` | `[]` | Profiles whose routes list the tool; an empty list exposes it on none |
| `Tool` | `hot` | `false` | Lists the tool with `_meta: {"anthropic/alwaysLoad": true}` |

On a `ToolRegistry`, `add()` registers a tool and `alias($name, $target)` makes another name call a
registered tool; an alias is not listed, and is callable on a route only where its target is.
`find()`, `forProfile()` and `list()` read the registry. Registering a name twice throws
`\InvalidArgumentException`.

The verifier in this example returns an identity with a `username` key. Send
the returned status, headers, and body through the host's HTTP response API.
The adapter accepts POST with `Authorization: Bearer <user>:<token>` or HTTP
Basic with the same username and token. It returns JSON-RPC replies as JSON
and acknowledges notifications with an empty HTTP 202 response. Use HTTPS
for endpoints that carry credentials.

A handler reports an expected failure by throwing `ToolError`. Its message is
sent as the text of an `isError: true` result, so only put text there that the
caller may see. `new ToolError($message, $code, $data)` also adds
`structuredContent: {code, message, data}`, which lets a host pass through
error codes such as a plugin's `-32001`. A previous exception is never sent.

The optional `maxResultBytes` argument to the `Server` constructor caps the
tool handler's encoded result text. It defaults to 16 MiB (16,777,216 bytes)
and must be positive. Results over the limit return only a
`tool result too large` text block with `isError: true`. Results within the
limit retain the text block and any structured content.

The server omits `ToolError` data that cannot be JSON-encoded. Other reply
encoding failures and unexpected handler exceptions produce a generic
`tool failed` result with `isError: true`.

## Log request outcomes

Pass an optional `onRequest` closure and the client `ip` when creating the
adapter. The closure receives an event array with exactly these fields.

| Field | Value |
| --- | --- |
| `user` | The authenticated identity's `username` or `id` as a string or integer, or `null` if unavailable. |
| `tool` | The requested tool name, capped at 128 bytes, or `null` when unavailable. |
| `outcome` | `ok`, `tool_error`, `invalid`, `denied`, or `unauthenticated`. |
| `ms` | Elapsed handling time in milliseconds as a float. |
| `ip` | The client IP supplied by the host, or `null` if omitted. |

The event never includes tool arguments or request or response bodies.

## Vendor the component

Copy the complete `src/Mcp/Server/` directory from a pinned php-agents
release into the host. Keep the namespace
`CarmeloSantana\PHPAgents\Mcp\Server\` and map it to the copied directory
in the host's autoloader. Copy all the files together when upgrading, and
record a checksum of each copied file so the host can detect a partial or
edited copy.
