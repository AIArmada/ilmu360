# Public discovery release evidence and outstanding gates

This document supplements the approved modernization plan, not replaces its acceptance criteria. All statements below distinguish inspected source or committed implementation from measured behavior. Every gate remains open until its evidence is attached to the PR.

## Wave 0: criteria and authoritative reader matrix

| Surface | Current criteria and routing | Remaining proof |
| --- | --- | --- |
| Majlis occurrence schedule | PostgreSQL; event text, chronological/relevance/popularity/distance, explicit temporal window and viewer time, prayer-time, public parent and occurrence, geography and related filters | Multilingual recall, prayer-time and location precedence across all combinations, actual query plans, exact count/pagination budgets |
| Event parent API | Canonical criteria factory sends structured, non-relevance, spatial, and owner-scoped requests to PostgreSQL. Plain text relevance remains a remote candidate only | Exact parent and related-field visibility, consumed-candidate continuation, restart under stale hits, per-collection readiness |
| Institutions | Country/state/city/locality and area role filters; followed-only and PostgreSQL text use local predicates before ranking/pagination | Same-address correlation and owner scopes, unfiltered ranking/rotation, bounded deep pages |
| Speakers | Title, language, state, upcoming and followed filters, name ordering; PostgreSQL text uses local predicates; upcoming filter uses correlated SQL | Public occurrence equivalence, exposure rotation, remaining remote candidate paths, multilingual ranking |
| References | Followed-only/PostgreSQL text ranked in SQL; reference family facts; remote relevance remains separately gated | Hierarchy expansion, relation privacy, deep-page limits, multilingual transliteration |
| Venues | Venue type and geography scope before ranking; local SQL authoritative for direct and fuzzy results | Same-address correlation, spatial accuracy, multilingual recall and execution plans |

Canonical event filter groups (see `EventDiscoveryCriteriaFactory` and the actual PostgreSQL predicates): eligibility/status/visibility; time/date/prayer/timezone; location and area assignment, bbox/polygon/radius; format, gender, age and booleans; category/domain/discipline/source/issue tags; institutions, venues, persons, references, language and role-specific people; optional text-inclusion flags. Internal matching/saved/going ID restrictions must never be silently truncated as if they were user-selected facets. Current text cap is 255 characters, per-page cap 50, explicit selected facet cap 50, radius 1–1000 km. These are admission policies, not measured latency guarantees. This inventory is not a signed-off per-filter parity contract.

### Occurrence sort and location contract (source inspection; verification pending)

| Criteria | SQL behavior to preserve |
| --- | --- |
| Upcoming / past / all | Effective end against the current instant; all omits that temporal restriction; null start times excluded. |
| Date window | Effective end lower bound and start upper bound; viewer timezone controls local date conversion. |
| Time | Start, effective title, stable identifier; past reverses chronological order. |
| Popular | Event saves descending with chronological tie-break. |
| Relevance | Direct occurrence/parent title match precedence; fuzzy parent-title similarity, then deterministic chronological ties. |
| Distance | Spherical distance within validated coordinates and radius; deterministic ordering. |
| Geography | Event location precedence: default venue, selected primary location venue, then institution. Every requested role/area pair must match the same address, and event assignments must be primary. Web institution/venue predicates retain their existing nonprimary-assignment semantics; API package semantics are separately characterized. |
| Directory rotation | Bounded upper range and conditional lower range with deterministic ring sort and stable seed, exact totals, and shared batched eager loading after selection. Offset admission is 10000 by default; larger numbered requests return 422 and accessible last page is reported. Indexed range execution is a measured component experiment, not yet an accepted production optimization. Rotated institution/person API continuation now has authenticated scope-bound keyset tokens beyond the numbered offset budget; web continuation now uses the same scope-bound mechanism; latest-head regression and measured index-backed traversal remain outstanding. |

Verify every public/owner eligibility combination, time and prayer boundary, spatial precedence, multi-area combination, rank tie, and deep-page limit before treating this as an accepted contract.

## Writer inventory — audited starting seams, not an exhaustive consistency proof

| Domain | Canonical action families to trace | Outstanding consistency checks |
| --- | --- | --- |
| Events | Authoring SyncEventAssociations, Classifications, KeyPeople, Languages, Locations, Organizer, ResourceRelations, Projections and PendingEventProjections; Schedule SaveOccurrence/SaveSession; Scheduling SyncEventSchedule; Lifecycle ApplyEventLifecycleEffects; Discovery RefreshOccurrenceDiscovery and SyncEventSearchIndex; DeleteEvent and RunEventDeletionLifecycle | Commit atomicity, old/new institution/venue/person/reference revisions, cancellation/unpublish, recurrence/session edits, deletion/tombstones, owner transitions |
| Institutions | SaveInstitution/DeleteInstitution, SyncInstitutionNames/Relations/Venues, SyncAddressChangeEffects, SyncInstitutionDirectoryEffects | Address/link removal and owner scope, status/visibility changes, related event fields, former and new relations |
| Persons | SavePerson/DeletePerson, SyncPersonNames/TitleAssignments/Relations/SearchProjection, SyncPersonNameSearch, SyncPersonTitleEffects, SyncPersonDirectoryEffects | Status as well as name changes, related author/speaker visibility, old/new related event and reference effects |
| References | SaveReference/DeleteReference, SyncReferenceContributors/Hierarchy/Relations/SearchIndex, SyncReferenceDirectoryEffects | Author status changes, parent/child visibility, ancestor/descendant changes and related event invalidation |
| Places | SaveVenue/DeleteVenue, SyncVenueRelations/Facilities, SyncVenueDirectoryEffects, SaveSpace/SyncInstitutionSpaces | Old/new address and linked institution, event location precedence, removed links, spatial owner scope |
| Commerce | Pinned canonical events/addressing/persons/references writers and relation lifecycles | Trace transaction boundaries and every delegated write path; no duplicated application writer, no raw joins bypassing package owner scopes |

