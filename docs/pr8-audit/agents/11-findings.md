# Agent 11 — Contributions, Reports and Moderation

Scope: [file inventory](11.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: Wave 1 findings recorded; independent reconciliation is scope-limited. Wave 1.5 full PostgreSQL baseline passed at `81707b4` (Quality 47158736365); final rollback regression pending fresh CI. Additional SQLite verification waived by owner. Wave 2 remains locked. See the verification ledger and ticket-specific blockers.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### Wave 1 checkpoint — Moderation

All 8 files in app/Features/Moderation inspected at `0b8c3c06b6390d72d0b9f8b4f5124cdf61ce94d6`, including global owner write, actor morph-scoped lifecycle queries, deletion iteration, model relations and bindings. Existing moderation regression names and actor usages inspected. No additional defect promoted yet. Follow up on package owner scope behavior under non-global contexts and whether the event/moderator belongsTo relations can associate a different morph with the same UUID; do not change until caller and contract evidence establishes a defect. No runtime tests run.
### A11-001 — Check report persistence outcomes and validate UUIDs in ReportLifecycle

**Medium · Persistence integrity and SQL safety · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Reports/Persistence/ReportLifecycle.php::persist` and `delete` ignore the boolean return values of `$report->save()` and `$report->delete()`. Since `transition()` delegates to `persist()`, a vetoed model event silently reports a completed status transition or deletion without mutating the database. Additionally, `detachReporter()` and `detachHandler()` query PostgreSQL UUID columns (`reporter_id`, `handled_by`) without `Str::isUuid(...)` guards.
- Implementation. Assert `save()` and `delete()` return `true` (throwing a `RuntimeException` on veto), and return early in `detachReporter()` / `detachHandler()` when the supplied identifier is not a valid UUID.
- Regression. Cover model-veto on `ReportLifecycle::transition` and `delete`, plus malformed non-UUID identifiers in `detachReporter` and `detachHandler` on PostgreSQL. Source-confirmed. Runtime verification pending.
