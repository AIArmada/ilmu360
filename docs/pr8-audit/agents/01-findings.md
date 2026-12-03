# Agent 01 — Events mutations and domain

Scope: [file inventory](01.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: not yet signed off. Previous implemented fixes are in [REMEDIATIONS.md](../REMEDIATIONS.md); use [CHANGED_PATHS.tsv](../CHANGED_PATHS.tsv) and [COMMITS.tsv](../COMMITS.tsv) to trace evidence. No new finding is claimed here at initialization.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### A01-001 — Restore event ownership through the correct account lifecycle scope

**High · Owner isolation and restoration · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Events/Actions/Account/CaptureEventAccountOwnershipAction.php::handle` selects the departing account's event-owner tuple under ambient owner scope. `bootstrap/app.php` applies explicit global context to web requests, and the canonical global scope restricts queries to both owner columns null when enabled. The same tuple can then be detached by `DetachEventAccountOwnershipAction`, which explicitly enters the user's owner context, without having been captured. `RestoreEventAccountOwnershipAction::handle` enters user scope while requiring both owner columns null. With global inclusion disabled, the restore query cannot see the ownerless rows even when the snapshot contains their IDs.
- Implementation. Use the configured event owner columns and an explicit account-specific owner context for capture and detachment. Restore through the canonical global-only query with exact captured IDs, both owner columns null and a row lock before reassignment. Preserve the initiating account lock, strict morph identity, deterministic order, no takeover of reassigned rows and existing event-submission retention semantics.
- Regression. Extend the account lifecycle tests with owner scoping enabled and include-global disabled. Exercise authenticated account deletion in global request context, restore from the snapshot, and verify another owner's rows and events assigned during the deleted interval are untouched. Preserve unscoped behavior. Runtime verification pending.
