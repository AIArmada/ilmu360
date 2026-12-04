# Agent 12 — MCP, API and security infrastructure

Scope: [file inventory](12.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: Wave 1 findings recorded; independent reconciliation is scope-limited. Wave 1.5 full PostgreSQL baseline passed at `81707b4` (Quality 47158736365); final rollback regression pending fresh CI. Additional SQLite verification waived by owner. Wave 2 remains locked. See the verification ledger and ticket-specific blockers.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### A12-001 — Reject ambiguous MCP documentation preflight session identities

Severity: Low (documentation workflow isolation, not an authorization bypass). State: READY (held for Wave 2).
Evidence: `McpDocumentationContext::keys` gathers up to eight distinct session identifiers from client metadata; `McpDocumentationPreflightCacheStore::hasGuideBeenSeen` succeeds when any key is already marked, and `markGuideSeen` writes every key. A request with conflicting session identifiers can mix an acknowledged session and a new session, suppressing the guide injection expected for the new session. Both audiences use the same context logic. Existing `DocumentationMcpSurfaceAccessTest` covers different single-session IDs and account boundaries, not ambiguous simultaneous aliases.
Implementation: use the canonical transport/session identifier when available, otherwise enforce one unambiguous normalized explicit metadata session identity. Allow duplicate equivalent aliases only if they resolve to the same value; reject conflicting values with controlled protocol validation rather than falling back to account-only context. Preserve account and audience isolation, bounded traversal, supported no-session behavior and current guide acknowledgement TTL. Do not treat this advisory mechanism as a substitute for actual tool authorization.
Regression: extend the existing parameterized audience test with a marked session A and unmarked session B supplied simultaneously, ensure no preflight bypass or propagation to B, verify duplicate equivalent identifiers, single IDs, no session, separate accounts and audiences remain correct.

### Checkpoint — MCP feature

Inspected all 24 feature source/manifest files plus the relevant documentation library and existing surface test inventory. Fifteen local files marked REVIEWED, nine IN_PROGRESS pending transport registration/authorization/cache contract checks. One source-level advisory workflow issue documented. No production changes or tests executed.

### A12-002 — Enforce the MCP-only bearer token boundary on HTTP API routes

**High · Credential scope · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Platform/Mcp/McpTokenManager.php::issue` mints a credential with exactly one MCP audience ability. `routes/ai.php` applies audience checks in `EnsureAdminMcpAccess` and `EnsureMemberMcpAccess`. The authenticated HTTP API groups in `routes/api.php` and feature routes, including `app/Features/Identity/Routes/api.php`, rely on `auth:sanctum` alone for the credential boundary. Sanctum's installed guard authenticates a tokenable user without enforcing route abilities. This extends an MCP credential to authenticated API reads and mutations outside its intended audience.
- Implementation. Enforce an API-surface requirement after Sanctum authentication using one shared middleware or equivalent guard boundary. Audit all HTTP groups and optional-auth routes that act on bearer identity. Reject MCP-only personal tokens on the HTTP API, including credential management and account lifecycle endpoints. Preserve supported first-party session and ordinary API bearer access, public anonymous behavior and Passport MCP access. Continue enforcing role/policy and explicit MCP audience on each MCP surface.
- Regression. Use persisted, scoped tokens for positive MCP and negative HTTP API assertions across representative read, write and token-management endpoints. Verify API bearer tokens, browser sessions and Passport MCP flows retain their existing behavior. Reuse the MCP and account-settings feature suites. Coordinate with A03-001 at token issuance. Source-confirmed; runtime verification pending.

### A12-003 — Check the Passport MCP scope before converting the principal

**High · OAuth scope · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `routes/ai.php` accepts Passport via the API guard. The two audience middleware classes resolve `PassportUser` to a separate app `User` before enforcing capabilities. The original Passport access token and scopes are absent from the resolved user. `McpTokenManager::allowsServer` allows a qualifying user with no Sanctum personal token. The advertised Passport scope `mcp:use` is therefore not enforced at either MCP entrance.
- Implementation. Check the original Passport principal's MCP scope before resolving it into the app account. Retain the user role, per-tool policy and explicit Sanctum audience enforcement. Use the same check on both HTTP audiences. Preserve supported browser/session behavior. Coordinate with the complementary HTTP API scope correction in A12-002.
- Regression. For both audiences, cover a valid Passport token scoped for MCP and a valid Passport token lacking that scope. Assert rejection before server dispatch, and retain valid Sanctum-audience and role-denial coverage. Source-confirmed. Runtime verification pending.

### A12-004 — Apply a write budget to OAuth client registration

**Medium · Unauthenticated resource consumption · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. Laravel MCP 1.3.0 registers a public POST via `Mcp::oauthRoutes` in `routes/ai.php`; the registrar does not apply throttling. `app/Platform/Mcp/EntryPoints/Http/OAuthRegisterController.php::__invoke` allocates a persistent Passport client on each accepted request. Its existing body and URI limits constrain one client but do not bound client rows created over time.
- Implementation. Attach a dedicated network-identity limiter to the canonical public registration route, before validation and database writes. Use the trusted proxy boundary and an atomic configured cache-backed limiter. Preserve discovery metadata, PKCE clients, Laravel's error format and legitimate first-time registration. Keep scope validation coordinated with A12-003.
- Regression. Confirm allowed registrations complete, over-budget requests create no client and receive a retryable rate limit response, different client networks use independent budgets, and expiry restores valid registration. Retain current URI-list validation tests. Runtime verification pending. [Pinned registrar](https://github.com/laravel/mcp/blob/v1.3.0/src/Server/Registrar.php)

### Wave 1.5 source reconciliation

Re-reviewed 9 reopened inventory entries at `7a76c5576e9688bcb4a67e1ffd1fbec4cdd270e8` with exact baseline blob matches. Updated TSV records specific evidence. Runtime verification pending; no Wave 2 ticket claimed.
