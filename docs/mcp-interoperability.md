# MCP interoperability

Start with two questions. **Which process makes the MCP call? Which transport does
the server accept?** A call through [`McpToolkit`](../src/Mcp/McpToolkit.php)
uses the host's approved tool definitions. A [provider connector](https://platform.claude.com/docs/en/agents-and-tools/mcp-connector)
makes the call outside that toolkit, so local approval rules do not follow it.

## What the PHP client and server cover

[`McpClient`](../src/Mcp/McpClient.php) uses Streamable HTTP. It tries
[MCP 2026-07-28](https://modelcontextprotocol.io/specification/2026-07-28)
on the first operation and can fall back to the 2025-11-25 handshake.
The [server dispatcher](../src/Mcp/Server/Server.php) answers `server/discover`,
`initialize`, `ping`, `tools/list` and `tools/call`. Its
[supported versions](../src/Mcp/Server/Protocol.php) also include 2025-06-18
and 2025-03-26. Hosting that server exposes tools only, even when the client
can read resources from another server.

| When a peer needs… | What to expect |
|---|---|
| [Capability discovery](https://modelcontextprotocol.io/specification/2026-07-28/server/discover) | The [client](../src/Mcp/McpClient.php) detects the version inline. It has no public `server/discover` operation for inspecting extensions. Discovery is optional for clients. |
| [Prompts](https://modelcontextprotocol.io/specification/2026-07-28/server/prompts) and [argument suggestions](https://modelcontextprotocol.io/specification/2026-07-28/server/utilities/completion) | Neither the [client](../src/Mcp/McpClient.php) nor the [server](../src/Mcp/Server/Server.php) implements `prompts/list`, `prompts/get` or `completion/complete`. Completion also applies to resource templates. |
| [User input during a call](https://modelcontextprotocol.io/specification/2026-07-28/basic/patterns/mrtr) | [`callTool()`](../src/Mcp/McpClient.php) can echo `requestState` up to three times. It rejects `inputRequests`, so a tool requiring a user answer cannot complete through this path. |
| [Progress](https://modelcontextprotocol.io/specification/2026-07-28/basic/patterns/progress) or [subscriptions](https://modelcontextprotocol.io/specification/2026-07-28/basic/patterns/subscriptions) | [`SseReader`](../src/Mcp/Internal/SseReader.php) extracts one matching reply from a buffered stream. It skips notifications. There is no live `subscriptions/listen` feed for catalog or resource changes. |
| [Structured tool results](https://modelcontextprotocol.io/specification/2026-07-28/server/tools) | The [server](../src/Mcp/Server/Server.php) emits `structuredContent` for array results with an output schema. The [client mapper](../src/Mcp/Internal/ResultMapper.php) preserves structured data for the host. Neither validates the output against that schema. |
| [OAuth authorization](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization) or a local subprocess | [`McpServer`](../src/Mcp/McpServer.php) takes static headers. The host handles token acquisition and refresh. For stdio tools, a host can supply its own [`McpClientInterface`](../src/Mcp/McpClientInterface.php) under [ADR 0001](adr/0001-mcp-client.md). |

For older peers, distinguish [deprecated features](https://blog.modelcontextprotocol.io/posts/2026-07-28/)
such as roots, sampling, logging and legacy HTTP+SSE from current extension support.

## Extensions and host behavior

[MCP extensions](https://modelcontextprotocol.io/extensions/overview) have their
own identifiers and capabilities. Resource access and tool metadata alone do
not implement their behavior.

- [MCP Apps](https://modelcontextprotocol.io/extensions/apps/overview) links a
  tool to a `ui://` resource through `_meta.ui.resourceUri`. The host still
  needs to isolate the view and mediate messages between the view and tools.
- [Skills over MCP](https://modelcontextprotocol.io/extensions/skills/overview)
  uses `skills/list` and `skills/get` for manifests and `resources/read` for
  files. Reading a skill and approving its instructions are separate steps.
- [MCP Tasks](https://tasks.extensions.modelcontextprotocol.io/) returns a
  durable handle for polling. The [client](../src/Mcp/McpClient.php) treats
  `resultType: "task"` as an unknown result, so use synchronous calls with it.

## Connecting other systems

| Integration | Where it fits |
|---|---|
| Google | [Google Cloud remote servers](https://docs.cloud.google.com/mcp/overview) use MCP 2026-07-28. Their `x-mcp-header` routing annotations map to [`ParamHeaders`](../src/Mcp/Internal/ParamHeaders.php). [ADK's McpToolset](https://adk.dev/tools-custom/mcp-tools/) adapts MCP tools to ADK agents. [WebMCP](https://developer.chrome.com/docs/ai/webmcp/compare-mcp) exposes actions on a browser page. [A2A](https://a2a-protocol.org/latest/topics/a2a-and-mcp/) connects agents to one another. |
| MiniMax | The [media server](https://github.com/MiniMax-AI/MiniMax-MCP) and [Coding Plan search and vision server](https://github.com/MiniMax-AI/MiniMax-Coding-Plan-MCP) document stdio and SSE. Verify a [Streamable HTTP](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports/streamable-http) endpoint or use an adapter. An SSE reply to a POST does not establish support for the legacy HTTP+SSE transport. |
| Anthropic | The [Messages API connector](https://platform.claude.com/docs/en/agents-and-tools/mcp-connector) calls tools on public HTTP servers. Separately, [Claude Code](https://code.claude.com/docs/en/mcp) recognizes the `anthropic/alwaysLoad` loading hint emitted by [server tools](../src/Mcp/Server/Tool.php) marked `hot`. |
| OpenAI | The [Responses API](https://developers.openai.com/api/docs/guides/tools-connectors-mcp) can call remote MCP tools and request approval. Configure approvals at that boundary. |
| OpenCode and Pi | [OpenCode](https://opencode.ai/docs/mcp-servers) defaults to Code Mode and can expose tools directly. [Pi](https://docs.pi.dev/latest/mcp) supports stdio and Streamable HTTP through built-in extensions, with direct, deferred and code-based access. These are host choices over MCP. |

## Where generated code should run

**Keep the sandbox outside php-agents.** For a single lookup, use a direct
tool call. For a report that joins many pages of results, a program can
filter the rows and return only totals. It can call a narrow
[API adapter directly](https://developers.cloudflare.com/agents/tools/codemode/how-it-works/)
or [reuse MCP tools](https://developers.cloudflare.com/agents/tools/codemode/mcp/).
[Anthropic's programmatic tool calling](https://platform.claude.com/docs/en/agents-and-tools/tool-use/programmatic-tool-calling)
is another option where the provider runs the program in a container.

Expose an isolated runner as a [host tool](../src/Contract/ToolInterface.php).
The [default executor](../src/Agent/SynchronousToolExecutor.php) runs inline.
An [injected executor](../src/Contract/ToolExecutorInterface.php) can dispatch
work elsewhere. Keep credentials and network access behind
[host-controlled adapters](https://developers.cloudflare.com/agents/tools/codemode/how-it-works/)
and enforce [resource limits and monitoring](https://www.anthropic.com/research/code-execution-with-mcp)
in the runner.

The [agent loop](../src/Agent/AbstractAgent.php) can count and authorize only
the calls it sees. If one script makes twenty calls, approving the script
alone leaves those twenty decisions to the runner. Route each nested call
through the host's [approved tools](../src/Mcp/McpToolkit.php), apply the
[execution policy](../src/Contract/ToolExecutionPolicyInterface.php) to its
arguments and charge it to the run budget. [Pi's MCP integration](https://docs.pi.dev/latest/mcp)
illustrates this distinction by passing script calls through permission hooks
with a parent call ID.
