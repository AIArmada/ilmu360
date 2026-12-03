# Lead audit and delegated implementation handover

Continue existing PR #8 in AIArmada/ilmu360, target refactor, using the current remote PR head.

## Mandatory wave gate

Wave 1 independent review rounds concluded. Owner authorized Wave 1.5 only: correct existing PR baseline regressions, reconcile tracker and verify behavioral CI on exact head. READY remains a prepared Wave 2 specification, not permission to implement. Do not claim general Wave 2 tickets or merge. Full PostgreSQL baseline passed at `81707b4` (Quality 47158736365); final rollback regression requires fresh CI. Additional SQLite verification explicitly waived by the owner, not executed. Release Wave 2 only after the baseline follow-up passes and the owner directs implementation; unresolved external and operational contracts block affected tickets, not unrelated batches. No merge without owner authorization. Wave 3 is independent review and verification.

## Roles

- Lead auditor (the reviewing assistant): inspect actual Ilmu360 code section by section, trace relevant callers and tests, identify confirmed defects, design minimal changes, specify regressions, maintain source review coverage, independently review delivered fixes. Do not spend routine implementation time on changes that can be delegated.
- Implementation agents 01–14: implement only READY tickets in IMPLEMENTATION_QUEUE.md assigned to your scope. Follow the exact specification and tests. Claim a ticket with the coordinator, verify the source still matches the evidence, implement and report commit/test results. Do not independently audit the entire inventory or make speculative architectural changes. If a ticket is stale, ambiguous or blocked, return it to the lead auditor. New possible findings are suggestions, not permission for unrelated edits.
- Agent 15: integrate approved commits, coordinate overlapping files/tests, maintain CI evidence and route failures to the lead auditor for diagnosis. Do not approve your own changes in place of independent review.

Use README.md for coverage semantics, REMEDIATIONS.md for historical fixes and the linked findings files for exact tickets. The scope is Ilmu360 application code and infrastructure; Commerce is checked only at the consumed contract boundaries.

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

## Audit passes — lead auditor only

- Correctness: validate UUIDs before SQL, strict shapes/types, null semantics, boundaries, enums, date/time, stale model state, failed saves/deletes, idempotency, relationship constraints, deterministic order.
- Security/privacy: check actual read/mutation authorization, owner/tenant/morph isolation, IDOR, privilege escalation, unpublished/private data, restoration, mass assignment, XSS/CSRF/SSRF, redirects, traversal, uploads, secrets, exceptions, token expiry and resource limits. Do not expose credentials in findings.
- Transactions/concurrency: lock current aggregates; check duplicate writes, lock order, retry semantics, partial writes, rollback, external effects, queue delivery after commit, media cleanup and monetary/capacity integrity.
- Performance: measure significant issues; inspect N+1, schema queries, hydration, unbounded reads, bind counts, pagination, keyset deletion, indexes and query plans, SQL aggregation, caches, Octane state, jobs, search and external requests. Keep lifecycle events and owner isolation intact.
- Architecture: follow Laravel Dune and existing repository instructions, canonical Commerce APIs, public feature seams and owned-write boundaries. Remove actual obsolete implementations, not legitimate runtime fallbacks. No backward compatibility, legacy code, shims, workarounds, leftovers or backfill. Modify original migrations when required by repository rules; no speculative refactors, relaxed static analysis, unnecessary comments or weakened tests.

## Recording work — lead auditor owns source coverage

The lead auditor records status, reviewed blob and evidence for each path in the TSV. Implementation agents must not mark files reviewed or verified; record ticket execution and test evidence in the findings ledger and queue. Mark all files actually reviewed, including those without findings. Use specific finding IDs such as A03-001 in your own findings file. Include affected paths/symbols, severity, reproducible evidence, root cause, fix commit, regression coverage, observed verification and remaining issues. Record cross-agent changes as requests, not unilateral edits. Add new paths and flag removed paths rather than dropping coverage. Agent 15 reconciles shared test ownership and all inventories on integration.

Regression tests should verify persisted state, isolation, malformed input, replay, rollback and multi-batch boundaries as applicable. Use the existing CI scripts as authoritative; run relevant Pest tests, PHPStan, Rector, Pint, architecture checks and git diff --check where available. Record commands and real pass/fail/blocked outcomes. Do not claim verification without evidence. Do not treat static-only draft CI as final.

## Coordinator

Audit all actual aiarmada/* dependency contracts in COMMERCE.tsv: installed revisions, model and owner-scope config, canonical APIs, service providers, schema, authorization, lifecycle, transactions, no duplicated host capability. Coordinate genuine upstream defects; no unauthorized unrelated repository changes. Integrate in dependency order, review each fix independently, resolve conflicts, reconcile inventory/coverage, and run full CI including real-driver/PostgreSQL tests, all Pest shards, browser smoke, frontend build, architecture/static checks, dependency audits and targeted Commerce tests. Confirm results at the actual final head. Report unresolved blockers and request merge authorization only when completion criteria are satisfied.

## Completion

Every applicable file independently reviewed by the lead auditor, confirmed defects resolved by implementation agents, and regressions independently verified. An implementation agent finishes when its assigned READY tickets are implemented and evidence is delivered, not when its entire file inventory is audited. An agent with limited local tooling still performs source review and fixes, but records the verification blocker. A passing suite is not a guarantee of zero undiscovered defects. The lead auditor continues through the source inventory without manufacturing issues; implementation agents finish their assigned ticket batches.
