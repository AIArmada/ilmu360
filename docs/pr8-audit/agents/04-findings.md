# Agent 04 — Registration, Rewards and Referrals

Scope: [file inventory](04.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: not yet signed off. Previous implemented fixes are in [REMEDIATIONS.md](../REMEDIATIONS.md); use [CHANGED_PATHS.tsv](../CHANGED_PATHS.tsv) and [COMMITS.tsv](../COMMITS.tsv) to trace evidence. No new finding is claimed here at initialization.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### A04-001 — Validate referral revocation IDs before SQL

Severity: Medium. State: READY (held for Wave 2).
Evidence: `app/Features/Referrals/EntryPoints/Livewire/Pages/ReferralMemberIndex.php::revokeInvite` accepts an arbitrary client-controlled string, then supplies it directly to `whereKey` on the referral UUID key. Other host entry points explicitly validate UUIDs; malformed strings can cause a PostgreSQL invalid UUID error instead of a controlled rejection. Ownership predicates are present and must remain.
Implementation: reject malformed identifiers before any referral lookup, using the established host UUID/404 convention. Preserve current user, referrer morph/type and ID predicates and the pending-status/package revoke contract. Do not weaken the package race checks.
Regression: extend `tests/Feature/Referrals/Host/ReferralMemberSurfaceTest.php` with malformed ID, valid nonexistent ID, another referrer's ID and valid owned pending ID; assert controlled errors, no state mutation or SQL lookup for malformed input, and normal successful revoke.

### A04-002 — Bound member referral history retrieval

Severity: Medium (performance). State: READY (held for Wave 2).
Evidence: `ReferralMemberIndex::myInvites` loads every historical invitation with program relation via `get()`, and `resources/views/livewire/pages/dashboard/referral-member-index.blade.php` renders each, including decrypted contact display. Program caps are optional and history spans programs, so render/query/memory costs grow with historical rows. Existing stable ordering is created_at DESC, id DESC.
Implementation: implement bounded Livewire pagination with a dedicated page name and stable deterministic ordering, keep exact referrer ownership filter, eager-load only required program data, render pagination controls and ensure refresh after create/revoke preserves valid page state. Do not truncate history silently. Select page size according to the app's existing dashboard conventions. Assess compound index based on actual package schema before proposing an index; do not modify Commerce as part of this ticket.
Regression: seed more rows than a page across programs and referrers, verify page boundaries and ordering including equal timestamps, no foreign invitations, bounded row retrieval/queries, and normal create/revoke functionality.

### Checkpoint — Referrals

All 13 feature source/manifest files inspected at the current source baseline. Eight local interface, orchestration, job and registration/schema files marked REVIEWED; five action and entry-point files remain IN_PROGRESS pending package contract, reward source and owner-context checks. Also inspected the member view, route references and both host member/landing tests. Two source-level findings documented; no production changes or tests executed.
