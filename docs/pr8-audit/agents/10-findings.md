# Agent 10 — Communications, Feedback, GitHubIssues and Ai

Scope: [file inventory](10.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: Wave 1 findings recorded; independent reconciliation is scope-limited. Wave 1.5 full PostgreSQL baseline passed at `81707b4` (Quality 47158736365); final rollback regression pending fresh CI. Additional SQLite verification waived by owner. Wave 2 remains locked. See the verification ledger and ticket-specific blockers.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

### A10-001

**Remove obsolete currency configuration branch from USD budget** — Medium; READY for implementation. Source evidence at `188c4eceb5a7a9d6df4bbb73705820ae7f7a0517`.

`app/Features/Ai/Services/AiBudgetPolicy.php` — `decide`

Evidence: c108b2a removed ai.usage_tracking.currency from config/ai.php and removed the configurable currency label from RecordAiUsageAction, which now writes USD explicitly. AiBudgetPolicy::decide still reads that removed config key and returns unsupported_budget_currency; tests/Feature/AiBudgetPolicyTest.php still artificially sets the obsolete key and expects that reason. This is dead contract/leftover behavior from the previous implementation, not an independent budget bypass.

Implementation: remove the obsolete currency-config guard from decide and remove/update its obsolete test. Search the actual PR tree for remaining ai.usage_tracking.currency, AI_USAGE_TRACKING_CURRENCY and unsupported_budget_currency references; remove only obsolete references. Keep the usage-tracking enabled guard, USD ledger filtering, pricing currency validation, budget amount validation, reservation locking and all meaningful tests. Do not allow non-USD pricing to be treated as USD. Do not introduce an alias or fallback config.

Tests: preserve USD usage log assertions and existing tests proving non-USD ledger rows are excluded and non-USD pricing is rejected. Run AiBudgetPolicyTest and AiUsageLoggingTest.

Implementation agent: record commit, commands/results and blockers here. Independent lead-auditor approval is pending.

### A10-002

**Reject malformed successful GitHub issue creation responses** — Medium; READY specification held until Wave 2. Evidence at `52c4fccf12fc4ec6ae42b2e7d0ae294713452b99`.

`app/Features/GitHubIssues/Persistence/GitHubIssueReporter.php` — `createPlainIssue`, `createAdminIssue`, `normalizeIssueResponse`.

Root cause: any 2xx is considered successful and normalization casts missing number/title/url/html_url to 0/empty strings (or coerces invalid values). A 204 or malformed 201 therefore produces a false successful local 201/MCP response, possibly prompting duplicate issue creation or emitting an unsafe link. The existing fixtures have proper 201 status and typed data; no current malformed-success test was observed.

Implementation: require a valid created response (201, positive integer issue number, nonempty string title and valid absolute HTTPS API and browser issue URLs consistent with the configured repository/number and allowed GitHub API/web origins). Respect legitimate configured GitHub Enterprise origins if supported by the existing config; do not invent support. Reject unexpected successful status or malformed/unsafe body with a sanitized GitHubIssueReportingException (502; stable explicit response-invalid/creation-unconfirmed reason). No raw upstream body or credentials. No retry after malformed success, because the remote issue might exist. Preserve existing recognized 400/422 candidate-model fallback only and all connection-failure behavior.

Regression: extend tests/Feature/Api/Frontend/GitHubIssueReportApiTest.php with 204, 201 empty/invalid shape, nonpositive/wrong-type number and unsafe/mismatched link examples; assert non-success response, sanitized error, exactly one upstream request. Cover both plain and Copilot-configured paths and at least one MCP mapping. Retain valid 201 and configured model fallback regressions. No runtime tests executed.

### A10-003

**Enforce shared issue submission budget across HTTP and MCP** — High (external write abuse/cost, not authentication bypass); READY specification held until Wave 2. Evidence at `52c4fccf12fc4ec6ae42b2e7d0ae294713452b99`.

`app/Providers/RateLimitServiceProvider.php` defines a dedicated github-issues limit of 3 per hour per user/IP. `app/Features/GitHubIssues/Routes/api.php` applies it only to HTTP. `routes/ai.php` applies generic admin/member MCP limits, with create-github-issue classified merely as a write (default 30/minute). Both MCP tools directly call the same SubmitGitHubIssueReport action without the dedicated limiter. The same authenticated account can bypass the deliberately lower issue-specific ceiling using MCP; admin and member audience keys are also separate. Existing feedback-ban parity does not address this external side effect.

Implementation: move the issue-specific limit to one canonical, atomic pre-submission boundary shared by the HTTP and both MCP entry points, using the authenticated actor's immutable account ID and one common key (not transport, audience, request ID or client IP for authenticated actors). Enforce existing 3 attempts/hour; do not count one issue multiple times when the internal reporter legitimately retries a rejected model. Count attempts before external I/O so ambiguous upstream outcomes still consume budget. Reject with stable sanitized rate-limit error and HTTP 429/retry metadata where supported; preserve general MCP rate limiting. Remove the duplicate HTTP-only issue limiter or otherwise ensure it is not double-charged; no compatibility aliases. Use a proven atomic limiter/lock strategy compatible with the configured production Redis/cache store; ensure races cannot exceed the budget. Coordinate shared RateLimitServiceProvider and route edits with coordinator and owners 12/14.

Regression: same actor successfully submits via mixed API and member/admin MCP until combined allowance reached; fourth attempt rejected before HTTP client invocation; separate actor unaffected; after expiry allowance resets; ambiguous upstream failure consumes attempt; one logical admin issue with model rejection/fallback consumes one allowance; exercise concurrent attempts using a supported real-driver fixture. Preserve authentication and ban checks before attempts, no new external calls after rejection. No runtime tests executed.

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### Wave 1 checkpoint — GitHubIssues

All 20 files in app/Features/GitHubIssues inspected at `52c4fccf12fc4ec6ae42b2e7d0ae294713452b99`; also examined actual HTTP/MCP routes, RateLimitServiceProvider, MCP provider and API regression fixtures. A10-002 and A10-003 confirmed. Follow up on external reporting privacy contract, MCP schema/validation parity, and generic MCP batch-rate limiting when reviewing their owning sections. No runtime tests executed.

### A10-004 — Require persisted notification preferences before cleanup and success

**Medium · Preference and delivery correctness · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `SaveNotificationPreferencesAction::handle` ignores the base preference save result. `SyncNotificationPreferenceAction::handle` ignores create/save and update outcomes. `SyncSystemEmailDestinationAction::handle` selects the kept destination ID then removes all other email destinations even if the primary row's save is vetoed. `NotificationSettingsService` already owns the account lock and transaction, but silent vetoes allow the transaction to commit partial preference updates or inconsistent destination state.
- Implementation. Require success for each model write before continuing, throw on veto inside the existing account-locked transaction, and only prune destinations after the replacement is persisted. Keep account ID and morph predicates, inactive unverified destinations, current locale and channel normalization, and ordinary initial preference creation. Retain the catalog-bounded family and trigger passes.
- Regression. Simulate a veto after the base preference is updated and a veto during both new and existing email destination writes. Assert aggregate rollback, retention of prior destination, no false success, and ordinary updates still work. Review together with A03-006 for the caller's settings/notification boundary. Runtime verification pending.

### A10-005 — Enforce timeout, redirect blocking, and connection error handling in PushChannel

**Medium · Outbound HTTP security and worker availability · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Communications/EntryPoints/Channels/PushChannel.php::send` (line 101) calls `Http::withToken($credentials)->post($endpoint, ...)` with no request timeout, no `withoutRedirecting()`, and no `try/catch` around transport/connection exceptions. Laravel already supplies default timeouts; explicit bounded transport policy is still warranted. Redirects must not count as delivery or carry credentials to unintended destinations. A single destination transport exception can abort delivery to remaining destinations without recording per-destination failure metadata.
- Implementation. Configure explicit `connectTimeout()` and `timeout()` (e.g. 5s / 10s), chain `withoutRedirecting()`, and catch `ConnectionException` / `RequestException` per destination to record a sanitized failure entry in `$results` before continuing to remaining destinations (still throwing `ChannelDeliveryException` if none delivered).
- Regression. Cover simulated HTTP 302 redirect (rejected without following or leaking bearer token), transport timeout/connection exception on first destination while second succeeds, and all-destinations-failed throwing `ChannelDeliveryException`. Source-confirmed. Runtime verification pending.

Round 4 specification: require a successful provider response (3xx is not delivery), no redirects, sanitized destination metadata and preserved transient retry behavior; do not swallow failures.
