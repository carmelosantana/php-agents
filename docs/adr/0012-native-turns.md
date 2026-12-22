# 0012. Keep live vendor turns separate from PHP tool execution

An ordinary provider accepts messages and returns calls that PHP can execute.
An interactive CLI may already have run the tool by the time it emits an item.
Feeding that item into the agent loop risks executing the action twice.

`NativeTurn` runs one vendor turn in a workspace selected by the host. It owns the
stdio exchange, the pending approval objects and the lifetime of the child.
`NativeToolActivity` is informational. An `ApprovalRequest` is valid only on the
issuing turn until answered, replaced, resolved or cancelled. The host chooses
the decision. A CLI may act within its existing permissions without prompting.

The host owns authorization, account selection, workspace mapping, history,
serialization of turns and recovery. The CLI owns credentials and native state.
Passing a session ID requests resume explicitly. A failed resume stops the call.
The connector never retries a prompt or selects another account.

Each call pays process startup cost. This keeps child ownership local to the call,
allows hosts to resume across PHP processes and leaves the existing provider
and runtime interfaces unchanged. See [native turns](../PROVIDERS.md#native-turns).
