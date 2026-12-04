# Agent 06 — Institutions and Persons

Scope: [file inventory](06.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: Wave 1 findings recorded; independent reconciliation is scope-limited. Wave 1.5 full PostgreSQL baseline passed at `81707b4` (Quality 47158736365); final rollback regression pending fresh CI. Additional SQLite verification waived by owner. Wave 2 remains locked. See the verification ledger and ticket-specific blockers.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### A06-001 — Check Eloquent persistence outcomes in Institutions and Persons mutation actions

**Medium · Persistence integrity · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Institutions/Actions/ApplyInstitutionContributionAction.php::handle`, `app/Features/Persons/Actions/ApplyPersonContributionAction.php::handle`, `app/Features/Persons/Actions/DeletePersonAction.php::handle`, and `app/Features/Persons/Actions/SyncPersonTitleAssignmentsAction.php::handle` discard the boolean return values of `$institution->save()`, `$person->save()`, `$person->delete()`, and `$assignment->update($attributes)`. When a model lifecycle event vetoes persistence, downstream name/relation/slug sync or callers proceed and report success while the primary record was not updated or deleted.
- Implementation. Assert every `save()`, `update()`, and `delete()` returns `true` (throwing a `RuntimeException` inside the owning transaction to roll back on veto). Ensure `ApplyInstitutionContributionAction` and `ApplyPersonContributionAction` execute their primary save and relation/name/slug syncs atomically.
- Regression. Add model-veto tests for `ApplyInstitutionContributionAction`, `ApplyPersonContributionAction`, `DeletePersonAction`, and `SyncPersonTitleAssignmentsAction` asserting exception propagation and unchanged persisted state. Source-confirmed. Runtime verification pending.
