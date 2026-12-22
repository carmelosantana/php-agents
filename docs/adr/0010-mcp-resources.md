# 0010: MCP resources and Apps metadata belong to the host

- Status: accepted

## Context

[MCP Apps](https://github.com/modelcontextprotocol/ext-apps/blob/main/specification/2026-01-26/apps.mdx)
associates a view with a tool through metadata. A view may receive data that the model
should never see. Existing transports implement the two methods in `McpClientInterface`.

## Decision

Add resource operations to the concrete HTTP client. Keep decoded fields, including
extension metadata, in redacted arrays. Use the existing transport limits and session
handling. Only hosts that opt in advertise Apps and they use a separate session key.

Preserve [existing approval pins](0001-mcp-client.md). Filter app-only tools in the
toolkit. Keep call metadata separate from model content, including on errors.

## Consequences

Hosts choose which resources to read and must authorize views independently of tool
pins. They own rendering, isolation and permissions for messages from the view.
The library neither executes resources nor exposes resource access as a model tool.
