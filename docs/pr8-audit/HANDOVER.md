# Parallel audit handover

Continue existing PR #8 in AIArmada/ilmu360, target refactor, using the current remote PR head. The owner wants a comprehensive feature-by-feature audit, actual fixes and regression coverage, not repeated progress prompts. Work aggressively through your entire assigned scope. Read README.md, REMEDIATIONS.md, your agents/NN.tsv inventory and repository AGENTS.md plus applicable rules/skills. Inspect current source, existing tests, relevant historical commits and actual Commerce contracts. The previous fixes are not a complete review.

## Parallel ownership

Use independent worktrees or branches audit/pr8-agent-NN. Each agent modifies only its assigned production paths, its own tracker and coordinated related tests. Agent 15 owns integration, lockfiles, shared tests, cross-scope coordination and final verification. Do not push concurrently to the integration branch, force-push, create separate PRs or merge. Provide commit hashes for integration. Keep PR draft during implementation; avoid triggering full CI per small fix. Reconcile changed paths against the latest head before integrating.

- Agent 01: Events mutations and domain; exact files in agents/01.tsv.
- Agent 02: Events reads and entry points; exact files in agents/02.tsv.
- Agent 03: Identity and Membership; exact files in agents/03.tsv.
- Agent 04: Registration, Rewards and Referrals; exact files in agents/04.tsv.
- Agent 05: ShareTracking, Engagement and Community; exact files in agents/05.tsv.
- Agent 06: Institutions and Persons; exact files in agents/06.tsv.
- Agent 07: Places, Organizations and DonationChannels; exact files in agents/07.tsv.
- Agent 08: References, Inspirations and Prayer; exact files in agents/08.tsv.
- Agent 09: Discovery, SavedSearches and SlugRedirects; exact files in agents/09.tsv.
- Agent 10: Communications, Feedback, GitHubIssues and Ai; exact files in agents/10.tsv.
- Agent 11: Contributions, Reports and Moderation; exact files in agents/11.tsv.
- Agent 12: MCP, API and security infrastructure; exact files in agents/12.tsv.
- Agent 13: Remaining application infrastructure; exact files in agents/13.tsv.
- Agent 14: Frontend, database and deployment; exact files in agents/14.tsv.
- Agent 15: Integration, shared tests and Commerce contracts; exact files in agents/15.tsv.

## Audit passes

- Correctness: validate UUIDs before SQL, strict shapes/types, null semantics, boundaries, enums, date/time, stale model state, failed saves/deletes, idempotency, relationship constraints, deterministic order.
- Security/privacy: check actual read/mutation authorization, owner/tenant/morph isolation, IDOR, privilege escalation, unpublished/private data, restoration, mass assignment, XSS/CSRF/SSRF, redirects, traversal, uploads, secrets, exceptions, token expiry and resource limits. Do not expose credentials in findings.
- Transactions/concurrency: lock current aggregates; check duplicate writes, lock order, retry semantics, partial writes, rollback, external effects, queue delivery after commit, media cleanup and monetary/capacity integrity.
- Performance: measure significant issues; inspect N+1, schema queries, hydration, unbounded reads, bind counts, pagination, keyset deletion, indexes and query plans, SQL aggregation, caches, Octane state, jobs, search and external requests. Keep lifecycle events and owner isolation intact.
- Architecture: follow Laravel Dune and existing repository instructions, canonical Commerce APIs, public feature seams and owned-write boundaries. Remove actual obsolete implementations, not legitimate runtime fallbacks. No backward compatibility, legacy code, shims, workarounds, leftovers or backfill. Modify original migrations when required by repository rules; no speculative refactors, relaxed static analysis, unnecessary comments or weakened tests.

## Recording work

For each path record status, reviewed blob and evidence in your TSV. Mark all files actually reviewed, including those without findings. Use specific finding IDs such as A03-001 in your own findings file. Include affected paths/symbols, severity, reproducible evidence, root cause, fix commit, regression coverage, observed verification and remaining issues. Record cross-agent changes as requests, not unilateral edits. Add new paths and flag removed paths rather than dropping coverage. Agent 15 reconciles shared test ownership and all inventories on integration.

Regression tests should verify persisted state, isolation, malformed input, replay, rollback and multi-batch boundaries as applicable. Use the existing CI scripts as authoritative; run relevant Pest tests, PHPStan, Rector, Pint, architecture checks and git diff --check where available. Record commands and real pass/fail/blocked outcomes. Do not claim verification without evidence. Do not treat static-only draft CI as final.

## Coordinator

Audit all actual aiarmada/* dependency contracts in COMMERCE.tsv: installed revisions, model and owner-scope config, canonical APIs, service providers, schema, authorization, lifecycle, transactions, no duplicated host capability. Coordinate genuine upstream defects; no unauthorized unrelated repository changes. Integrate in dependency order, review each fix independently, resolve conflicts, reconcile inventory/coverage, and run full CI including real-driver/PostgreSQL tests, all Pest shards, browser smoke, frontend build, architecture/static checks, dependency audits and targeted Commerce tests. Confirm results at the actual final head. Report unresolved blockers and request merge authorization only when completion criteria are satisfied.

## Completion

Every assigned applicable file reviewed, confirmed defects resolved and regressions verified. An agent with limited local tooling still performs source review and fixes, but records the verification blocker. A passing suite is not a guarantee of zero undiscovered defects. Do not stop after individual batches or manufacture issues to justify edits.
