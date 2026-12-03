# Agent 02 — Events reads and entry points

Scope: [file inventory](02.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: not yet signed off. Previous implemented fixes are in [REMEDIATIONS.md](../REMEDIATIONS.md); use [CHANGED_PATHS.tsv](../CHANGED_PATHS.tsv) and [COMMITS.tsv](../COMMITS.tsv) to trace evidence. Historical fixes remain separate from lead-auditor findings.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

### A02-001

**Revalidate current public event state during cached and final card hydration** — High; READY specification held until Wave 2. Evidence at `91eaafaebf62da83e3387d1f12e787b56565f736`.

`app/Features/Events/Queries/EventCardsQuery.php::forIds, fullArraysForIds` queries by ID and whereHas('occurrences') without parent publication, public visibility, status or eligible-occurrence constraints. Discovery's EventSearchService::cachedPage passes cached IDs directly to forIds; EventSearchCacheStore keeps IDs for the default-schedule TTL. TypesenseEventDiscovery::constrainCurrentPublicState already reapplies parent/occurrence eligibility at search hydration; EventScheduleHydrator::constrainCurrentPublicEventState uses the same conditions. The final public card boundary does not, so a stale cached ID (or a publication change between discovery and final hydration) can expose a now-draft/unpublished/unlisted event and its full array, including title/media/metadata. The host Event model has an explicit active scope, not a public-state global scope. PostgresEventDiscovery's filter builder also begins with only whereHas('occurrences'), unlike the Typesense revalidation.

Implementation: centralize/reuse the canonical public parent and eligible-occurrence query constraint at every public search/card rehydration boundary. Require PUBLIC_STATUSES, public parent visibility, non-null published_at and at least one occurrence with PUBLIC_SCHEDULE_STATUSES/PUBLIC_SCHEDULE_VISIBILITIES. Apply the same predicate before selecting database search candidates where appropriate, preserving legitimate public cancelled/rescheduled notices and public occurrence policy. Ensure full-array relation graph does not expose non-public occurrences/sessions. Trace all current EventCards consumers; if an explicitly authorized admin consumer genuinely needs a nonpublic read, use its own authorized boundary, not a bypass flag on public discovery. Keep cache invalidation and Typesense freshness checks as additional protection. Preserve ordering and omit stale IDs; ensure distances/pagination metadata are not misleading (do not fabricate a global exact count from a page). Coordinate with A09-006.

Regression: inject a stale cached page containing an event that is now private/unlisted/draft/unpublished or has only hidden occurrences; public discovery and saved-search execution must omit it, without leaking details. Test direct public card hydration for both payload formats, Postgres/SQLite vs Typesense parity, valid cancelled notice, unrelated visible control, and status/visibility change between ID selection and hydration. Retain existing default-cache and public-schedule tests. No runtime test executed during Wave 1.

No implementation or runtime regression execution during Wave 1.

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### Wave 1 checkpoint — public event discovery hydration (targeted)

Examined EventCardsQuery, EventCards API, EventCardRelationshipProvider, SearchResultRelations, EventListPayloadPresenter, EventScheduleHydrator, EventDiscoveryPageProjector and EventSearchCacheStore; targeted excerpts from Event model, TypesenseEventDiscovery and EventFilterQueryBuilder. A02-001 confirmed. This is a focused review, not sign-off of Events or the large query classes.
