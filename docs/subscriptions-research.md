# Subscription sessions and provider access

**Keep the account, transport and conversation separate.** At [T3 Code 22589b5](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/README.md#L24-L34),
a signed-in coding agent can own a conversation and execute tools. A [text generator](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/text-generation.md#L3-L15)
can handle a single task over HTTP. A subscription alone tells PHP neither which interface to use
nor who executes a tool.

## How T3 handles a turn

- [Route by configured instance](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/internals/03_providers.md#L3-L21). Scope native IDs to the instance and thread.
  Keep account state and model catalogs separate, filter inherited credentials and keep generic
  ACP integrations within the protocol. [Passive probes](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/internals/03_providers.md#L65-L69) must avoid login, hooks and MCP startup.
- [Declare only enforceable permissions and capabilities](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/internals/03_providers.md#L42-L56). The adapter handles
  [start and optional resume](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/packages/provider-core/src/server/ProviderAdapter.ts#L951-L959),
  [interrupts, approval replies and snapshots](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/packages/provider-core/src/server/ProviderAdapter.ts#L1042-L1065).
  [Wait for turn acknowledgement before sending a pending stop](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/internals/03_providers.md#L104-L115).
  Settle open requests on every exit and report quota resets separately from other failures.
- When native resume is unavailable, [a portable handoff](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/portable-handoffs.md#L3-L12)
  starts a new session with selected history. Raw tool state, reasoning and attachments stay behind.
  PHP should make this loss visible and never silently change accounts or billing routes.

## Which route fits each provider?

| Provider | Evidence and PHP implications |
| --- | --- |
| Codex | T3 launches [Codex app-server](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/codexLaunchArgs.ts#L19-L28), checks [account status before discovery](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/CodexProvider.ts#L790-L807), then [starts](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/orchestration-v2/Adapters/CodexAdapter.ts#L9889-L9898) or [resumes a thread](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/orchestration-v2/Adapters/CodexAdapter.ts#L9076-L9085) and [starts a turn](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/orchestration-v2/Adapters/CodexAdapter.ts#L9333-L9341). [OpenAI documents bidirectional JSONL over stdio](https://learn.chatgpt.com/docs/app-server). For isolated CLI logins use separate [`CODEX_HOME` directories](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/providers-codex.md#L7-L36). T3’s [managed ChatGPT connection](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/providers-codex.md#L38-L45) lacks some usage and speed controls. |
| Claude Code | T3’s [Agent SDK adapter](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/orchestration-v2/Adapters/ClaudeAdapter.ts#L86-L96) chooses [session ID or resume](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/orchestration-v2/Adapters/ClaudeAdapter.ts#L2960-L2963), requests [partial messages and tool permission callbacks](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/orchestration-v2/Adapters/ClaudeAdapter.ts#L3028-L3044) and separates [subscription or Console accounts by `CLAUDE_CONFIG_DIR`](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/providers-claude.md#L7-L26). Preserve `HOME` for the keychain. [Anthropic’s product terms](https://code.claude.com/docs/en/legal-and-compliance) distinguish users signing into the unmodified binary under stated conditions from offering Claude.ai login in another app. Leave login with Claude Code. Use an API key or supported cloud provider for direct SDK integration. |
| Muse Code | T3 [spawns Muse through its SDK](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/packages/provider-muse/src/server/sdk.ts#L160-L174) and [starts or resumes a session](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/packages/provider-muse/src/server/adapter.ts#L1915-L1938). [Meta documents `muse serve`, `muse schema` and one-shot `muse exec` on Linux and macOS](https://dev.meta.ai/docs/muse-code). [T3 ignores inherited `META_API_KEY`, shares the host login and cannot verify login from status](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/providers-muse.md#L5-L13). [Meta gives environment keys, then stored keys, precedence over browser login](https://dev.meta.ai/docs/muse-code/auth) and recommends keys for CI. A successful turn alone cannot establish subscription billing. |
| Grok Build | The [`cursor` driver uses the bundled Cursor SDK](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/providers-grok.md#L3-L17) and requires Node.js 22.13+ on the host. A configured `CURSOR_API_KEY` overrides the instance’s paid browser login. The earlier Grok ACP integration is retired. Do not infer Build access from an xAI API key or Grok CLI login. |
| OpenCode | T3 uses a [managed local or explicitly configured external server](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/providers-opencode.md#L3-L16). Detect the major version before launch because v2 migrates the shared database. Server authentication is separate from [OpenCode Go](https://opencode.ai/docs/console/go/), which covers eligible workspace API keys. For direct coding traffic identify the client, send a stable `x-opencode-session` per conversation and check whether paid balance fallback is enabled. |
| Ollama Pro | T3 lists Ollama as a [custom text generator](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/text-generation.md#L7-L13), outside its [built-in agent drivers](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/builtInDrivers.ts#L31-L42). [Ollama Cloud](https://docs.ollama.com/cloud) supports a signed-in local daemon or a key at `https://ollama.com/api` and currently excludes structured outputs. [Pro includes cloud credits](https://ollama.com/pricing). The [PHP Ollama constructor](https://github.com/carmelosantana/php-agents/blob/b9a0ae3b4f5fcbf16543ebe85a94d3adeb2923dc/src/Provider/OllamaProvider.php#L75-L89) fixes a local placeholder key, so changing the URL alone cannot supply the hosted key. |
| OpenRouter | T3 offers [keyed text generation](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/text-generation.md#L7-L13) or an [isolated Claude router preset](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/providers-claude.md#L63-L73). Treat it as an [authenticated API](https://openrouter.ai/docs/api_reference/authentication) with [credit-based Standard and Business billing](https://openrouter.ai/pricing). Neither path demonstrates a reusable coding subscription. |

## PHP on Linux and macOS

At [php-agents b9a0ae3](https://github.com/carmelosantana/php-agents/blob/b9a0ae3b4f5fcbf16543ebe85a94d3adeb2923dc/src/Contract/ProviderInterface.php#L14-L73), keep the ordinary provider
contract for completions. The [Claude](https://github.com/carmelosantana/php-agents/blob/b9a0ae3b4f5fcbf16543ebe85a94d3adeb2923dc/src/Provider/Cli/ClaudeCliVendorAdapter.php#L53-L76)
and [Codex](https://github.com/carmelosantana/php-agents/blob/b9a0ae3b4f5fcbf16543ebe85a94d3adeb2923dc/src/Provider/Cli/CodexCliVendorAdapter.php#L35-L49) adapters disable persistence.
The [host runtime](https://github.com/carmelosantana/php-agents/blob/b9a0ae3b4f5fcbf16543ebe85a94d3adeb2923dc/src/Contract/CliRuntimeInterface.php#L19-L39) accepts a
[fixed stdin and additive environment](https://github.com/carmelosantana/php-agents/blob/b9a0ae3b4f5fcbf16543ebe85a94d3adeb2923dc/src/Provider/Cli/CliProcessRequest.php#L16-L29).
A live session needs an optional two-way channel for mid-turn replies and interrupts. Keep
harness-executed tool activity distinct from calls awaiting PHP execution to avoid running tools twice.

For both OSes, test as the actual service user with an [explicit executable](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/install.md#L100-L102),
[argv and a filtered child environment](https://www.php.net/manual/en/function.proc-open.php).
Drain stdout and stderr with [bounded waits](https://www.php.net/manual/en/function.stream-select.php).
Exercise [unavailable credential stores](https://learn.chatgpt.com/docs/auth) and
[symlinked workspaces, especially on macOS](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/internals/03_providers.md#L116-L117). Let each installed client manage its own login.

## What to measure

1. Keep [offline CPU benchmarks and goldens](https://github.com/carmelosantana/php-agents/blob/b9a0ae3b4f5fcbf16543ebe85a94d3adeb2923dc/bench/README.md#L3-L19). Apply T3’s
   [real protocol replay and shared adapter checks](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/internals/03_providers.md#L87-L95) to sanitized fixtures for
   partial frames, approvals, cancellation, process exit, resume and quota failures.
2. Run [model evals separately](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/evals/README.md#L23-L46). Use production prompts and schemas,
   regression cases and controls, repeated samples and same-model baselines. T3 counts a case
   as failed when at least half its samples fail. CI tests graders without paid calls.
3. [MCP tool-use evals](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/evals/mcp-tool-use/README.md#L3-L22) simulate the shell and use API or proxy
   traffic. They exclude exhausted transport errors from pass rates. [Voice cleanup](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/evals/voice-cleanup/README.md#L3-L15)
   exercises configured providers, including OpenCode 2 in a temporary workspace, and counts
   provider errors as failures. Report both availability and correctness among completed replies.

**Evidence gap.** This is source research. No live T3 account, billing, platform or latency checks
were run. For each opt-in route, record OS, client version, model, authentication mode when
reported, first-delta and total latency, finish reason and usage. Verify a second turn after
resume and one cancellation. Leave unreported cost and plan unknown.

## Standards

The review covers the current provider implementation at T3 Code `22589b5c`. The first
four findings concern the project's [instance isolation and capability rules](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/internals/03_providers.md#L3-L56).

1. [Model retention](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/ProviderRegistry.ts#L440-L480) checks sharing mode
   before reusing a catalog. A [managed login change](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/Drivers/CodexManagedProvider.ts#L274-L299)
   can keep that mode constant. In an isolated test of the registry functions, a warning for
   profile B retained profile A's model list. This establishes stale display data only.
   Clear models and workspace snapshots when account identity changes.
2. [Managed Codex](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/Drivers/CodexManagedProvider.ts#L350-L358) publishes
   ordinary Codex capabilities even though its [launch settings](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/CodexManagedRuntime.ts#L29-L32)
   disable multi-agent features. Derive capabilities from the actual launch mode.
3. [Claude process setup](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/Drivers/ClaudeHome.ts#L54-L88) uses a
   [host environment overlay](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/packages/provider-core/src/server/instanceEnvironment.ts#L47-L64).
   Ambient Claude credentials can take precedence over a selected profile. Filter those
   variables before applying explicit instance settings.
4. [Full probes](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/Drivers/ClaudeDriver.ts#L229-L270) and
   [usage refreshes](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/Drivers/ClaudeDriver.ts#L350-L398) apply
   different checks before attributing saved workspace and credit data to explicit logins.
   Use a single account ownership check.
5. **Judgment call, duplicated code.** [Managed Codex](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/Drivers/CodexManagedProvider.ts#L278-L299)
   repeats `current.value.scopes.includes("chatgpt.tokens.use.direct")` for multiple fields.
   Compute eligibility once in the authentication module.

## Spec

The parity goal is consistent behavior across API keys and subscriptions, including two
Claude accounts on Linux or macOS. These are static findings in T3.

1. **Two Claude accounts.** [Authentication changes](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/Drivers/ClaudeDriver.ts#L449-L457)
   invalidate a probe while [the last successful result](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/Drivers/ClaudeDriver.ts#L233-L270)
   can still supply the former identity if the next probe fails and workspace IDs match or
   are both missing. Clear the previous result on sign-out and account changes.
2. **Grok usage.** The [per-instance login promise](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/providers-grok.md#L9-L13)
   conflicts with [usage lookup](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/packages/provider-cursor/src/server/usageLimits.ts#L76-L87)
   when an inherited token takes precedence over the selected instance key. Resolve quota
   and inference against the same account.
3. **macOS account isolation.** [Claude homes](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/Drivers/ClaudeHome.ts#L160-L166)
   may share history through symlinks while using distinct Keychain logins. Reusing the
   [canonical continuation key](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/Drivers/ClaudeDriver.ts#L449-L453)
   for [credential changes](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/apps/server/src/provider/ProviderAuthService.ts#L140-L186)
   can stop the other account's threads. Separate those two identities.

**Coverage limits.** Muse's [status check](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/providers-muse.md#L7-L13) cannot
confirm login. [Managed Codex](https://github.com/pingdotgg/t3code/blob/22589b5c3920f0b10d138189f71d10343361aee2/docs/user/providers-codex.md#L40-L45) intentionally has
different usage and speed options. T3's agent sessions exceed the requirements of a PHP
completion call. [OpenCode Go](https://opencode.ai/docs/go/#endpoints) also offers direct
keyed subscription access independent of T3's OpenCode server.

Standards — five findings, most consequential is stale model availability across accounts.
Spec — three findings, most consequential is cross-account interruption on macOS.
