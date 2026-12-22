# 0011. Run signed-in CLIs behind the provider interface

A host may already have a nonblocking process runner. A small PHP application may have
only a signed-in executable. Both need the same chat, stream, usage and tool contracts.

The factory supplies a synchronous POSIX runtime for signed-in routes. An injected runtime
takes precedence. Keep bare Claude explicit. Each request runs in a fresh directory with
an allowlisted environment. The CLI owns login state. Profile paths are instance settings.
Executable availability says nothing about login, entitlement or remaining quota.

The application owns conversation history and executes tools. The factory asks the CLI
for one schema-constrained decision per tool turn and verifies the name and argument
shape before publishing a call. Tool decisions are buffered. Ordinary streaming remains
incremental at the granularity the vendor provides. Directly constructed providers keep
their adapter's tool behavior unless the caller enables the bridge.

A process per call adds startup latency. A transcript cannot convey native session IDs,
interrupts or approvals. Applications needing those features should retain their own
session integration. See [provider research](../subscriptions-research.md).
