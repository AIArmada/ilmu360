# Agent 02 — Events reads and entry points

Scope: [file inventory](02.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: Wave 1 findings recorded; independent reconciliation is scope-limited. Wave 1.5 full PostgreSQL baseline passed at `81707b4` (Quality 47158736365); final rollback regression pending fresh CI. Additional SQLite verification waived by owner. Wave 2 remains locked. See the verification ledger and ticket-specific blockers.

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

### A02-002 — Enforce holder morph type on public Event pass lookup and avoid redundant full-graph reload on Livewire hydrate

**Medium · Morph isolation and read performance · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Events/EntryPoints/Livewire/Pages/Show.php::syncEngagementStates` checks `$this->event->passes()->whereHas('holder', fn ($q) => $q->where('holder_id', $user->id))->first()` without constraining the holder morph type (`holder_type`). Additionally, `Show::hydrate()` unconditionally invokes `loadEventPage($this->event)`, re-executing 40+ eager-load queries (occurrences, sessions, tickets, seat maps, inventory, references, persons, announcements) on every Livewire action round-trip such as toggling Save or Going.
- Implementation. Constrain the pass holder lookup by canonical user morph type (`holder_type = $user->getMorphClass()`). Avoid reloading the full read-only page graph inside `hydrate()` when handling lightweight engagement actions, or load only the relations needed for the current render.
- Regression. Assert a pass belonging to a different morph type with a colliding ID is not matched as the user's pass, and verify engagement toggle actions stay within a bounded query budget. Source-confirmed. Runtime verification pending.

### A02-003 — Require moderator role in occurrence review action authorization and align ModerationQueue owner scope

**Medium · Authorization and scope consistency · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Events/EntryPoints/Filament/Pages/ModerationQueue.php::canReviewOccurrence` only checks that the authenticated user is not the submission's submitter and omits `static::canAccess()` (`super_admin|admin|moderator` role check). Both `approve_occurrence` and `reject_occurrence` record actions rely solely on `canReviewOccurrence()` for `->authorize(...)`. Furthermore, `getNavigationBadge()` queries `Event::query()->withoutOwnerScope()` while `resolveTabs()` and `getTableQuery()` omit `withoutOwnerScope()`, producing inconsistent counts if an owner scope is active.
- Implementation. Include `static::canAccess()` inside `canReviewOccurrence()` and align `resolveTabs()` / `getTableQuery()` with `withoutOwnerScope()` matching `getNavigationBadge()`.
- Regression. Verify a non-moderator user cannot invoke `approve_occurrence` or `reject_occurrence` even when they are not the submitter, and verify badge and tab counts match under enabled owner scope. Source-confirmed. Runtime verification pending.
