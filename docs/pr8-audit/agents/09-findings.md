# Agent 09 — Discovery, SavedSearches and SlugRedirects

Scope: [file inventory](09.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: Wave 1 findings recorded; independent reconciliation is scope-limited. Wave 1.5 full PostgreSQL baseline passed at `81707b4` (Quality 47158736365); final rollback regression pending fresh CI. Additional SQLite verification waived by owner. Wave 2 remains locked. See the verification ledger and ticket-specific blockers.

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

### A09-003

**Route web saved-search deletion through attribution reversal** — Medium; READY specification held until Wave 2. Evidence at `91eaafaebf62da83e3387d1f12e787b56565f736`.

`app/Features/SavedSearches/EntryPoints/Livewire/Pages/SavedSearchesIndex.php::delete` directly calls SavedSearchCommands::delete. The same page creates searches through CreateSavedSearchWithAttribution, and SavedSearchController::destroy calls DeleteSavedSearchWithAttributionReversal. SavedSearchOutcomeRecorder::reverseDeleted explicitly reverses the business key with saved_search_deleted. Web deletion bypasses that side effect even though the same attributed source is removed; API and web lifecycle differ.

Implementation: resolve the current owner's search through SavedSearchReader::findForOwner (reject absent/foreign IDs), call the existing DeleteSavedSearchWithAttributionReversal contract instead of raw delete, and show success only after it completes. Preserve owner/morph checks and transactional delete+reversal. Inspect other user-facing deletion callers for the same omission; coordinate cross-feature changes, do not automatically reverse account lifecycle cleanup without checking its separate retention contract.

Regression: extend tests/Feature/SavedSearchPageTest.php and existing saved-search attribution tests; a web deletion invokes the same reversal as HTTP, foreign owner/morph cannot cause delete/reversal, a vetoed delete never reverses, and reversal failure rolls deletion back. Verify an attributed outcome is reversed, not just that a row disappears.

No implementation or runtime regression execution during Wave 1.

### A09-004

**Validate web saved-search prefill and preserve canonical filter keys** — Medium; READY specification held until Wave 2. Evidence at `91eaafaebf62da83e3387d1f12e787b56565f736`.

`app/Features/SavedSearches/EntryPoints/Livewire/Pages/SavedSearchesIndex.php::prefillFromRequest, extractRequestFilters, suggestedSubject, suggestedLocation`. Request input is cast directly to string/int before validation (e.g. search[]=x, lat[]=x and nested institution_id arrays), risking array-to-string errors or coerced values during GET mount. The manual filter whitelist also omits valid keys bbox, polygon, starts_on_local_date and reference_author_search listed by SearchFilterKeys::all and accepted by EventSearchFilterRules. This silently drops valid criteria when opening the save-search surface with those keys.

Implementation: use the canonical filter-key list and shared normalization/validation for prefill, with shape checks before casting or label resolution. Preserve valid scalar/list/structured filter semantics, including map geometry and local date, and never silently convert malformed arrays into scalar values. Reject malformed input or safely discard invalid prefill values consistent with the existing search-page contract. Ensure invalid radius/coordinates cannot become fabricated numeric values. Preserve the existing deliberate behavior (tested) that keyword-only searches do not show the create form; do not broaden the feature spec. Keep API/web validation and canonical persisted filters aligned; review reference_author_search normalization rather than introducing a new private filter list.

Regression: tests/Feature/SavedSearchPageTest.php, SavedSearchGeographyValidationTest.php and relevant search rules tests. Authenticated GET with array-valued scalar query/location and nested invalid filters must not 500 or persist fabricated values. Valid starts_on_local_date, reference_author_search, bbox/polygon round-trip from prefill through save and reopen, subject to canonical rules. Keep all existing keyword-only, geo, and invalid-filter tests.

No implementation or runtime regression execution during Wave 1.

### A09-005

**Render saved-search filter labels using the saved search context** — Low; READY specification held until Wave 2. Evidence at `91eaafaebf62da83e3387d1f12e787b56565f736`.

`app/Features/SavedSearches/EntryPoints/Livewire/Pages/SavedSearchesIndex.php::formatCapturedFilters, capturedFilterLabel, capturedFilterValue`. The helper accepts a specific filters array, but state/administrative-area labels use $this->filters from the current create-form prefill instead of the saved record's filters. The scalar formatter casts false to an empty string and returns null before booleanLabel; false-valued filters therefore disappear from chips. This misrepresents saved criteria, especially when viewing searches across countries.

Implementation: pass the filter context being rendered through the label/value helpers; derive country/state/area context from that array. Handle bool false/true before scalar string conversion, preserving translated No/Yes labels and numeric 0. Keep escaped Blade output and existing human-readable label resolution. Do not change stored filters.

Regression: tests/Feature/SavedSearchPageTest.php; saved searches from distinct country/state hierarchies must use their own labels even with a different prefill country; false boolean criterion displays No and remains in reopened query; true displays Yes; existing area and state chips remain correct.

No implementation or runtime regression execution during Wave 1.

### A09-006

**Eliminate redundant event-card hydration during saved-search execution** — Medium; READY specification held until Wave 2. Evidence at `91eaafaebf62da83e3387d1f12e787b56565f736`.

`app/Features/SavedSearches/Services/EventSavedSearchExecutor.php::execute/result` calls EventSearchReader::search/searchNearby/searchNearbyWithQuery, which in EventSearchService::toPage/cachedPage hydrates full card relation graphs through EventCards::forIds. The executor discards those card payloads except their IDs and calls EventCards::fullArraysForIds again. EventCardsQuery confirms both paths load event records and relations. This is two event/relation hydration passes for one saved-search page.

Implementation: use one canonical public search-ID page pipeline preserving normalized filters, selected engine, cache behavior, page/current/total/hasMore semantics, ordering, distances and current-public-state filtering; hydrate the required full response arrays once. Existing searchIds/searchNearbyIds are useful but currently do not carry complete page metadata and bypass default-search cache; do not blindly swap calls and regress those contracts. Coordinate with Agent 02 and A02-001; prefer extending/refactoring the canonical discovery page projection rather than duplicating search logic. Preserve public serialized response shape, signal recording, and page size 20.

Regression: tests/Feature/SavedSearchFeatureBoundaryTest.php and discovery query-budget tests; assert same ordered full payloads, distance values, page metadata, and signal behavior for text/geo/default searches, including later pages and stale hits. Spy on EventCards to show only the needed full-array hydration (no discarded forIds call); use measured SQL query reduction with representative relations. Do not weaken security to reduce queries.

No implementation or runtime regression execution during Wave 1.

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### Wave 1 checkpoint — SlugRedirects

All 33 files in app/Features/SlugRedirects were inspected at `331f1adfa9052a1138c1c64b3a1f71c450c692c8`, including actions, contracts, DTOs, Filament pages/form/table/infolist, middleware, policy, persistence, provider and ownership manifest. Also inspected PublicSlugRegistry and relevant regression test names. A09-002 is a new confirmed finding. Basic contracts and simple isolated operations marked REVIEWED; remaining source files marked IN_PROGRESS until cross-boundary authorization, route visibility, schema/uniqueness and generic admin API paths are checked. No runtime tests executed.

### Wave 1 checkpoint — SavedSearches

All 31 files inspected at `91eaafaebf62da83e3387d1f12e787b56565f736`, including actions, API contracts, snapshot reader, HTTP, Livewire, view, policy, provider, routes and executor. A09-001 previously recorded; A09-003 through A09-006 are additional findings. Examined shared ShareTracking recorder, canonical discovery keys/rules, existing saved-search test contracts and table migration. Keyword-only create-form behavior is deliberately tested and is not a finding. Related event hydration and public-state issue A02-001 tracked separately. Source coverage remains open for cross-feature lifecycle, dependency and end-to-end verification.

### Wave 1.5 source reconciliation

Re-reviewed 5 reopened inventory entries at `7a76c5576e9688bcb4a67e1ffd1fbec4cdd270e8` with exact baseline blob matches. Updated TSV records specific evidence. Runtime verification pending; no Wave 2 ticket claimed.
