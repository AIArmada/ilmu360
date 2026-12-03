# Agent 12 — MCP, API and security infrastructure

Scope: [file inventory](12.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: not yet signed off. Previous implemented fixes are in [REMEDIATIONS.md](../REMEDIATIONS.md); use [CHANGED_PATHS.tsv](../CHANGED_PATHS.tsv) and [COMMITS.tsv](../COMMITS.tsv) to trace evidence. No new finding is claimed here at initialization.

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
