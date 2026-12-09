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


### Wave 0 — field-level criteria and decision register (audited at 4861d20)

Source anchors: [criteria DTO](https://github.com/AIArmada/ilmu360/blob/4861d20/app/Features/Discovery/Api/Data/EventDiscoveryCriteria.php), [normalizer](https://github.com/AIArmada/ilmu360/blob/4861d20/app/Features/Discovery/Services/EventDiscoveryCriteriaFactory.php), [parent predicates](https://github.com/AIArmada/ilmu360/blob/4861d20/app/Features/Events/Queries/Postgres/EventFilterQueryBuilder.php), [occurrence reader](https://github.com/AIArmada/ilmu360/blob/4861d20/app/Features/Events/Queries/Postgres/EventScheduleOccurrencePaginator.php), [routing](https://github.com/AIArmada/ilmu360/blob/4861d20/app/Features/Discovery/Services/EventSearchService.php). The full normalized `filters` map is authoritative input, not only the two selected DTO subsets. All structured criteria below require PostgreSQL; remote is only a future capability candidate for eligible text relevance, never authoritative for visibility or exact structured predicates. Separate current behavior from approved intended contract; findings are not permission to introduce new API fields or silently change behavior.

| Field(s) | Characterized contract / source behavior | Outstanding evidence or decision |
| --- | --- | --- |
| `search`, `search_include_institutions`, `search_include_persons`, `search_include_references` | Trim text, empty becomes null, max 255, fuzzy eligibility length >=3; related include flags default true. Local matching must require eligible related fields and structured predicates before paging. | Corpus and remote-equivalence proof; explicit false flags and all combinations. |
| `status`, `visibility` | Public predicate fixes allowed root status, public visibility and published_at present; eligible occurrence status and visibility required. Client criteria cannot widen public visibility. | Characterize API handling of explicit status/visibility values rather than infer that these fields narrow all readers. |
| `time_scope`, `starts_after`, `starts_before`, `starts_on_local_date` | Scope default upcoming; effective end >= viewer-now for upcoming, < viewer-now for past, all omits scope restriction on occurrence reader. Date lower bound uses effective end and upper bound uses start; local date uses local day boundaries in UTC. Null occurrence start excluded. | Parent reader uses its primary occurrence and explicit upper-bound branch; cannot assume parity with occurrence grain. Freeze application clock for boundary proof. |
| `timing_mode`, `prayer_time`, `starts_time_from`, `starts_time_until` | Effective occurrence expression takes precedence over event expression; prayer choices OR within filter, anchor/relation or display-label matching; absolute clock-time constraints apply in absolute mode. | Characterize overnight, before/after offsets, Tarawih label, DST, conflicting mode/clock criteria. |
| `country_id`, `state_id`, `city_id`, `area_assignments` | UUIDs, role-to-UUID map; event default venue > selected primary location venue > institution, same address for every geographic condition, primary area assignments. Directory web role semantics separately characterized. | Explicit/orphan default, shared/invalid coordinates, online and hybrid cases; distinguish UI defaults from API defaults. |
| `lat`, `lng`, `radius_km`, `bbox`, `polygon` | Coordinates are latitude/longitude in degrees, PostGIS point order longitude then latitude; spherical distance and radius in km at API edge; factory radius clamp 1–1000. Bounds/polygon normalized before SQL. | Institution API uses its own radius normalization (documented 1–100 default 15); invalid/half-pair and geometry-edge behavior must be verified by entry point. |
| `language_codes`, `event_format`, `age_group`, `event_category_ids` | ANY within one selected list, AND across filter groups; category expands descendants. Format uses delivery_mode, language uses event language relation, age uses audience type. UUID/enum/string validation at factory; selected lists bounded to 50 where enumerated. | Invalid-only and empty-list semantics, category descendants, combined filters. |
| `gender`, `children_allowed`, `is_muslim_only` | Gender audience equality; child friendliness requires audience profile boolean; false Muslim-only currently requires no religion audience row. Null means absent. | Characterize missing audience versus explicit false and mixed audience combinations. |
| `institution_id`, `venue_id` | Institution direct identity; venue identity uses default marker when present, else selected package location. Orphan default still suppresses alternate venue. | Verify status and owner admission of related IDs. |
| `person_ids`, `key_person_roles`, `person_in_charge_ids`, `moderator_ids`, `imam_ids`, `khatib_ids`, `bilal_ids`, `person_in_charge_search`, `person_name_search` | Eligible active/public involvement and eligible linked profile; person_ids means speakers; role-specific ID sets ANY within the role; separately selected role predicates AND; public free-text names supported. | Combined role/name correlation and negative visibility proof beyond existing golden corpus. |
| `domain_tag_ids`, `discipline_tag_ids`, `source_tag_ids`, `issue_tag_ids` | Each taxonomy matches ANY selected term of its own taxonomy; AND across groups. | Distinct taxonomy IDs and empty/invalid input behavior. |
| `reference_ids`, `reference_author_search` | Publicly eligible reference/ancestor and author matching. Explicit IDs and author matches are alternatives within the reference predicate; explicit nonmatching ID filter cannot widen. | Family/author scope and combined-ID semantics across readers. |
| `has_end_time`, `has_event_url`, `has_live_url` | Explicit false and true are distinct; absent null ignores filter; end is nullable, external/streaming links require nonempty URL. | Parent primary occurrence vs schedule occurrence end-time parity. |
| `matching_event_id`, `saved_event_ids`, `going_event_ids`, web `saved_only`, `going_only` | Internal ID restrictions are not capped as UI facets; explicitly empty matching_event_id means no matches. Saved/going IDs originate from user-scoped state; empty selected user lists must not widen. | Verify all callers translate empty selections to no results; owner/user scope bypass prohibited. |
| `sort`, `page`, `per_page` | Majlis time ascending start/effective title/id, past reverses; all uses unified ascending; popular savedBy count descending then chronology; direct relevance prefers occurrence then parent title, fuzzy parent similarity then chronology; distance only when coordinates present, otherwise chronology. Bounded numbered offset, exact counts. | Parent event reader currently orders start/id ascending even on past in applyDatabaseOrdering and uses different relevance ties; characterize and resolve under W1 without changing the approved occurrence contract. |

### Surface-specific web/API mapping

| Surface | Web query state | API or distinct reader | Preserve / verify |
| --- | --- | --- | --- |
| Majlis | search, all listed public event facets, saved_only, going_only, date/time/prayer, lat/lng/radius_km, sort, page; filters_panel is UI state only | EventController index accepts filter map; parent discovery uses EventSearchService and criteria factory; occurrence and parent grain are not interchangeable | Default MY/global selection, page ties, GET and API parameter validation, exact public parent/occurrence scope. |
| Institutions | search, country/state/city/locality, areas, followed_only, directory_seed/cursor, page | InstitutionDirectoryController: search, type, country_id/state_id/city_id, area_assignments, following, near/lat/lng/radius_km, bbox, fields, page/per_page and seed/cursor | Web no-text rank rotation and exact totals, stable continuation, same-address correlation; API supports extra type/spatial criteria. Do not assume web and API identical capabilities. |
| Speakers | search, sort, title_id, language_id, state_id, upcoming_only, followed_only, seed/cursor, page | PersonDirectoryController: search, country/state/city and area filters, gender, following, sort=upcoming, fields, page/per_page and seed/cursor | Web sort=name is not API sort=upcoming; preserve active titles, public upcoming eligibility, default rotation and text order. Characterize name collation and null ordering separately. |
| References | search, followed_only, page | ReferenceDirectoryController: search, following, fields, page/per_page; detail include_family | Browse title/id, direct and fuzzy title/author predicates, family/root/related privacy, no silent substitution of part semantics. |
| Venues | search, country_id, state_id, areas, page | VenueDirectoryQuery additionally accepts venue type, radius, bounds, polygon, distance projection; VenueDirectoryController exposes detail | Public verified root; direct name/id, fuzzy rank; same-address correlation. Distinguish supported query arguments from public URL fields. |

`fields` selects response fields, not result membership. UI navigation and detail endpoints cannot be assumed equivalent to list criteria. Directory rotation is scoped and seed-bound; no claim of snapshot consistency during live mutation. Existing golden corpus and characterization tests remain authoritative evidence where exercised; this register records source-level contracts, explicit asymmetries and outstanding sign-off, not exhaustive semantic test coverage. No acceptance threshold changed.

## Writer inventory — audited starting seams, not an exhaustive consistency proof

[Detailed Wave 0 directory and cross-aggregate trace](public-discovery-wave0-directory-writer-audit.md) records the inspected status/verification, root and selected relation writers and observer timing; full direct callers, deletion/link/media/recurrence materialization, lock order and live reader characterization remain open.

| Domain | Canonical action families to trace | Outstanding consistency checks |
| --- | --- | --- |
| Events | Authoring SyncEventAssociations, Classifications, KeyPeople, Languages, Locations, Organizer, ResourceRelations, Projections and PendingEventProjections; Schedule SaveOccurrence/SaveSession; Scheduling SyncEventSchedule; Lifecycle ApplyEventLifecycleEffects; Discovery RefreshOccurrenceDiscovery and SyncEventSearchIndex; DeleteEvent and RunEventDeletionLifecycle | Commit atomicity, old/new institution/venue/person/reference revisions, cancellation/unpublish, recurrence/session edits, deletion/tombstones, owner transitions |
| Institutions | SaveInstitution/DeleteInstitution, SyncInstitutionNames/Relations/Venues, SyncAddressChangeEffects, SyncInstitutionDirectoryEffects | Address/link removal and owner scope, status/visibility changes, related event fields, former and new relations |
| Persons | SavePerson/DeletePerson, SyncPersonNames/TitleAssignments/Relations/SearchProjection, SyncPersonNameSearch, SyncPersonTitleEffects, SyncPersonDirectoryEffects | Status as well as name changes, related author/speaker visibility, old/new related event and reference effects |
| References | SaveReference/DeleteReference, SyncReferenceContributors/Hierarchy/Relations/SearchIndex, SyncReferenceDirectoryEffects | Author status changes, parent/child visibility, ancestor/descendant changes and related event invalidation |
| Places | SaveVenue/DeleteVenue, SyncVenueRelations/Facilities, SyncVenueDirectoryEffects, SaveSpace/SyncInstitutionSpaces | Old/new address and linked institution, event location precedence, removed links, spatial owner scope |
| Commerce | Pinned canonical events/addressing/persons/references writers and relation lifecycles | Trace transaction boundaries and every delegated write path; no duplicated application writer, no raw joins bypassing package owner scopes |

[Detailed Wave 0 addressing/geography trace](public-discovery-wave0-address-writer-audit.md) records inspected canonical writer methods, observer boundaries, transaction ownership and outstanding bulk/temporal caller coverage. This does not certify all callers or Wave 3 consistency.

[Detailed Wave 0 event/engagement trace](public-discovery-wave0-event-writer-audit.md) covers the named event aggregate and engagement writers, actual package transaction/delegation boundaries and current discovery effects. The application editorial moderation transition internals and root generation boundary are now traced, including approval fan-out and pre-lock conditional checks; direct caller reachability, competing-transition and related-aggregate proofs, recurrence, media and other domain audits remain open.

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

### Additional Wave 0 writer audit coverage

The [directory writer audit](public-discovery-wave0-directory-writer-audit.md) now traces root deletion, pruning, bridge cleanup, contributor replacement and selected admin caller routes; the [event writer audit](public-discovery-wave0-event-writer-audit.md) traces clone action bodies and extension adapters/delegates as specified there. Neither is an exhaustive reachability or transaction consistency certification. Outstanding entries in those documents remain binding; Wave 0 sign-off and Wave 3/5 correctness gates remain distinct.

### Consolidated Wave 0 status

[Quality 48275167464](https://github.com/AIArmada/ilmu360/actions/runs/48275167464) at c826d98 passed all 23 active jobs; one skipped cache-warm job. All 12 shard-service PostgreSQL 19/PostGIS verifiers and their test suites passed. The new final directory result metric is distinct from SQL page-attempt, card-fact and candidate routing measurements, and its added contract/reader tests require current-head CI. The directory and event audit documents now include actual extension deletion delegates, member/contribution/media and seed/import paths, with unresolved caller and operational reachability explicit. No external environment, full four-tier benchmark, live telemetry or semantic sign-off claim.

### Executable criteria normalization coverage

`tests/Feature/SearchFilterRulesTest.php` now enumerates all 41 current `SearchFilterKeys::all()` fields, verifies the explicit test vocabulary equals the production vocabulary and exercises each independently through the canonical immutable criteria builder. Every valid structured criterion forces database filtering even with relevance text; false booleans are not dropped, spatial units/shape normalization and invalid/duplicate list elements are characterized, explicit empty matching-event IDs survive, and internal identity lists are not capped at 50. Plain-text relevance remains capability-eligible only (not a healthy/activated remote route). These tests verify admission and normalization, not every SQL predicate, owner combination or end-to-end sort; existing visibility/timezone/prayer/spatial/golden tests remain distinct evidence. Current CI required.

### Live telemetry proof requirement

A candidate `candidate-telemetry.json` artifact from the current-head persistent-worker diagnostic must have accepted=true and successful independent worker status, with all five surfaces and cache outcomes observed. This covers the browse instrumentation and allowlisted contexts on disposable foundational data, not full mixed/controlled-tier evidence, remote fallback or complete semantic parity. See the benchmark guide for scope.

### Verified focused live evidence

[Focused worker run 48278668292](https://github.com/AIArmada/ilmu360/actions/runs/48278668292/job/148215073844) at 9b0eeaa succeeded, artifact [16269793952](https://github.com/AIArmada/ilmu360/actions/runs/48278668292/artifacts/16269793952). Both worker status files zero; the candidate telemetry validator accepted four schedule observations, one final-result and one page observation for each directory, 20 cache hits and nine resolver-miss attempts, with no missing or invalid recognized contexts. This establishes foundational-data live browse/cache instrumentation. Full four-tier workload, real remote routing, nonempty fact-hydration evidence, external PostgreSQL/PostGIS and exhaustive semantic/writer sign-off remain open. All 12 Pest shards passed on the same candidate; Rector requested two expectation-chain changes, now applied without changing assertions. Latest Quality must pass.

### Inventory completeness safeguards

All Commerce feature manifests are now scanned for relevant ownership claims; registered discovery-related extension slots and their source paths are tracked independently, with manifestless core packages explicitly listed. Quiet/bulk write locations and quoted relevant table-name mutation leads are recorded even beyond the original package selection. These strengthen candidate discovery, not full human review or reachability. Last complete Quality at a15dde7 passed 23/23 active jobs. The new inventory needs a fresh successful pinned-source run; no change to product behavior or performance budgets.

Expanded pinned inventory execution passed at 85fd130: [focused run 48281912463](https://github.com/AIArmada/ilmu360/actions/runs/48281912463/job/148226416588), artifact 16272782471. Commerce 155 feature manifests, 262 relevant writer/resource pairs and 11 extension/slot pairs; app 113 writer/resource pairs. Both worker diagnostics and live telemetry also passed. Source trace now covers bridge link actions, person cleanup leaves, registered cascade driver scope and reference hierarchy locking. Added two bridge rollback tests; verify latest CI. Exhaustive caller/lock/old-new invalidation verification remains open.

### Wave 0 — fixed-clock temporal characterization

Added a public occurrence-reader contract fixture with an explicit frozen UTC instant, five approved/public events, an exact effective-end boundary, a missing end, and viewer timezone changes between Asia/Kuala_Lumpur and UTC. Expected behavior: past excludes the boundary and reverses chronological order; upcoming includes effective end equal to now; all and no-text relevance are ascending; local date matches start, lower date bound matches effective end, upper bound matches start, false has_end_time selects null ends, and absolute overnight range uses a wrap-around OR. Changing viewer timezone changes local date membership but not the absolute upcoming set. This is executable characterization of existing occurrence semantics, not a parent-API parity claim or a new product decision. Latest CI required; preserve any genuine discrepancies as evidence.
