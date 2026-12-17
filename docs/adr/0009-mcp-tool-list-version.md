# 0009. MCP tool lists use the protocol version of each request

## Context

MCP 2026-07-28 requires cache hints on complete tool lists. The same stateless
server also serves older clients and can expose different tools by route.

## Decision

`CallContext` takes a trailing optional `?string $transportVersion = null`.
`HttpAdapter` supplies the validated protocol version header. For `tools/list`,
the server uses the version in the request metadata first, then the transport
version. It retains no version from earlier requests.

## Consequences

Existing two-argument callers keep working. Older or unversioned requests
retain the original list shape. A 2026-07-28 list is private and immediately
stale, so a client can refresh on demand even when it reuses server capabilities.
