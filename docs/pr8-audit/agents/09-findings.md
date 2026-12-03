# Agent 09 — Discovery, SavedSearches and SlugRedirects

Scope: [file inventory](09.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: not yet signed off. Previous implemented fixes are in [REMEDIATIONS.md](../REMEDIATIONS.md); use [CHANGED_PATHS.tsv](../CHANGED_PATHS.tsv) and [COMMITS.tsv](../COMMITS.tsv) to trace evidence. Historical fixes remain separate from lead-auditor findings.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

### A09-001

**Reject vetoed saved-search creation before attribution** — Medium; READY for implementation. Source evidence at `188c4eceb5a7a9d6df4bbb73705820ae7f7a0517`.

`app/Features/SavedSearches/Actions/CreateSavedSearchAction.php` — `handle`

Evidence: handle() calls SavedSearch::query()->create(...) and returns the result without checking persistence. Eloquent create can return a non-persisted model when a creating/saving event returns false. SavedSearchCommands::create then snapshots it; CreateSavedSearchWithAttributionAction::handle immediately records a share outcome in the outer transaction. This is inconsistent with the guarded update/deletion paths. A veto can be reported as success and allow downstream work for a non-existent search.

Implementation: retain the existing account row lock, count limit, normalized attributes and transaction. Assign the created SavedSearch to a variable, require $savedSearch->exists (or use an explicit new model + checked save), and throw RuntimeException on veto before returning. Do not alter the public contract, add retries, or bypass lifecycle events. Confirm any related outcome cannot persist when the creation fails.

Tests: extend tests/Feature/SavedSearchLifecycleActionsTest.php with a scoped creating/saving veto, assert an exception and no persisted search. Exercise the attribution wrapper with a mock/spy or its existing integration fixture: no recordCreated call or persisted attribution on veto. Restore listeners safely in finally. Preserve successful creation and account-limit coverage.

Implementation agent: record commit, commands/results and blockers here. Independent lead-auditor approval is pending.

### A09-002

**Reject vetoed administrative slug redirect creation** — Medium; specification READY, held until Wave 2. Source evidence at `331f1adfa9052a1138c1c64b3a1f71c450c692c8`.

`app/Features/SlugRedirects/Actions/CreateSlugRedirectAction.php` — `handle`

Root cause: the action calls Eloquent create and returns the model key without checking persistence. Eloquent can return a non-persisted instance after a creating/saving event veto. The public SlugRedirectAdministrationService::create contract reports an ID even though no redirect exists; the Filament caller then encounters an avoidable missing-record failure. The automatic RecordSlugRedirectAction already guards persistence and the edit action checks update success.

Implementation: check the created model exists before returning the ID (or use an explicit checked save), throwing RuntimeException on veto. Preserve input preparation, model lifecycle events and existing tracking defaults. Do not add a compatibility path or bypass events.

Regression: extend tests/Feature/SlugRedirectFeatureTest.php using a scoped model creating/saving veto; call the administrative create contract with valid subject and source, expect an explicit persistence failure and no stored redirect. Restore event listeners safely. Preserve normal creation and tracking defaults. No runtime test executed in Wave 1.

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### Wave 1 checkpoint — SlugRedirects

All 33 files in app/Features/SlugRedirects were inspected at `331f1adfa9052a1138c1c64b3a1f71c450c692c8`, including actions, contracts, DTOs, Filament pages/form/table/infolist, middleware, policy, persistence, provider and ownership manifest. Also inspected PublicSlugRegistry and relevant regression test names. A09-002 is a new confirmed finding. Basic contracts and simple isolated operations marked REVIEWED; remaining source files marked IN_PROGRESS until cross-boundary authorization, route visibility, schema/uniqueness and generic admin API paths are checked. No runtime tests executed.