The application effect actions already provide cache and Scout synchronization seams; they are not a durable transactional outbox. Reference/person status propagation and failed invalidation recovery in particular require source-level and integration proof. Audit actual calls, including package APIs, bulk updates, imports, and deletions, before signing off this inventory.

## Wave 4: projection decision

**Decision: not yet selected.** Do not create a flat or hybrid projection, generated rank column, or speculative companion index until normalized PostgreSQL is measured.

1. Run `php artisan discovery:verify-database` on every required PG19/PostGIS environment and a restored backup.
2. Build the approved baseline/growth/scale/stress fixture datasets on disposable infrastructure only. Record actual table counts, skew, hardware, pool and worker configuration. Use the retained HTTP runner and actual query/plan instrumentation; synthetic targets are not measurements.
3. Measure all five surfaces at every tier with Typesense disabled, Redis warm and cold, realistic read/write concurrency, and verify correctness against the contract. Attach raw machine-readable results, `EXPLAIN (ANALYZE, BUFFERS)` plans, temp spills, memory and write costs.
4. If normalized queries meet all approved budgets, retain them without projection schema. Otherwise compare the smallest justified hybrid/flat alternative, including concurrency, revision-safe writes, initialization and failure recovery, before approving one.
5. Only propose Commerce changes with package-specific plans and write-cost measurements. Do not remove package owner or same-address semantics to get a faster plan.

## Wave 5: activation prerequisites

The existing cached health observation is not collection readiness. Keep production discovery on PostgreSQL until the approved per-surface provider, five versioned collections, outbox/revision handling, schema/lag probes, deadline/circuit breaker, scoped keys, stale-candidate restart and alias cutover are implemented and tested. Validate actual SDK retry behavior despite zero-retry configuration. Run healthy/degraded/disabled and compounded Typesense-down/Redis-cold load tests. Never infer exact public counts from an unverified index.

## Wave 6: release rehearsal (not executed)

1. Record candidate commit, base and Commerce pin, required config, fixture/benchmark hashes, approved decision, passing quality/architecture/tests and browser evidence. Run all 24 acceptance gates and amendments from the plan.
2. Build Vite assets, verify compressed public JS/CSS and browser navigation/auth/filter accessibility. Check public routes do not receive workspace-only Filament bundles after their dependencies are removed.
3. Verify database-only operation and outage behavior. If a derived projection won, use the validated initialization procedure, compare source/derived parity, verify visibility and concurrent revisions. No historical source-data backfill.
4. Establish dashboards and alerts for selection/hydration, routing/fallback and zero results, cache generations/failures, Redis eviction, PG pool saturation, and (only when applicable) outbox depth, age, lag and failed jobs. Verify privacy at application, browser tracker, and infrastructure logging boundaries.
5. Rehearse release rollback in isolated staging: stop new acceleration traffic; restore the last approved release and matching built assets/config; reload workers; invalidate affected discovery generations; verify all five surfaces against authoritative PostgreSQL, including stale/private data and owner scope. If alias activation is applicable, rehearse the approved alias rollback without dropping documents or modifying source history. Record actual restoration time and errors. A procedure is not evidence of a successful rehearsal.
6. Request explicit release/merge authorization only after the appropriate milestone gates pass. No production writes, provisioning, deployment or merge are authorized by this runbook.

## Latest Wave 0–3 evidence

See the living implementation ledger for the 48078988339 artifact measurements and passing full Quality at `8d48d42` (48132106030). Majlis parent eligibility now joins directly to the occurrence selection; default cache admission ignores text-only flags when there is no text. The filter panel uses local visibility and results are isolated in one partial; independent facets use a bounded explicit apply action, while geography remains reactive. Author status/name updates bump reference generations synchronously, with nested-transaction rollback coverage awaiting verification. These are implementation changes, not accepted gates. Re-run full Quality and benchmark at current head. External environments, full-scale Octane traffic, deep continuation, full browser request/payload/latency measurement, writer coverage, time-aware per-entity caches and subsystem failure gates remain open.

Synthetic PG19/PostGIS backup/restore and Redis interruption recovery passed on baseline job 147745091584 (artifact 16208325241); this does not establish external environment readiness. Pinned writer inventory was generated in the same job. The Octane startup and rank SQL traversal defects are corrected in the subsequent revision; repeat execution is mandatory.

Rank component traversal is verified at all four tiers in run 48144953394. Production adoption remains undecided because matched status updates show material overhead and the real mixed Octane workload fails at first request for both revisions. All application test shards and static analysis passed at `6e9c0b5` except one Pint formatting violation, corrected in the next revision; aggregate Quality remains gated.

Application head e72c23e passed all 12 Pest shards and static/browser/integration/seeder checks in [Quality 48173384940](https://github.com/AIArmada/ilmu360/actions/runs/48173384940); historical timing refresh was still executing. Growth matched comparisons on older source were incomplete on both revisions. New controlled cold/repeated origin TTFB workflow is independent of mixed-load comparisons and retains the original 100/250ms thresholds; its real measurement is pending. Herd, staging, production, complete writer atomicity, and full latency gates remain open.
