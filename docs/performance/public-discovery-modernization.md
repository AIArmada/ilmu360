# AIArmada/ilmu360 — Frontend Loading, Query, Search, Filter & Sort Implementation Plan (v2.1)

**Repository:** `AIArmada/ilmu360` (`refactor` @ `db90f269864c2eb9a2fb134d4e4a82ebe065f5ac`)  
**Companion Packages:** `AIArmada/commerce` (`vendor/aiarmada/*`)  
**Status:** v2.1 Finalized Implementation Plan (all v2 audit findings `R1`–`R18` resolved)  

---

## 1. Guiding Principles & Non-Negotiable Constraints

1. **Do less work first; cache and project only what benchmarks prove necessary.** Correct SQL/PHP defects and trim public frontend bloat before committing to persistent read projections. PostgreSQL projections in Wave 4 are **genuinely optional**—adopted only if optimized normalized queries fail to meet latency/scale budgets (`R1`).
2. **PostgreSQL 19 is the authoritative discovery engine.** Typesense is not yet deployed in production and, once deployed, acts strictly as a **capability-based accelerator** (full-text and typo-tolerant workloads) when both healthy and collection-ready—never an unconditional primary for structured/chronological queries.
3. **Correctness, public visibility, and owner isolation outrank speed.** No projection, Redis cache, or Typesense document may become the final authorization decision. Visibility must be enforced at **both** root-record hydration (`EventScheduleHydrator.php:87–107`) **and** related searchable-field level (`R4`). No `OwnerContext::setForRequest(null)` or `withoutGlobalScope(OwnerScope::class)` in `app/`.
4. **Hard cutover, no backward compatibility, no legacy, no leftovers, no backfill.** Replace each runtime path atomically with its callers, tests, configuration and bindings. Delete superseded implementations in the same slice; no adapters for old contracts, old cache keys, dual reads/writes, compatibility flags, or historical data updates. Retain reusable benchmarks and regression tests, not rejected experiments.
5. **Octane worker safety.** Every cache, resolver, circuit breaker, request-memo store (`DiscoveryCache::resetRequestMemo()`), and PostgreSQL session setting (e.g., `pg_trgm.word_similarity_threshold` via `SET LOCAL` inside a transaction) must isolate strictly to a single request with zero cross-request leakage (`R9`).
6. **Strict Dune & `AIArmada/commerce` boundaries.** All new projectors and query services must respect `app/Features/*/Api` boundaries. `AIArmada/commerce` PRs contain only generic, owner-scope-verified optimizations justified by package contracts; all `ilmu360`-specific discovery concepts stay in `ilmu360`.
7. **Existing deployed indexes (do not duplicate):**
   - `2026_11_23_000001_add_public_directory_performance_indexes.php`: `events (status, visibility, published_at)`, `references (record_kind, status, published_at, title)`, `event_references (referenceable_type, referenceable_id, event_id)`, `persons (speaker_status, status, is_featured, order_column)`.
   - `2026_11_25_000001_add_discovery_search_performance_indexes.php`: `pg_trgm` GIN on `lower(events.title)`, `lower(persons.searchable_name)`, `lower(references.title)`, `lower(venues.name)`; B-tree on `event_involvements (updated_at)` and `event_time_expressions (event_id, anchor_type)` / `(event_occurrence_id, anchor_type)`.

---

## 2. Verified Bottlenecks & Canonical Semantic Contracts

### 2.1 Confirmed Source-Level Defects & Bottlenecks

| ID | Location | Verified Issue |
| :--- | :--- | :--- |
| **B1** | `EventFilterQueryBuilder.php:1098–1184`, `Events/Index.php:342` | Default Malaysia `country_id` triggers a 3-branch `OR` of nested correlated `EXISTS`/`NOT EXISTS` subqueries across `addresses`, `addressables`, `address_area_assignments`, `event_locations`, and `venues`. |
| **B2** | `PublicScheduleDiscoveryService.php:83–209`, `EventFilterQueryBuilder.php:712–820, 924–933` | Unbounded `collectSearchFacts()` loops in 100-row batches into PHP memory on fallback & nearby queries; fuzzy search streams rows via `->cursor()` and scores in PHP; direct search runs multi-table `ILIKE` + 3 synchronous lookup queries. |
| **B3 + B14** | `PostgresEventDiscovery.php:116–124`, `PublicScheduleDiscoveryService.php:309–323` | `$sort` (`popular`, `relevance`) is dropped in `PostgresEventDiscovery::paginatePublicScheduleOccurrences()` **and** unimplemented in `PublicScheduleDiscoveryService::sortLeaves()`. |
| **B4** | `Institution.php:648–655`, `Person.php:721–728` | `publicDirectoryOrder()` sorts by runtime `substr(replace(cast(id as text), '-', ''), $offset, 32)`. Because `HasUuids` generates time-ordered UUIDv7, this is both an unindexable full-table filesort and skewed toward creation time on low offsets. |
| **B5** | `*DirectoryQuery.php`, `EventScheduleOccurrencePaginator.php:151` | `COUNT(*) OVER ()` prevents PostgreSQL `LIMIT 12` early-exit on indexed browse queries. |
| **B6** | `EventHomepageAndCollectionQueries.php:727–782, 1393–1583`, `PersonDirectoryQuery.php:401` | Uncached cross-domain card-fact queries (`personDirectoryFacts` runs 2 joins; `referenceDirectoryFacts` aggregates occurrences in PHP loops); `upcoming_only` injects `upcomingSpeakerPersonIds()` as a giant `WHERE IN (...)` bind array. |
| **B7 + B8** | `InstitutionDirectoryQuery.php:86–118`, `CachedSearchHealthCheck.php:30–38`, `TypesenseHealthProbe.php:14–18` | Auto-default `country=malaysia` bypasses Typesense on `/institusi`; request-path health probe blocks a live request for 1,000 ms every 30s when Typesense is configured but unavailable. |
| **B9** | `PublicScheduleDiscoveryService.php:220–302` | Default schedule cache covers only page 1 `sort=time` with 1-minute key churn and per-timezone fragmentation. |
| **B10 + B11** | `layouts/app.blade.php:110, 210`, `Events/Index.php` (2,263 lines), `EventFilters.php`, `persons/⚡index.blade.php:705` | Public layout ships `@filamentStyles`, 7 `@filamentScripts` bundles, and `@livewire('notifications')`; `/majlis` and `/` mount `HasForms` with 25+ `->live()` inputs and duplicated `$filterData`; `persons/⚡index.blade.php:705` renders an unused `<x-filament-actions::modals />`. (`$this->scheduleItems` is `#[Computed]` + memoized at `Index.php:1591–1596`, so dual view reads do not double-query, but moving it strictly inside the results boundary is still required.) |
| **B12 + B13** | `layouts/app.blade.php:134–153, 337`, `partials/font-links.blade.php`, `components/home/⚡stats.blade.php:12` | Authenticated layout runs 3 synchronous queries per navigation (`MembershipDirectory`, `SocialAccounts`, `NotificationBell`); Google Fonts loads 3 full variable families render-blockingly; `home.stats` runs a `#[Lazy]` roundtrip. |

### 2.2 Mandatory Semantic Contracts (Preserved Across All Waves)

1. **Tiered Engine Parity Contract:**
   - *Exact parity (mandatory):* Public eligibility (root + related searchable fields), owner isolation, all structured filters, and deterministic sorts.
   - *Measurable equivalence (verified by corpus):* Full-text and typo-tolerant ranking across PostgreSQL and Typesense.
2. **Complete Canonical Sort Contract (`R12`):**

| Sort | Exact Contract & Edge-Case Behavior |
| :--- | :--- |
| `time` (`upcoming`) | `starts_at ASC NULLS LAST, effective_title ASC, occurrence_id ASC` (or approved `starts_at ASC, occurrence_id ASC`). |
| `time` (`past`) | `starts_at DESC NULLS LAST, effective_title DESC, occurrence_id DESC`. |
| `time` (`all`) | Explicitly defined: upcoming occurrences first (`starts_at >= now()` ascending) or unified chronological (`starts_at ASC`) — lock in Wave 0 characterization tests and enforce identically across all paths. |
| `popular` | Authoritative event `saves_count DESC`, then chronological tie-breaker. **Routed to PostgreSQL** (avoiding async Typesense popularity parity drift unless eventual consistency is explicitly approved for Typesense). |
| `relevance` | Text match rank `DESC`, then chronological tie-breaker. When search text is empty/whitespace, falls back deterministically to `time`. |
| `distance` | Consistent **spherical distance `ASC`** (matching PostGIS `<->` KNN with documented meter precision), then chronological tie-breaker. When user coordinates are absent, falls back deterministically to `time`; records without coordinates sort `NULLS LAST` (excluded from bounded radius searches). |
| `name` | Deterministic ICU/UTF-8 collation `ORDER BY name ASC, id ASC` (directories). |

3. **Timezone & Temporal Semantics:**
   - `starts_time_from` / `starts_time_until` evaluate in the **viewer's resolved timezone** (`EventScheduleOccurrencePaginator.php:413–414`). Preserve unless product explicitly approves changing to event-local time.
   - "Upcoming" is derived from `effective_end_at >= now()`, never permanently materialized as a static Boolean.
4. **Location Precedence, Multi-Location Geo & Role Semantics (`R5`):**
   - Preserve exact precedence from `EventFilterQueryBuilder.php:1098–1184`: explicit `default_venue_id` suppresses package location and institution fallback; primary package location with venue suppresses institution fallback; institution fallback applies only when neither exists.
   - Explicitly define multi-location nearby precedence: occurrence-level public physical location overrides event-level primary location; session-level locations qualify only if explicitly enabled by product contract; online-only events are excluded from nearby radius searches; hybrid events qualify via their physical location.
   - Preserve role-specific area matching (`role:area_id` pairs) and same-address correlation.
5. **Prayer-Time Override Semantics:**
   - Preserve occurrence-level `EventTimeExpression` overriding event-level defaults, `timing_mode` (`absolute` vs `prayer_relative`), `anchor_code`, `before`/`after` relation, and display-label matching (`EventScheduleOccurrencePaginator.php:293–404`).
6. **Field-Level Visibility, Hydration Revalidation & Pagination Continuation (`R3`, `R4`):**
   - Public eligibility applies to **both** root records and related searchable entities (sessions, speakers/persons, institutions, references). If a related record becomes private while its parent event remains public, immediately invalidate/re-project affected documents so stale index hits cannot match private related text.
   - When remote search hits contain stale records:
     - *0 stale hits:* return normally.
     - *Small stale drop:* bounded refill (max 2 fetches) tracking **consumed candidate offset/cursor** so page `N+1` starts after the last consumed candidate (eliminating page-boundary duplicates).
     - *Material inconsistency (e.g., > 20% dropped or refill exhausted):* restart the query cleanly on PostgreSQL and alert/degrade Typesense readiness for that surface.
     - Never present Typesense's raw `found` count as an authoritative exact public count without validation.
7. **Request Safety & SEO Guardrails:**
   - Enforce server-side caps on search query length (≤ 255 chars), nearby radius (1–1000 km), page size (≤ 50), and filter array cardinality.
   - Preserve canonical URLs, crawler-safe pagination links, and `noindex` policy for deep/multi-facet search combinations.
   - Never log raw personal search terms in application/telemetry logs (log normalized metrics, zero-result flags, and latency buckets instead).

---

## 3. Seven-Wave Implementation Plan

### Wave 0 — Baseline Measurement, PostGIS Verification, Instrumentation & Contracts
**Status:** Ready to start immediately  
**Schema Changes:** None.

1. **PG19 PostGIS Provisioning & Compatibility Verification (`R17`):**
   - Verify PostgreSQL 19-compatible `postgis` extension installation, `ST_DWithin` / spherical `<->` KNN behavior, and `config('addressing.features.spatial.postgis') === true` across **local Herd, CI PG19 shards, staging, production, and backup/restore** environments before Wave 1 depends on PostGIS. Keep PostGIS optional for unrelated `AIArmada/commerce` consumers.
2. **Repeatable 4-Tier Synthetic Benchmark Suite:**
   - Document hardware, Postgres memory/pool settings, Octane worker concurrency, and workload mix (read/write ratio).
   - Seed skewed realistic distributions (recurring weekly events, popular speakers, dense Klang Valley vs rural areas, missing geocodes, large reference families, accumulated historical occurrences):
     - **Baseline:** 10k events / 50k occurrences / 10k institutions / 5k persons
     - **Growth:** 50k / 250k / 25k / 25k
     - **Scale:** 200k / 1M / 50k / 100k
     - **Stress:** 1M / 5M / 100k / 250k
   - Capture `EXPLAIN (ANALYZE, BUFFERS)`, selection latency, hydration latency, DB connection pool usage, and PHP memory across **all 5 surfaces** (`/majlis`, `/institusi`, `/penceramah`, `/rujukan`, `/tempat`).
3. **Three-Tier Search & Discovery Test Suite (`R10`):**
   - **Characterization tests:** Record current behavior accurately (capturing existing search/sort defects as baseline evidence).
   - **Semantic contract tests:** Lock intended public visibility, owner isolation, timezone, location precedence, and prayer-time contracts.
   - **Target-quality tests (multilingual corpus):** Golden recall assertions for Malay topics (`kuliah maghrib`), partial names (`ust azhar`), typos (`magrib`), Arabic (`تفسير`), Jawi (`مجليس علمو`), abbreviations (`masjid seksyen 7`), and book transliterations (`Riyadhus Salihin` / `Riyad al-Salihin`) — allowed to expose baseline failures in Wave 0 and turned green in Wave 1.
4. **Early Observability & Canonical Writer Inventory (`R18`):**
   - Instrument discovery selection latency, hydration latency, engine selected, fallback rate, and zero-result rate starting in Wave 0 (privacy-safe: no raw PII search strings).
   - Enumerate every canonical write path across `ilmu360` and `commerce` packages; verify `DiscoveryCache::resetRequestMemo()` on Octane `RequestTerminated`.

**Exit Gate:** PG19 PostGIS verified across all environments, reproducible 4-tier baseline captured, instrumentation live, and canonical filter/sort contract signed off.

---

### Wave 1 — Correctness, Zero-Probe Fallback & PostgreSQL Query Remediation
**Schema Changes:** Additive-only if proven by Wave 0 (e.g., `discovery_rank` column/index).

1. **Eliminate Synchronous Request-Path Health Probes Immediately (`R18`):**
   - Remove all synchronous `TypesenseHealthProbe` network calls from HTTP request paths in `CachedSearchHealthCheck` / `ScoutSearchEngineResolver`.
   - When `DISCOVERY_SEARCH_DRIVER` is not `typesense` or `TYPESENSE_HOST` is blank, short-circuit to PostgreSQL with zero network/Redis calls. When `typesense` is configured, fail closed to PostgreSQL unless an out-of-band health key explicitly marks it healthy.
2. **Direct Canonical SQL Sorting & Deletion of Unbounded PHP Loops (`R8`, `R9`):**
   - Implement canonical SQL sorting (`time`, `popular`, `relevance`, `distance`) directly in `EventScheduleOccurrencePaginator` / SQL discovery path, and **delete** `PublicScheduleDiscoveryService::collectSearchFacts()` and `sortLeaves()` in the same pass (no throwaway PHP sort code).
   - Move nearby (`lat`/`lng`) discovery into PostgreSQL/PostGIS SQL using consistent spherical distance (`ST_DWithin` + spherical ordering).
   - Replace PHP `->cursor()` fuzzy scoring (`EventFilterQueryBuilder.php:924–933`) with SQL `pg_trgm` word-similarity (`:query <% lower(column)` ordered by `word_similarity(:query, lower(column)) DESC`), applying **all mandatory public eligibility and structured filters before `LIMIT`** (`R9`). Configure `pg_trgm.word_similarity_threshold` via `SET LOCAL` inside a transaction (or explicit `word_similarity(...) >= :threshold` predicate) so Octane connections never leak session GUC state.
3. **Optimize Location & Filter Predicates Across All 5 Surfaces (`R7`):**
   - **`/majlis` (B1):** Optimize the default Malaysia `applyLocationAddressFilter()` predicate (pre-resolving primary venue/institution address eligibility via cleaner single-pass `EXISTS`/join structure while preserving exact 3-branch precedence).
   - **`/institusi` & `/tempat`:** Simplify nested `whereHas('addresses', fn => whereHas('areaAssignments', ...))` into single-`EXISTS` address-scoped joins preserving same-address correlation.
   - **`/penceramah` (B6):** Replace `whereIn('persons.id', upcomingSpeakerPersonIds())` (`PersonDirectoryQuery.php:401`) with a correlated SQL `WHERE EXISTS (...)` against public upcoming occurrences.
   - **`/rujukan` (B6):** Rewrite `referenceDirectoryFacts()` (`EventHomepageAndCollectionQueries.php:1393–1499`) in SQL (`ROW_NUMBER()` + `COUNT(DISTINCT ...)`) and audit reference-family hierarchy queries.
4. **Remove `COUNT(*) OVER ()` & Define Pagination Strategy (B5):**
   - Remove `COUNT(*) OVER ()` from all 5 paginators.
   - Use `LIMIT perPage + 1` (`simplePaginate` / keyset cursor) where exact totals are not required; retain exact counts only where numbered last-page UX is explicitly required, with bounded maximum offset depth.
5. **Stable Uniform `discovery_rank` + Daily Pivot Wrap-Around (`R11`):**
   - Replace `Institution::publicDirectoryOrder()` and `Person::publicDirectoryOrder()` UUIDv7 substring sorts with a stable, approximately uniformly distributed rank deterministically derived from the immutable existing ID (benchmark an expression index or generated column; no insert-only rank, nullable transition or data backfill) queried via a daily rotating pivot:
     - First pass: `WHERE discovery_rank >= :daily_pivot ORDER BY discovery_rank ASC, id ASC LIMIT :per_page`
     - Wrap-around pass (only when `< per_page` rows remain at the tail): `WHERE discovery_rank < :daily_pivot ORDER BY discovery_rank ASC, id ASC LIMIT :remaining`
   - Zero daily full-table writes, uniform exposure, and index-backed pagination.

**Exit Gate:** Zero request-path health probes, zero unbounded PHP loops, all 5 surfaces benchmarked and faster on PostgreSQL 19 alone, and Wave 0 target-quality search corpus green.

---

### Wave 2 — Public Frontend Modernization (Runs in Parallel with Wave 1)
**Status:** Approved to run in parallel with Wave 1  
**Schema Changes:** None.

1. **Separate Public and Authoring Layouts & Asset Contracts (B10):**
   - Remove `@filamentStyles(['app'])`, the 7 `@filamentScripts` bundles, and `@livewire('notifications')` from `layouts/app.blade.php`, and remove the unused `<x-filament-actions::modals />` in `persons/⚡index.blade.php:705`.
   - Introduce a dedicated authoring/dashboard layout (`layouts.workspace`) for Filament-backed routes; set `config/livewire.php` `'inject_assets' => false`.
   - Verify all bidirectional `wire:navigate` transitions (`public ↔ public`, `public ↔ authoring`, `login/logout`, `back/forward`) in Playwright.
2. **Decompose `Events/Index.php` (2,263 lines) & Homepage `EventFilters.php` (B11):**
   - Refactor into 4 clean layers: (1) lightweight Alpine/Flux filter UI, (2) canonical server criteria DTO, (3) discovery application service, (4) isolated Livewire results component/island (keeping the search input outside the results island).
   - Decouple homepage `EventFilters` from `Events/Index` so `/` mounts only a lightweight Alpine search/quick-filter bar navigating to `/majlis`.
3. **Hardened Async Catalog Endpoints & Request Scheduling:**
   - Serve dropdown searches via internal JSON endpoints with public-eligibility enforcement, owner scope, `min_length`, `limit` caps, rate limiting, and client-side `AbortController`/sequence-ID stale-response cancellation.
   - Enforce per-interaction request budgets (panel open = 0; search typing = 1 debounced; multi-filter apply = batched/single; sort/reset = 1) while preserving shareable URLs, browser history, GET-form baseline, and full ARIA/keyboard/mobile accessibility.
4. **Script-Aware Fonts, Responsive Media, Selective Prefetch & `home.stats`:**
   - Self-host subsetted WOFF2 for `Fraunces` and `Figtree` (preserving used weights/italics; preload only critical above-the-fold faces) and load `Noto Naskh Arabic` via CSS `unicode-range` (script-aware, NOT locale-gated).
   - Optimize hero/card media (`srcset`/`sizes`, WebP/AVIF, explicit dimensions for zero CLS, `fetchpriority="high"` on LCP hero only, `loading="lazy"` below fold).
   - Apply `wire:navigate.hover` only to top-level nav links (never to directory cards); keep user-specific header controls outside `@persist`.
   - Benchmark `home.stats` eager cached vs `#[Lazy]` on warm, cold, and Redis-down paths before changing.

**Exit Gate:** Public directory JS `< 150 KiB` compressed, bidirectional `wire:navigate` + accessibility Playwright suite green, and separate INP + search-result-completion latency budgets met.

---

### Wave 3 — Targeted, Time-Aware Cache Architecture
**Schema Changes:** None.

1. **Canonical Cache Keys & Frequency/Cardinality Admission (`R15`):**
   - Encode every result-affecting dimension (`schema_version`, `public_scope`, canonicalized filters, normalized search, `sort`, `page`/cursor, `per_page`, temporal validity window, projection/engine generation). Omit `tz` **only** on the proven UTC-invariant unfiltered default schedule cache.
   - Admit keys based on **reuse frequency, filter cardinality, and query cost** (not bare filter count—do not cache high-cardinality UUID pairs like `institution_id + person_id`). Measure Redis roundtrips and use batched `MGET`/`Cache::many()` where justified.
2. **Revision-Safe Per-Entity Invalidation (`R13`):**
   - Replace bare `forget()` with **per-entity revision keys** (`discovery:v:institution:{id}`, `discovery:v:person:{id}`, `discovery:v:reference:{id}`, `discovery:v:venue:{id}`) so an in-flight stale read cannot overwrite a newly bumped revision.
   - Always bump **both old and new** related entity revisions when an event changes `institution_id`, `venue_id`, `person_ids`, or `reference_ids`.
3. **Fact-Specific Temporal Validity (`R14`):**
   - Derive TTLs from already-fetched timestamps without extra queries: upcoming occurrence counts expire at earliest `effective_end_at`; next-event cards expire at next event start/end per contract; `today` filters expire at viewer-local midnight; rotating directory pages expire at the daily pivot boundary.
   - Pair with atomic cache-fill locks (bounded wait) + TTL jitter + request coalescing; never serve revoked/private content from stale cache.
4. **Subsystem-Separated Redis Failure Policy (`R16`):**
   - Discovery result cache: safe bypass to PostgreSQL.
   - Typesense readiness state: fail closed to PostgreSQL.
   - Cache-fill locks: bounded non-blocking fallback.
   - Sessions, queues, and rate limiters: explicit independent failure policies; return controlled `429`/`503` under severe overload rather than collapsing PostgreSQL.
5. **Header Chrome & Edge Policy:**
   - Cached `MembershipDirectory::hasAnyMembershipForTypes()` is strictly a UI hint (every protected route/mutation re-runs authoritative policies). Benchmark indexed unread notification count before caching; if cached, invalidate on every delivery, read, unread, delete, and bulk-update writer.
   - Keep anonymous Livewire HTML **uncached** at Cloudflare; cache only fingerprinted `/build/*` assets, static images, and proven sessionless public catalog JSON.

**Exit Gate:** Zero stale-repopulation races, verified temporal expiry, Redis-outage degradation verified per subsystem, and measured hit/eviction budgets met.

---

### Wave 4 — Benchmark-Driven PostgreSQL 19 Projection Decision Gate (`R1`)
**Decision Gate:** Benchmark all 3 candidates on Wave 0 **Growth (250k)** and **Scale (1M)** datasets under **concurrent read + write load** across **all 5 surfaces** (`R7`):
1. **Option A — Optimized normalized queries (Wave 1 result):** If Option A meets all p95 latency and concurrency budgets, **stop here and do NOT add projections**.
2. **Option B — Hybrid projection (preferred if projections are needed):** `event_discovery_projections` (1 row/public event: search text/`tsvector`, taxonomy/person/reference/language arrays, resolved event location, revision-tracked `saves_count`) joined to `event_occurrence_discovery` (1 row/public occurrence: `occurrence_id`, `event_id`, `starts_at`, `effective_end_at`, `is_featured`, `title_sort`, occurrence location/point override, effective `timing_mode` & canonical `prayer_times`), plus lightweight location/search projections for `/institusi` and `/tempat` only if Wave 0/1 benchmarks show they need it.
3. **Option C — Fully flat occurrence projection:** Adopt only if it materially beats Option B on read latency while keeping write amplification acceptable.

**Mandatory Requirements (if Option B or C is selected):**
- **Minimal benchmark-justified index set:** Start with PK, `(event_id)`, canonical chronological sort index, `(country_id, starts_at, occurrence_id)`, `(state_id, starts_at, occurrence_id)`, `(effective_end_at)`, `GIN (search_tsv)`, benchmarked `pg_trgm` GIN/GiST, and `GiST (location_point)`. Account for write cost and uniqueness constraints; omit low-cardinality Boolean/enum B-tree indexes unless proven selective; never use `WHERE effective_end_at >= now()`.
- **Durable Transactional Outbox (`R2`, `R4`):**
  - Immediate visibility/deletion/related-field privacy enforcement inside the same transaction via canonical writers.
  - Async indirect fan-out (venue/institution/person/reference/address/taxonomy edits) persisted to an outbox table with explicit `pending`/`processing`/`failed` status, claimed via `FOR UPDATE SKIP LOCKED` (never `WHERE id > last_processed_id`), with per-entity dirty-generation/revision guards (so older jobs never overwrite newer revisions), idempotent handlers, explicit delete tombstones, and concurrent out-of-order commit tests.
- **Event-level `saves_count`:** Maintained on actual state transitions with revision awareness and periodic reconciliation.
- **Migration safety:** Ordinary index creation on brand-new projection tables; non-transactional `CREATE INDEX CONCURRENTLY` with statement/lock timeouts and invalid-index recovery only on existing live tables.

**Exit Gate:** Architecture selected purely by benchmark evidence; if a projection is adopted, concurrent read/write, out-of-order commit, and field-level visibility tests pass.
---

### Wave 5 — Capability-Based Typesense Production Readiness
**Schema Changes:** None.

1. **Projection-Agnostic `DiscoveryDocumentProvider` (`R1`):**
   - Typesense serializers consume a canonical `DiscoveryDocumentProvider` contract that reads from **whichever Wave 4 PostgreSQL architecture won** (normalized, hybrid, or flat). Typesense never forces PostgreSQL denormalization.
2. **Complete 5-Surface Versioned Collections (`R6`):**
   - Define explicit typed serializers and versioned collections for **all 5 public surfaces**: `events_v1`, `institutions_v1`, `persons_v1`, `references_v1`, and `venues_v1` (with explicit handling of partial bulk-import failures and scoped search/indexing API keys).
3. **Out-of-Band Readiness & Circuit Breaker:**
   - Scheduled probe validates node `/health` **and** per-surface collection readiness (existence, schema version, outbox lag threshold).
   - Shared Redis closed/open/half-open circuit breaker with explicit total search deadline (verified against Typesense PHP client transport), zero request retries, fail-closed to PostgreSQL on missing/expired state, and separate handling of invalid filters vs transport errors.
4. **Capability-Based Routing & Pagination Continuation (`R3`):**
   - PostgreSQL handles chronological browse, location-only, date/prayer-time, `popular`, and user-scoped queries. Typesense accelerates full-text and typo-tolerant searches per surface when ready.
   - Implement consumed-candidate pagination continuation + PostgreSQL restart on material staleness; activate collections via outbox replay + atomic **Typesense collection alias** swap.
5. **Capacity & Compounded Failure Testing:**
   - Size Typesense RAM/disk/replication on Scale-tier documents and load-test **Typesense down + Redis cold + full discovery traffic on PostgreSQL**.

**Exit Gate:** All 5 surfaces pass contract tests with Typesense disabled, degraded, and healthy; compounded outage load test passes.

---

### Wave 6 — Hard Cutover, Observability & Cleanup
1. If Wave 4 adopted a projection, run validated initialization and parity verification against authoritative source tables before cutover (`R1`).
2. Verify each completed slice already deleted its superseded query builders, rejected experiments, unused DTOs, jobs, configs, bindings and flags. Retain the reusable benchmark harness and tests. No deferred legacy cleanup.
3. Finalize production dashboards & alerts (selection vs hydration latency, engine routing split, fallback rate, zero-result rate, outbox depth, oldest pending change, lag, failed jobs, Redis hit/eviction rate, DB pool saturation) and rehearse release-level rollback.

---

## 4. `AIArmada/commerce` Companion Package Plan

Ship as strictly app-agnostic companion PRs only when justified by package-level queries and benchmarks:

| Package | Candidate Optimization | Mandatory Guardrail |
| :--- | :--- | :--- |
| `aiarmada/events` | Composite indexes on `event_occurrences (status, visibility, starts_at, id)` and `event_involvements (involveable_type, involveable_id, role_code, event_id)` | Verify against package global scopes, write overhead, and consumer workloads. |
| `aiarmada/addressing` | Composite indexes on `addressables`, `address_area_assignments`, `addresses`; evaluate single-`EXISTS` `AddressLocationScope::apply()` | Prove identical primary-address, role, morph-type, owner-boundary, and same-address correlation semantics via regression tests. |
| `aiarmada/persons`, `aiarmada/references` | Composite indexes on `person_title_assignments (person_id, status)` and `references (status, parent_id, title)` | Verify against existing indexes and owner scopes before adding. |
| `aiarmada/communications`, `aiarmada/membership` | Owner-scope-verified composite indexes for unread notification counts and membership existence | Match exact canonical package query column order; verify via `EXPLAIN` rather than assuming index-only scans. |

---

## 5. Acceptance Budgets & 24-Point Definition of Done

### 5.1 Measurable Performance Budgets

| Metric | Target |
| :--- | :--- |
| PostgreSQL structured selection p95 (Scale tier) | `<= 10 ms` (stretch `<= 5 ms`) |
| PostgreSQL full-text / trigram search p95 (Scale tier) | `<= 30 ms` |
| PostgreSQL nearby (PostGIS) selection p95 (Scale tier) | `<= 30 ms` |
| Interactive discovery query temp-file spills | `0` (interactive queries only; excludes offline rebuilds) |
| Warm / Cold origin TTFB p95 | `<= 100 ms` / `<= 250 ms` |
| Request-path Typesense health probes | `0` |
| Unbounded request-path PHP loops | `0` |
| Public visibility (root + related field) / cross-owner leaks | `0` |
| Public discovery JS transfer (compressed) | `< 150 KiB` |
| Mobile LCP (field / lab stretch) | `<= 2.5 s` field / `<= 1.8 s` lab stretch |
| Field INP p75 / CLS p75 | `<= 200 ms` / `<= 0.1` |
| End-to-end search-result completion p95 (distinct from INP) | `<= 250 ms` warm / `<= 400 ms` cold |

### 5.2 24-Point Definition of Done Checklist

- **Architecture:** [ ] Complete canonical filter & sort contract across all 5 surfaces | [ ] Zero duplicate discovery semantics across paths | [ ] Dune & Commerce boundaries enforced | [ ] Zero permanent legacy query code, unused artifacts, or flags
- **Correctness:** [ ] Root + related-field visibility & owner-isolation tests pass | [ ] Viewer-timezone, prayer-time, spherical geo & location precedence preserved | [ ] Consumed-candidate pagination continuation tested | [ ] Multilingual Malay/Arabic/Jawi target-quality corpus passes
- **Database:** [ ] PG19 PostGIS verified across all environments | [ ] 4-tier benchmarks & connection-pool concurrency tests completed | [ ] Every index justified by `EXPLAIN (ANALYZE, BUFFERS)` + write cost | [ ] Concurrent read/write load tests pass
- **Consistency:** [ ] `FOR UPDATE SKIP LOCKED` outbox + revision guards pass out-of-order commit tests (if projection/Typesense active) | [ ] Retried & partial bulk-import failures handled safely | [ ] Revision-safe per-entity cache invalidation (old + new relations) verified | [ ] Fact-specific temporal expiry verified
- **Frontend:** [ ] Public discovery loads zero admin Filament bundles | [ ] URL state, SEO canonicals, deep links & request limits preserved | [ ] Accessibility & bidirectional `wire:navigate` Playwright tests pass | [ ] JS, LCP, INP, CLS & search-completion budgets met
- **Operations:** [ ] Typesense-disabled mode fully verified | [ ] Compounded Redis + Typesense failure modes tested | [ ] Privacy-safe observability (selection/hydration/lag/drift) live | [ ] Hard cutover & release rollback rehearsed


---

## 6. Final audit amendments (R19–R28) — normative, not optional suggestions

These amendments are part of the approved implementation contract and supersede conflicting language in sections 1–5. The supplied v2.1 plan is preserved above for traceability. All implementation must satisfy the amended requirements; do not interpret the original v2.1 status as completed verification.

| ID | Severity / gate | Mandatory correction |
| --- | --- | --- |
| R19 | Critical before Typesense | Durable change propagation is independent of PostgreSQL projection selection. If normalized Option A wins, no read projection is needed, but introducing an asynchronous Typesense index still requires a transactional outbox or proven equivalent. Reuse existing canonical infrastructure if suitable; allow the necessary additive schema change in Wave 5. Do not implement an unused outbox merely for synchronous normalized reads. |
| R20 | Critical before Typesense | PostgreSQL is the final authority for root eligibility AND every privacy-sensitive searchable dependency. PostgreSQL and Typesense cannot commit atomically. Maintain an authoritative privacy/document revision or equivalent fail-closed eligibility check covering related sessions, people, institutions, references, ownership and other searchable facts. Validate candidate revisions against current PostgreSQL state before returning hits, snippets, facets or counts that could disclose private information. On mismatch, reject safely or restart via PostgreSQL; never rely only on Redis or an async delete. Protect revoked related data even when the parent remains public and Typesense/Redis is unavailable. |
| R21 | High, outbox gate | SKIP LOCKED only claims work. Implement recoverable leases/claim expiry, attempts, bounded retry/backoff, failed-work handling, completed state/retention, replay and idempotency after partial external success. Test worker crash after claim and after external success, concurrent commits out of sequence, stale job overwrite and deletion/recreation. Serialize/fence publication per document as necessary; a revision check before a remote write alone does not prevent an older in-flight write winning. No sequence high-watermark-only consumer. |
| R22 | High, pagination gate | Consumed candidate offsets prevent refill overlap for an unchanged result set, not duplicates under concurrent insert/delete/reorder. Bind continuation to normalized criteria, engine, sort and relevant generation/pivot; validate server-side. Use PostgreSQL keyset pagination where appropriate. For mutable relevance results document best-effort behavior; restart cleanly when switching engines or materially stale. Do not promise snapshot consistency unless implemented. Never treat remote found as exact current public total. |
| R23 | High, Wave 1 | Make spherical geography explicit: ST_DWithin(point, origin, radius_meters, false), geography KNN point <-> origin, and ST_Distance(point, origin, false) for displayed distance where appropriate. Use one distance model, consistent units, deterministic ties and correct coordinate order (longitude, latitude in PostGIS point). Test boundary, invalid/missing coordinates, location precedence, online/hybrid and multiple locations. Do not apply arbitrary top-K before mandatory predicates. |
| R24 | High, Wave 1 | Stable uniform rank must cover existing IDs without source-data backfill. Prefer benchmarked immutable deterministic hash-derived expression index or generated column, with deterministic id tie-breaker. Prove uniform distribution approximately, not guarantee equal exposure. Hold daily pivot fixed across continuation, including midnight; implement full traversal/wrap without duplicates, gaps or repeated first pages; preserve filters, SEO and bounded deep-page behavior. Avoid daily full-table writes. |
| R25 | High, cleanup | Retain reusable benchmark harness, synthetic data generator, golden search corpus, baseline reports and regression tests. Delete rejected experiments, obsolete scripts and superseded runtime code only. Expensive growth/scale/stress benchmarks belong in dedicated or manually invoked workflows, not each normal CI run. |
| R26 | High, routing | Evaluate the ENTIRE validated criteria object and sort against per-surface capabilities/readiness. Text plus an unsupported structured, user-scoped, timezone, relationship, prayer, popularity or other predicate routes to PostgreSQL; never silently drop predicates. Separate exact predicate/eligibility semantics from bounded index freshness and text relevance equivalence. Explicitly document collation/null/ANY/ALL, correlation, geo tolerance and freshness. |
| R27 | High, cache gate | Redis revision failure must not resurrect old cached generations after recovery. Use durable invalidation events, authoritative revision tracking or a verified generation reset/recovery protocol. Capture revisions before expensive fills and publish under captured generation only; invalidate old and new dependencies. Tests must simulate failure to bump during outage, recovery with existing stale keys, in-flight repopulation and commit/projection/cache ordering. Privacy cannot depend solely on cache invalidation. |
| R28 | High, release sequencing | Two independently releasable milestones. A: Waves 0–4 plus applicable Wave 6 cleanup, PostgreSQL-only fully functional; no Typesense provisioning dependency or obsolete runtime paths. B: Wave 5 plus remaining Wave 6 activation/cleanup when infrastructure, readiness, privacy and benchmarks pass. Do not block A on B or mark B done while merely disabled/unprovisioned. |

### Additional binding clarifications

- Wave 0 must produce an explicit criteria-to-engine coverage matrix for every surface, URL/DTO field, default, correlation, scope, sort, null handling, units and engine capability. Record current defects separately from intended product semantics. Freeze the reference clock for reproducible time comparisons; keep existing unscheduled occurrence exclusion unless explicitly changed. Resolve all/past/popular/relevance/distance/name tie-breakers, no-search behavior and collation before implementation. Global popularity must not accidentally become user-specific engagement.
- Benchmark normalized/hybrid/flat alternatives only as needed to demonstrate the simplest viable design. Evaluate correctness, write cost, operational complexity and maintainability alongside latency. The event-level and occurrence-level grain must reflect actual domain semantics, not arbitrary duplication. Explicitly select an architecture in a committed decision record. If Option A wins, mark projection-only tasks not applicable with evidence; do not add idle tables or flags.
- Keep shared circuit-breaker state durable across workers/requests, while resetting request-local memoization, owner/user/timezone state and session GUCs. Wave 1 may keep Typesense disabled until a real out-of-band readiness producer is available. Wave 5 must bound half-open probe concurrency, configure actual total search deadlines (including DNS/connect/read as supported), use zero synchronous retries, set measured per-surface freshness thresholds and verify collection/alias readiness. Health alone is not sufficient.
- Catalog endpoints must enforce public eligibility and owner boundaries, bound inputs and responses, rate-limit, avoid exposing private text or credentials, and cache only proven session-independent payloads. Preserve notifications and other legitimate user functionality when removing Filament from public pages; verify asset navigation in both directions, direct load, auth transitions and history. Prioritize the actual LCP image (including card if relevant), preserve used font glyphs/weights, measure initial HTML, CSS, JS and Livewire snapshot sizes separately; explicit dimensions reduce image-caused CLS, not a universal zero-CLS guarantee.
- TTL jitter must never extend correctness-sensitive expiry. Capture temporal validity at query time; if precise boundaries cannot be obtained cheaply, select documented conservative TTLs or avoid caching. Cache keys include any personalization/scope dimensions needed, or personalized requests bypass shared caches. Current-public validation is mandatory regardless of cache state.
- Define latency measurement scope (input debounce, network, browser render and server work), realistic devices/network, p50/p95/p99, throughput, dataset skew, read/write concurrency, warm/cold definition, database CPU/I/O/WAL/storage, index maintenance, PHP memory and response payload. Record field web vitals separately from laboratory metrics. Proposed numerical budgets are targets, not claims of existing performance; report misses and evidence, do not weaken gates silently.
- Release rollback must be rehearsed against the actual deployed schema. Do not introduce compatibility shims, legacy routes/classes/keys, parallel runtime implementations, historical source-data backfill or leftovers. Initializing a chosen rebuildable derived projection from authoritative records is not source-data transformation; verify it before cutover and record the operational procedure. Do not mutate authoritative historical data under this authorization. Use additive, online-safe deployment steps for already-deployed schema and avoid duplicate indexes; follow repository migration policy for unreleased changes. Do not retain permanent fallback to superseded discovery code.
- Maintain PHP 8.6 / Laravel 13 / PostgreSQL 19 and pinned Commerce compatibility as established by the current repository; verify actual composer locks and installed APIs rather than blindly using audited line numbers or version assumptions. Follow AGENTS.md, applicable Dune skills and repository rules, feature ownership/Api boundaries, canonical domain actions, no-comments policy, PHPStan level 8 and existing architecture/quality gates. Do not add new DB foreign keys or soft-delete behavior as incidental changes. Preserve existing CI shard layout and automatic worker allocation; do not reduce test coverage or bypass checks.
- Production data or infrastructure changes, deployment, merging and Typesense activation are not implied by planning-PR creation. Execute only authorized operations; record any access/provisioning blocker and its concrete impact. No production synthetic seed or destructive benchmark.

## 7. Execution, evidence and cross-repository coordination

This is the durable implementation handover. No prior chat, external attachment or undocumented decision is required. Before modifying code, read this document and repository instructions, inspect current refactor HEAD and Commerce revision, compare with the audited snapshot, refresh source citations and identify overlapping work. Do not revert unrelated changes. The audited Ilmu360 revision is db90f269864c2eb9a2fb134d4e4a82ebe065f5ac; the Commerce pin observed at PR setup is ea142e10b651f8a470b26e9b44a47d4f514f64de. Recheck both before implementation; neither pin is an instruction to downgrade newer valid work.

Implement cohesive vertical slices in this draft PR, or linked companion PRs only where required by ownership or independently releasable milestones. For each generic Commerce change, identify the exact package-owned query and migration, inspect existing indexes and owner scope, prove semantic parity and read/write benefit, test the package and relevant downstream consumers, link the companion PR and its commit, and update Ilmu360's Commerce pin through its canonical dependency workflow only after confirming compatible revision. No Ilmu360-specific behavior in Commerce. Do not open speculative Commerce PRs before evidence exists.

Record each task status (pending / in progress / implemented / verified / blocked / not applicable), source files, tests and commands, actual results, benchmark environment/artifact links, commit SHA, dependencies and unresolved risks. Update the ledger in the same commits as meaningful progress. Do not mark tasks verified on source inspection alone. Keep an explicit product decision register for pagination UX, sort semantics, session/occurrence location policy, freshness, resource/latency budgets and production PostGIS support. If a necessary decision is unavailable, preserve existing intended behavior and document the blocker rather than inventing behavior or silently relaxing safety.

Validation order per slice: targeted Pest and browser characterization/regression tests; architecture/write ownership and no-comments checks; Pint, PHPStan, Rector as configured; relevant package contracts; full repository CI including existing Pest shards and browser checks; dedicated performance/load and failure tests where relevant. Capture actual check URLs and outcomes. Security/visibility, owner boundaries, parity and canonical writer tests are hard gates; no performance result excuses a correctness regression. Do not merge before all applicable gates, linked dependency revisions and explicit merge authorization are satisfied.

### Mandatory verification matrix

| Area | Minimum verification |
| --- | --- |
| All public surfaces and homepage | guest/authenticated, default MY/global, location/area correlation, common/rare/combined filters, no results, first/deep/empty pages, sort ties, timezone/overnight/past/upcoming, public revocation and owner scope |
| Search quality | direct, prefix, typo, short query, multilingual Malay/Arabic/Jawi, title/name/reference, transliteration, relevance, no search, exact structured filter intersection before pagination |
| Geo | PostGIS extension across environments, radius boundaries, missing/invalid coordinates, inheritance, online/hybrid, spherical filtering/order/display consistency |
| Directory rotation | existing and new UUIDv7 records, fixed daily pivot, wrap, sparse filtered subsets, cursor tampering, midnight and concurrent changes |
| Cache | cold/warm, scope isolation, key normalization, temporal transition, old/new relation invalidation, stale fill races, failed invalidation/recovery, outage, lock contention, high-cardinality admission |
| Projection if selected | normalized parity, source revisions, transactional revoke/delete, initialization during writes, replay, fan-out and write amplification, rollback, drift monitoring |
| Outbox/index if used | claims, abandoned leases, retries, out-of-order commits, partial remote success, tombstones, stale worker and field-level privacy, readiness lag, alias import/replay and compound outage |
| Browser | direct and navigated public/workspace pages, login/logout, back/forward, shareable GET URL, keyboard/screen reader/mobile, request cancellation, loading/empty/error states, notification functionality and asset contracts |
| Operations | Redis/Typesense disabled/down/cold, PG load and pool saturation, controlled overload, privacy-safe metrics, backup/restore, release rollback, no production synthetic writes |

## 8. Progress ledger

Status is tracked by slice below. No benchmark or infrastructure gate is complete until supported by measured evidence. No redundant or superseded parallel implementations: maintain one authoritative contract per responsibility, while allowing architecturally justified implementations (including PostgreSQL and Typesense). Remove superseded runtime paths when their replacements are complete; resilience fallback between supported engines is not a compatibility layer.

| Work item | Status | Evidence / exit gate |
| --- | --- | --- |
| W0.1 PostGIS environments and backup/restore | In progress; environment verification blocked | Existing extension migration supports PostGIS, but app config and PG19 CI fixture do not prove availability. Local runner has PHP 8.4, no Composer or PG19 runtime; cannot clone GitHub from it. CI and staging/production verification required. |
| W0.2 Four-tier benchmark harness and baseline | In progress; HTTP harness committed | Four-tier fixture-count validation and five-surface HTTP measurements; synthetic fixture generation, SQL/hydration telemetry, write workload and actual measurements pending |
| W0.3 Criteria-to-engine coverage matrix and search corpus | Pending | Characterization, semantic and target-quality tests |
| W0.4 Writer inventory, Octane and instrumentation | In progress; CI pending | Opt-in schedule selection/hydration/zero-result metrics; other surfaces, writer inventory and request lifecycle proof outstanding |
| W1.1 Zero request-path health probes | Implemented; CI pending | Read-only fresh observation; console/scheduled producer; cold/expired/disabled/busted/store-failure tests. Full collection readiness and circuit breaker remain W5. |
| W1.2 SQL sorting, fuzzy and nearby; delete unbounded PHP | In progress; CI pending | Direct SQL popularity/relevance, SQL title typo matching and occurrence-level pagination including nearby; public occurrence venue precedence, online exclusion, per-occurrence distance. Unbounded public discovery loops removed. PostGIS provisioning, KNN/performance, search corpus and CI pending. |
| W1.3 All five surface query remediation | In progress; CI pending | SQL reference-family aggregation and correlated upcoming-speaker predicate implemented; direct structured directory search and scoped fuzzy candidate selection precede pagination/scoring. Location predicate restructuring, SQL fuzzy ranking and remaining query plans pending. |
| W1.4 Counting and pagination | Implemented in part; CI pending | Removed window totals across five paginators; preserved exact totals, inferred from nonempty short pages, counted full/empty deep pages independently. Bounded deep-page/UX decision and measured performance pending. |
| W1.5 Directory rank | Pending | Existing IDs, pivot/wrap and index benchmarks |
| W2.1 Public/workspace assets | In progress; CI pending | Browser matrix, preserved user features, JS/CSS payloads |
| W2.2 Filter/results/home decomposition | In progress; CI pending | URL/history/GET and lightweight state |
| W2.3 Catalog endpoints and request scheduling | In progress; CI pending | Security, limits, cancellation and accessibility |
| W2.4 Fonts/media/stats | Pending | Measured paint, LCP/INP/CLS and cold-cache results |
| W3.1 Key/admission and scoped caching | In progress; CI pending | Global event and four directory ID caches reject active owners; directory cache admission consolidated and long-key collisions removed. Narrow default occurrence page key is timezone-independent. Broader admission, reuse/cost/memory and isolation verification pending. |
| W3.2 Revision-safe invalidation and recovery | In progress; CI pending | Old/new deps, races, failed Redis bump recovery |
| W3.3 Temporal expiry and stampede protection | In progress; CI pending | Correct boundaries, controlled concurrency |
| W3.4 Header, Redis and edge policy | Pending | Per-subsystem failure and auth tests |
| W4.1 Architecture decision | Pending | Compare viable candidates and record chosen design |
| W4.2 Projection/index implementation (conditional) | Pending decision | Minimal indexes, sync correctness, write cost |
| W4.3 Durable propagation (if asynchronous consumer exists) | Pending decision | R19–R21, crash/replay, privacy and monitoring |
| Milestone A cutover and cleanup | Pending | PostgreSQL-only full verification, no obsolete paths |
| W5.1 Provider and five typed collections | Pending | Projection-agnostic contracts, reference coverage |
| W5.2 Readiness/circuit breaker | Pending | Per-surface freshness, total deadline, shared state |
| W5.3 Remote routing, pagination and privacy | In progress; CI pending | Explicit structured directory/event criteria and active owner requests route to PostgreSQL; removed raw directory fallback search logging and the conflicting person Scout database branch. Collection readiness, field-level revalidation, exact counts and continuation still outstanding (R20/R22/R26). |
| W5.4 Capacity, indexing and alias activation | Pending | Partial import recovery, compound load/failure tests |
| Milestone B activation and cleanup | Pending | Typesense infrastructure ready and authorized; all applicable gates |
| Commerce companion changes | Pending evidence | Only justified generic changes; coordinated PRs/pins |
| Final verification and merge authorization | Pending | CI, benchmarks, operations, strict hard-cutover audit (no backward compatibility, legacy, leftovers or backfill); explicit approval |

### Decision register (initial)

| Decision | Initial disposition |
| --- | --- |
| PostgreSQL projection architecture | Deferred to W4 benchmark gate; normalized preferred if adequate |
| Typesense production activation | Not provisioned per supplied plan; independent milestone B |
| Exact totals and pagination UX | Preserve required behavior until W0 contract determines approved change |
| PostGIS | Required for Ilmu360 plan, environment compatibility unverified |
| Directory rank implementation | Candidate deterministic immutable rank/expression; benchmark and verify existing IDs |
| Search freshness, remote time budget, overload and pagination behavior | Define and measure before activation |
| Commerce indexes | Candidates only; no implementation until package evidence |
| Production migration/derived initialization | Only if needed, validate safe deployment and rollback; no source-data backfill |

## 9. Final release gates

Apply the 24-point checklist in section 5.2 plus R19–R28. Milestone A is independently complete only when its relevant tasks are verified or explicitly not applicable with evidence, all five surfaces work with Typesense disabled, the chosen PostgreSQL architecture is cleanly cut over, benchmarks and CI pass, and reusable performance infrastructure remains maintained. Milestone B is complete only when production readiness, privacy, durable publication, parity, fallback capacity and activation are verified; it cannot be marked complete just because PostgreSQL works. Track each milestone separately in the PR. Stop only for a genuine blocker or explicit approval requirement; otherwise continue through all applicable work. No merge or deployment until authorized.

### Implementation update — zero-probe health slice

- Replaced request-path health computation with a read-only fresh observation and fail-closed behavior. Only the registered `discovery:refresh-search-health` console command/scheduler can probe. Cache bust invalidates the observed generation. No new probe runs on cold HTTP reads; expired observations are not used by readers. Node health is not collection readiness; full per-surface safety remains Wave 5, and production Typesense must remain disabled until that gate.
- Regression coverage updated in `tests/Unit/SearchHealthCheckTest.php` and `tests/Feature/DiscoveryCacheRefactoringTest.php`. Local PHP 8.4 lacks project dependencies and network access to GitHub, so runtime test execution is not claimed. CI evidence must be captured before verification.

- Follow-up within W1.1: the scheduler now actively refreshes observations before expiry rather than waiting for the cached value to expire. Removed stale last-known fallback from the observation writer; added warm-to-unhealthy regression coverage. No runtime proof yet.

### Implementation update — independent pagination totals

- Removed `COUNT(*) OVER ()` from the five audited paginators. Their selection queries now have independent LIMIT/OFFSET and no window-total work; first-page empty and nonempty short pages infer exact totals at their selection snapshot. Full pages and empty deep pages use a separate scoped count without ordering. Existing length-aware pagination remains unchanged; no product-facing pagination contract changed. Renamed window-specific methods and removed hidden total attributes.
- Updated existing query-shape regression assertions in `PublicDirectoryPerformanceTest`, `InstitutionDirectoryQueryTest`, and `VenueSearchAndDirectoryTest`, keeping existing numeric route query budgets and exact-total assertions. Separate count queries may observe concurrent mutations and may regress cold requests; benchmark validation is still required. No local test execution claimed.

### Implementation update — directory facts and upcoming speakers

- Reference-family cards now deduplicate by family/occurrence in SQL, rank the next event deterministically and return only one aggregate row per requested family. Reused a single bound JSONB family-map query for reference-family counts and card facts rather than expanding a UNION per reference. Preserved future-start, public-status and distinct-occurrence semantics; `ReferenceFamilyTest` now covers overlapping links and next-event identity. Existing reference-card tests remain.
- Replaced the upcoming-speaker full ID list with an owner-provided immutable correlated EXISTS predicate via `EventScheduleReads`. Preserved existing future-start and public event/occurrence status predicates, and removed the superseded list method. Existing `PersonIndexTest` exercises upcoming, past and unlisted speakers. Further scope/visibility and benchmark verification pending.

### Implementation update — direct occurrence sorting

- Forwarded the existing sort parameter to the SQL occurrence paginator. Popularity uses the existing canonical `savedBy` count on eligible parents; direct relevance prioritizes effective occurrence and parent title matches before existing chronological ties. Both are applied before pagination. Distance without coordinates now uses the SQL path instead of gathering all facts solely to order null distances. Added direct pagination tests for popularity and relevance. Fuzzy/nearby fallback remains outstanding; do not mark W1.2 complete until that path is replaced and verified.

### Strict hard-cutover audit and CI corrections

- User reaffirmed the no-backward-compatibility, no-legacy, no-leftovers, no-backfill requirement. This applies to every slice and any linked Commerce work. The deterministic rank must work for existing IDs without a data update; no insert-only transition. Rebuildable derived search indexes, if eventually justified, are initialized from current authoritative data, never by mutating historical source rows. Do not create a projection merely to retain an older implementation.
- Audited the current PR diff: old `rememberLastKnownBool`, `upcomingSpeakerPersonIds`, window-total methods and `matching_total` runtime attributes are removed, not aliased. No migration or source-data backfill has been added. The outstanding fuzzy/nearby cutover must remove its superseded runtime path and dependent tests in the same implementation slice; its existing code is still active and W1.2 is not complete.
- Quality run [2052](https://github.com/AIArmada/ilmu360/actions/runs/47897627156) failed Rector (nullable query builder checks), Pint (extra blank line), PHPStan (untyped SQL predicate) and focused Commerce integration (one overbroad query-shape matcher; 348 passed in that test batch and 314 passed in another). Corrected the typed immutable SQL boundary, nullable checks, formatting and selection query identification. The query test still requires exactly one actual occurrence-page selection and one page hydration, not an allowance for duplicates. No quality suppression, baseline change or test-count relaxation. Reverification pending.

### Implementation update — API boundary and spherical distance

- Quality run [2053](https://github.com/AIArmada/ilmu360/actions/runs/47922516102): Pint, Rector, Commerce namespace and focused integration contracts passed; architecture check failed because the Events API value implemented a Laravel runtime interface. Restored the scalar-only immutable API value and materialize the query Expression at its consuming query boundary. No architecture exemption, suppression or duplicate API.
- R23: PostGIS radius filters and distance measurements now explicitly use `use_spheroid=false` for both primary-address and event-owner paths, with matching meter/km units. Updated SQL and binding regression assertions. This is not yet the full occurrence-level nearby cutover or indexed KNN proof; existing optional non-PostGIS behavior remains active until the required PG19 extension provisioning gate is established. No data backfill or schema changes.

### Implementation update — SQL fuzzy discovery cutover

- Event title typo matching now uses the existing configured `pg_trgm` threshold with explicit `word_similarity` comparison and SQL ranking/pagination. Deleted full PHP cursor scoring, ranking, ID rehydration and the old candidate methods. Explicit comparison avoids pooled session GUC leakage; no claim of an index-backed trigram plan until benchmarks establish it. Existing event-level search API retains relevance-first fuzzy ranking (with deterministic SQL ties); occurrence discovery obeys the requested canonical chronological/popular/relevance sort.
- Non-geographical public schedule search performs direct and, only when there are no matching direct parents, fuzzy selection through the same occurrence SQL paginator. All mandatory occurrence temporal/prayer predicates and public state are applied before LIMIT. Deleted the unbounded `publicScheduleFactSet`/`collectFactBatches` path and the now-unused `has_matching_events` boundary field. No old compatibility methods or dual runtime implementations. Explicit-ID schedule fact reads remain for legitimate uses; nearby search still has an outstanding active collection path to replace in the next geo slice.
- Replaced stale mock-based non-geo fallback paging coverage with real SQL typo pagination, public revocation and temporal fixtures. Extended the >250 matches test to compare direct and fuzzy final occurrence pages. Search-quality equivalence (including broader recall/precision at the configured threshold) and actual performance remain to be verified by the approved corpus and CI. No local runtime claims.

- Quality run [2054](https://github.com/AIArmada/ilmu360/actions/runs/47925814701) confirmed zero architecture violations, but PHPStan's literal-string rule rejected Laravel's generic Expression constructor. Use a purpose-specific query-boundary Expression implementing the existing framework contract over the trusted immutable Events API value. No raw-user SQL, PHPStan suppression, framework runtime type in Api, or old predicate implementation. Reverification pending.

### Implementation update — occurrence nearby SQL cutover

- Nearby public occurrence discovery now applies effective occurrence/event physical venue precedence, public active occurrence locations, online exclusion, shared owner-distance SQL, temporal/prayer and other filters before SQL pagination. An occurrence with a public physical venue overrides the inherited parent venue; a private or session-only location does not qualify as an override. Distance belongs to the selected occurrence leaf, not its parent; same-parent occurrences may have different distances. Distance filtering and ordering use the same spherical model when PostGIS is active. The existing non-PostGIS SQL branch is still needed until W0 verifies provisioned environments; it is not a second public discovery paginator. The separate event-level API remains a legitimate parent-grain query reusing the same spatial machinery.
- Deleted `collectSearchFacts`, `sortLeaves`, PHP discovery time/prayer filters, `paginateFacts`, duplicate fact hydration and obsolete parent-distance fact plumbing. Explicit event-ID leaf reads retain their intended scope and reuse the same hydration path. Public schedule browsing no longer requests remote event candidate pages; W5 must implement its approved safe, bounded occurrence-level remote accelerator without resurrecting these paths. Added real nearby occurrence tests for visibility, online exclusion, location precedence, page totals and per-occurrence distance; prior stale mock-based test now asserts neither remote method is called. CI and measured geo plans pending. No schema or source data updates.

### Implementation update — event cache scope admission

- All three global event discovery cache reads/writes share a single admission guard at their persistence boundary. An active owner resolves directly without touching shared cache entries. Added coverage for default event IDs, default occurrence pages and homepage featured occurrences. The narrow default upcoming page has no timezone-dependent filters, so its cache key now omits timezone; UTC minute partitioning remains until temporal-expiry work in W3.3. Updated key assertions directly, with no old-key compatibility or dual read. No changes to the broader owner-scoping contract or historical data.

- Quality run [2057](https://github.com/AIArmada/ilmu360/actions/runs/47927522975) reported zero architecture violations and passed Rector and Commerce namespace contracts. Corrected PHPStan's list-shape mismatch at explicit-ID occurrence hydration and addressed three Pint-reported files. Latest head verification remains pending; no suppressions or relaxed checks.

### Implementation update — Wave 2 homepage discovery cutover

- Homepage search is a bounded native GET form with static default action; all eight date shortcuts now link directly to canonical `/majlis` date/time/prayer criteria, including the evening-only Malam Ini contract. Nearby uses an explicit browser permission action and directly navigates with coordinates; signed-in saved/going links remain. Detailed filtering is owned exclusively by the listing; the old homepage-only prefilled detailed form is removed, not kept as a second implementation. Homepage advanced-filter link opens the canonical listing with its own defaults. Removed the inherited `EventFilters` class, its alias and Blade view, and removed the home-only branches in the shared panel. Replaced old component-internal tests with URL/criteria and no-duplicate-component assertions. This intentionally changes the homepage quick-filter interaction from updating a local form to navigation, as specified by W2.2. Listing form decomposition and browser verification still pending.

### Implementation update — nonblocking and revision-checked cache fill

- Removed the two-second request-path cache lock wait. Discovery fills acquire once or read the authoritative source without publishing a competing fill. Cache read, publication and release failures are handled separately; resolver exceptions are not mistaken for cache errors or retried by the shared cache. Recheck the active generation before publishing and retain the generation-qualified key, so a concurrent invalidation cannot populate the new generation with old data. Regression coverage includes invalidation during fill and unavailable storage. Durable failed-invalidation recovery, fact-specific temporal expiry, and per-entity fan-out still require their planned verification. Removed a remaining homepage filter component reference in the performance suite.

### Implementation update — bounded catalog entry points

- Catalog lookup routes now have a dedicated 120 requests/minute account/IP limit. Text lookup accepts only nullable scalar strings up to 255 characters, trimming the canonical term before dispatch. Empty initial selectors remain supported; existing scoped dispatch and result limits are unchanged. Added malformed/oversized input regressions. Browser cancellation, route-cache and overload evidence remain pending. The limit is an initial configurable-policy decision to validate under measured traffic, not a demonstrated capacity limit.

### Implementation update — retained HTTP benchmark harness

- Added `scripts/benchmark-public-discovery.py` and `docs/performance/public-discovery-benchmark.md`. The read-only runner requires an explicit disposable-environment confirmation and a matching fixture count report for the four approved tiers. It measures five browse and search surfaces, typo/Arabic/Jawi queries, pagination, first-pass and concurrent latency, TTFB, response bytes and failures. It is deliberately not a fixture generator or database/browser benchmark; no performance results are asserted. Wave 4 still requires actual normalized-query evidence before selecting a projection. No unproven schema or source-data backfill is introduced.

### Implementation update — conservative event engine routing

- The canonical criteria now treats all explicit structured filters, coordinate requests, non-relevance sorts and empty search text as authoritative-database queries. Only unconstrained text relevance is a candidate for remote acceleration; active owner context also forces the database before consulting engine availability. Removed the old partial filter denylist and its unused helper; updated the previous routing assumptions in tests and added a matrix covering eligibility. Replaced raw exception messages on event search/cache fallback with exception class only to avoid logging query bindings or search terms. Candidate eligibility is not collection readiness or permission to activate Typesense. W5's field-level revalidation, durable publication, shared circuit breaker, exact count and bounded refill remain release blockers, as do the other four surfaces' capability routing.

### Implementation update — initial public asset boundary and CI formatting

- The homepage and four audited directory SFCs use the lightweight public layout, which delegates to the single shared application shell with authoring-only Filament directives and global Filament notification component omitted. Removed the unused person-directory action modals. Livewire and Flux remain available; the authenticated notification bell is distinct from the Filament notification component and is retained. The majlis listing still uses Filament and stays on the form-capable shell until its filter decomposition. Shared CSS still imports Filament; complete dedicated workspace asset compilation, explicit Livewire asset policy and browser transition proof are pending. This is a staged, real asset ownership boundary, not a second copy of the layout.
- Quality run [2060](https://github.com/AIArmada/ilmu360/actions/runs/47929455674) passed PHPStan, Rector and Commerce namespace contracts, but reported a Pint issue in the modified homepage SFC. Normalized homepage import and anonymous class/concatenation formatting for rerun. The targeted integration job was still in progress at inspection. No runtime, browser or full-suite pass claimed.

- Follow-up request guardrails: canonical event discovery rejects search terms beyond 255 characters, bounds per-page size to 1–50 and an explicit nearby radius to 1–1000 km. Public occurrence pagination now consumes the normalized criteria's page, per-page and sort rather than bypassing them with raw arguments. Updated the existing timezone shortcut regression to retain the added evening prayer fields. No limit is imposed on internal saved/going membership ID lists, which require separate scoped-query remediation; external filter cardinality and deep-offset policy remain pending.

### Implementation update — targeted integration feedback

- Run [2060](https://github.com/AIArmada/ilmu360/actions/runs/47929455674) completed with 348 passed/1 failed in its first targeted batch and 314 passed/1 failed/1 skipped in its second. The first failure was an obsolete deleted homepage component test reference, already removed in the cache-fill slice. The second was an unrelated-title false positive (Tarmizi matching Kuliah Tauhid) in the SQL fuzzy predicate. Use PostgreSQL's strict word similarity for both event title admission and fuzzy relevance ranking, preserving whole-word span boundaries without reintroducing PHP scans or a candidate cap. Added focused SQL acceptance cases alongside unchanged end-to-end typo, visibility and >250-candidate tests. This is a precision correction to verify, not a claim of multilingual quality equivalence or measured performance. No test is disabled and no failed check is suppressed.

### Implementation update — directory scope and search-log privacy

- W1.3/W5.3: institution queries with location or followed-only constraints now use the authoritative database text predicate before pagination; scoped fuzzy candidate selection also applies these constraints before scoring/capping, using the existing scoped candidate implementation. The unfiltered remote candidate path remains a supported accelerator candidate, not production-ready. Removed the previous scoped remote branch rather than retaining a compatibility flag. The other directory surfaces, owner admission, remote revalidation and fuzzy SQL conversion still require work.
- W0.4/R20: institution, person and reference Scout fallback logging now records only the exception class, matching the existing event fallback policy. Removed the search-term argument from the logger and updated the fallback test doubles. Regression coverage verifies scoped institution queries do not consult remote hits, unfiltered remote status options remain intact, and the three log contexts contain no search terms or raw exception messages. This does not assert global logging privacy or CI success.
- Previous quality run [47932439530](https://github.com/AIArmada/ilmu360/actions/runs/47932439530) was pending at inspection. This slice requires the existing quality and focused test gates. No schema changes, historical data updates or production activation.

### Implementation update — public directory cache admission and owner routing

- W3.1: consolidated the four duplicated public directory ID-cache key/admission implementations into one platform cache policy. All direct/fuzzy public directory ID caches bypass shared storage for an active owner or normalized text longer than 200 characters. Long text previously shared the same truncated prefix key; it now resolves independently rather than storing an ambiguous entry or increasing cache cardinality. The ordinary short-query key and configured TTL are unchanged because their semantics are unchanged. No legacy reads or fallback keys.
- W5.3: the concrete Scout engine resolver now rejects remote engine availability under an active owner before consulting health. The existing event-specific guard remains at its caller boundary; local Scout database behavior is not remote acceleration. Added regression tests for all four stores, both search modes, colliding long prefixes, all three remote drivers, and scoped institution fuzzy selection. No claim that remaining directory pagination, field-level visibility, durable invalidation or remote readiness gates are complete.
- Prior slice CI [47933390230](https://github.com/AIArmada/ilmu360/actions/runs/47933390230) was pending. Refactor base was unchanged at `db90f269` at inspection. Runtime, architecture and browser checks remain mandatory; no local execution claimed.

### Implementation update — scoped speaker, reference and venue searches

- W1.3/W5.3: explicit speaker title/language/state/upcoming/followed constraints and name sort now select direct text results with the existing local index predicate and SQL pagination, rather than fetching a bounded remote candidate list or all global IDs first. The local direct order remains family name/name (or explicit given-name sort), with an ID tie-breaker. The scoped speaker fuzzy branch applies the same public speaker and structured predicates before candidate scoring. Both candidate and hydration paths reuse a single scoped person query constructor.
- Followed-reference direct search now uses the existing database text predicate with SQL pagination and title/ID order. Followed-reference fuzzy and explicitly scoped venue fuzzy searches apply their authoritative scope before ranking. Venue public fuzzy lookup and scoped fuzzy lookup reuse the same candidate implementation; no obsolete compatibility path retained. Unfiltered relevance candidates and exact remote readiness still require W5; existing fuzzy scoring, SQL ranking replacement, and full multilingual quality benchmarks remain outstanding.
- Added followed-person/reference typo and venue-type fuzzy regression coverage without disabling existing tests. Earlier CI runs [47932439530](https://github.com/AIArmada/ilmu360/actions/runs/47932439530) and [47933390230](https://github.com/AIArmada/ilmu360/actions/runs/47933390230) were cancelled as the branch advanced. Run [47933832564](https://github.com/AIArmada/ilmu360/actions/runs/47933832564) was pending at inspection. New head verification is required.

### Implementation update — canonical person database routing

- Removed the person-specific Scout database read branch. With a discovery driver override of `database` and a Scout driver of `typesense`, the former branch could still invoke the remote Scout engine because the Scout model's driver is independently configured. Person discovery now uses its existing local index/SQL predicate whenever remote availability is false. There is no second database implementation or compatibility flag. Existing local database, token-order, fallback and public-state tests remain, and an explicit mismatched-driver regression checks that Scout is not invoked.
- This corrects driver selection only. Collection-level readiness, durable publication, field-level privacy and full performance verification remain outstanding. The preceding run [47934317751](https://github.com/AIArmada/ilmu360/actions/runs/47934317751) was pending at inspection. No runtime execution or milestone completion is claimed.

### Implementation update — Wave 0 environment proof and schedule instrumentation

- Added a read-only `discovery:verify-database` console gate for PG19, installed pg_trgm/PostGIS, enabled app spatial configuration, spherical distance/radius and geography KNN equivalence. Missing prerequisites fail the command; no extension install, database mutation or deployment is performed. Actual environment outputs and index-plan/load evidence are still required.
- Added opt-in schedule performance logging with separate selection and hydration durations, selected/hydrated counts, engine and zero-result flag, with a fixed allowlisted payload and no user terms, filter values or identifiers. Logger failure cannot break discovery. This instruments the actual public majlis service, not a synthetic query wrapper; remaining four surfaces and production metrics collection are not complete.
- Documented command and measurement procedure in the retained benchmark guide. Local runtime remains PHP 8.4 with no Composer/PG19 or GitHub clone access; no runtime proof claimed.

### Implementation update — Wave 3 cache freshness and generation races

- Cache result admission and health-observation refresh now read the current generation directly from the configured store, even when a request already memoized an older generation. The same version lookup method handles cache hits and metadata; stale request-local generation cannot select an already-revoked cache entry after an external bump. The existing metadata memo remains request-scoped, not the authority for serving cached results.
- Value and health TTLs start before resolution/probing, not after. Slow work cannot extend the configured freshness lifetime; expired fills and invalidated health observations are not published. A non-positive result TTL bypasses caching. Added focused external-generation, slow-fill and probe-invalidation regressions. Fact-specific expiry across exact totals and durable recovery from failed generation writes remain open; no blanket claim of zero staleness.

### CI corrections after Wave 0/3 implementation

Run [47935932355](https://github.com/AIArmada/ilmu360/actions/runs/47935932355) passed PHPStan and Commerce namespace checks but identified Rector/Pint issues, including outdated test-double signatures. Corrected the affected source and tests without suppressions or compatibility signatures. Reverification is required on the new head.

### Implementation update — request isolation, filter admission and asset entry points

- W0.4/W3: added the explicit Octane RequestTerminated listener for the scoped discovery generation memo, alongside existing scoped container cleanup. Added listener configuration and invocation regression coverage.
- W1.1: capped explicit selected facet lists at 50, rejecting oversize input rather than changing its meaning through truncation. The internal matching-event ID restriction remains uncapped; it is not an external facet. The cap is a conservative application admission policy, not a measured performance threshold.
- W2.1: public/auth CSS and workspace CSS now have separate Vite entry points. Both consume a single shared style source; only the workspace entry imports the Filament schema and compiled styles and scans vendor Filament views. Workspace import order is preserved, and public pages already using the public layout select the lighter entry. Majlis remains on the workspace entry until its actual Filament form dependency is removed. Vite build, rendered CSS equivalence, navigation across layouts, and measured byte reduction are outstanding; no browser or runtime success is claimed.

### Implementation update — product search telemetry data minimization (W0.4/R20/W6)

- The discovery signal payload and its schema now retain query length, selected filter keys, result count and zero-result flag, not query text or raw filter values (including exact coordinates). Mobile/client context and existing saved-search identity linkage remain intact; this is a hard schema cutover, not a dual-write. Existing stored events are not rewritten. Search/listing product signal URLs exclude query strings; referrer and UTM values are omitted for those events. Discovery ingestion failures do not report the raw exception, only its class and non-payload routing metadata. Regression tests now assert the absence of raw data and identify mobile records by their actual client origin rather than the search text.
- General browser tracker/access-log collection, reverse-proxy logging, other telemetry surfaces, and durable operational dashboards still require separate validation. This is not a claim of end-to-end privacy or production readiness.

### Implementation update — readiness policy and release gates (W4–W6)

- Scout Typesense transport configuration now requests zero retries, removing the retry count/interval environment knobs. This is configuration evidence only: the SDK's actual attempts and end-to-end deadline remain to be proven with an isolated transport test. Do not enable production acceleration based on node health alone.
- The [remaining-gate matrix and release rehearsal procedure](public-discovery-release-gates.md) records the current criteria routing, known writer seams, Wave 4 evidence decision, and Wave 6 rollback/acceptance work. It does not sign off an incomplete contract or assert deployment readiness.
- No new projection schema, Commerce change, historical data mutation, production activation, or merge. Wave 4 cannot be selected before actual benchmark evidence; Wave 5 cannot be certified without a provisioned Typesense service and durable consistency proof. Full CI and browser checks remain required.

### Latest CI follow-up

Run [47937538445](https://github.com/AIArmada/ilmu360/actions/runs/47937538445) on the preceding head passed PHPStan and Commerce namespace contracts; Rector and Pint reported formatting/style failures. Applied the reported Rector transformations (using a named criteria factory to avoid conflicting new-parentheses formatting) and corrected blank-line/class-member formatting identified by inspection. The remaining Pint outcome is not verified; no checks were suppressed. Full Pest and browser jobs were skipped on that draft run and cannot be counted as passes.

### Implementation update — Wave 1 direct PostgreSQL directory pagination

- Institution, speaker and reference directory direct searches use the existing scoped SQL predicates and stable order when the remote engine is unavailable, including unfiltered local queries. Venue direct search now always uses its canonical database predicate and SQL pagination; removed the superseded unfiltered ID-list branch and its unused directory-order argument. No all-matching-ID fetch on these direct local directory paths. The public ID search APIs remain for actual ID consumers and remote/fuzzy candidate paths; they are not compatibility shims. Existing exact total semantics and numbered pagination retained.
- Added/updated focused institution and venue query-shape regressions (including a short second page, no duplicate page IDs, and no unbounded ID-only select). Remote candidate freshness, fuzzy SQL ranking, API ID consumers, benchmark evidence and CI are outstanding. No measured latency claim.

### Implementation update — Wave 3 homepage cache scope and rejected generations

- All four feature-owned homepage counts now share one public count cache admission policy: active owner contexts use their authoritative scoped query and never read or publish the global cache value. Removed duplicated key-resolution code from the feature stores; retained each feature's own query and contract. Added a primed-global-value regression for all four counts.
- Cache generation creation and invalidation now fail explicitly if the store rejects writes and no valid generation exists; invalidation clears the local memo before attempting the write. A failed write can no longer be reported as a successful new version. Added focused false-return tests. This exposes invalidation failure; it does not implement durable after-commit recovery, which remains W3/W4/W5 work. No historical data changes or alternate cache formats.

### Implementation update — Wave 5 bounded candidate admission and transport identity

- The shared Typesense raw candidate collector rejects broad candidate sets that would require more than four remote pages and never returns a truncated result as if it were complete. Existing service exception handlers restart in PostgreSQL. This is an explicit conservative admission decision, not a benchmark-derived threshold or a hard transport deadline. Added over-budget regression coverage.
- Remote availability now fails closed if the discovery driver differs from Scout's actual configured transport; no health observation is consulted for a mismatched driver. Removed unreachable Scout database ID branches from institution and reference search, matching the person correction. Remote ID cache isolation, per-collection readiness, durable publication, precise deadline and continuation remain outstanding.
- Prior run [47939200657](https://github.com/AIArmada/ilmu360/actions/runs/47939200657) passed PHPStan, Rector and Commerce namespace contracts; Pint reported two style issues and full suite was skipped on the draft. Applied a source formatting follow-up; no suppression. Full verification must use the existing run-tests label without converting the draft to ready for review.

### Implementation update — Wave 0 executable CI spatial gate

- The full-suite `Verify DatabaseSeeder` job now provisions PostgreSQL 19 PostGIS in its disposable service container, enables the spatial configuration, rebuilds/seeds that isolated database and executes the existing read-only discovery verification command. No production installation, historical data mutation, or modification of test shard/worker policy. Package installation and the spherical-distance/KNN contract are hard failures, not skipped optional checks. This covers one CI environment once the job passes; other shards and environments, backup/restore and actual query-plan/benchmark evidence remain open. The `run-tests` PR label enables the existing full suite while keeping this implementation draft.

### Full-suite verification and correction (run 2083)

- [Run 47940474665](https://github.com/AIArmada/ilmu360/actions/runs/47940474665): PHPStan, Rector, Commerce namespace and targeted integration contracts, Chromium smoke, both real-driver shards, seven of ten standard Pest shards, and the PostGIS-enabled DatabaseSeeder job passed. Database proof reported PostgreSQL 19.0 (190000) and PostGIS 3.7.0 with spherical prerequisites passed. This is real evidence for the disposable seeder environment only.
- Corrected five failures: two obsolete institution window-count assertions now check bounded SQL without window aggregates (the short page still avoids an independent count); two remote relevance-order tests explicitly enable the mocked remote capability; the over-budget candidate test captures its call counter by reference through both closure layers. Corrected PersonDirectoryQuery import and conditional formatting and institution SFC declaration/member ordering. No quality gates suppressed. New-head verification required.

### Wave 3/5 — isolate database cache from remote candidates

- Institution, person and reference direct/fuzzy readers now consult remote availability before entering the existing ID cache. Remote candidates are never published in that cache and a cached PostgreSQL fallback cannot suppress an available remote search. If the remote call fails, the local cache wraps only the authoritative local reader. Regression proves both directions for institution direct/fuzzy. Removed the mixed-engine cache-fill closures; no secondary cache or compatibility layer. Remote readiness, authoritative field-level revalidation and durable invalidation remain open. Repeated remote requests are deliberate until readiness-aware caching can be justified.

### Wave 1 — apply occurrence criteria before fuzzy fallback

- The occurrence paginator now decides whether to use fuzzy fallback from the authoritative filtered occurrence total, not from an additional existence probe on parent events that intentionally excludes occurrence-time constraints. An exact title on an expired occurrence can no longer suppress a valid upcoming typo-tolerant result. Added a regression using the established Melawti/Melawati corpus. Existing direct-result preference and out-of-range-page behavior are preserved. Removed the unnecessary parent existence query.
- Cleaned spacing in the database-cache isolation slice and preserved short-circuit remote admission for explicitly scoped person search. All changes require new-head CI verification.

### Wave 0/1 — canonical directory page measurement

- Consolidated the four identical direct PostgreSQL page/count implementations into `DirectoryPageQuery`; each feature still owns predicates, order, relations and URL handling. Existing short-page exact total inference and independent full/out-of-range count behavior are unchanged. No extra database query or persistent projection introduced. The shared measurement distinguishes combined page selection/eager hydration time from independent count time, hydrated rows, inferred vs executed count, total and zero-results flag. It does not mislabel combined Eloquent `get()` work as independent selection or hydration. Metrics use only a fixed surface identifier and numeric/Boolean values and are opt-in. Added a privacy and short-page telemetry regression. Candidate scoring, card fact timing and end-to-end browser measurements remain open.

### Wave 2 — workspace-only form accessibility assets

- The Filament form-accessibility script is now a separate Vite workspace entry; lightweight public/auth shells load the common bootstrap and search guard only. The workspace includes the common entry and workspace module, not a second copy of bootstrap. Removed the misleading Filament/Livewire initialization comments. The accessibility observer now scopes repair to actual field wrappers, batches affected roots per animation frame, ignores disconnected roots, and no longer launches six document-wide scans on each navigation. It cannot rename native public GET controls merely because workspace code was loaded previously. Added browser navigation coverage from home to Majlis filter form and back. Actual bundle-size evidence, full filter decomposition, teleported controls/accessibility testing, and cross-auth navigation remain pending.

### Wave 2 — canonical Majlis filter-state normalization and native sort

- Extracted the shared URL/form normalization into `EventListingFilterState` and removed the duplicate normalizers and unused default prayer computation from the Livewire page. The URL snapshot remains explicit and the controls path preserves the existing policy of clearing inactive clock-time fields; both use one normalization implementation. Area-role defaults remain presentation state, not search criteria. Nested non-scalar list input is discarded rather than stringified. Removed the separate Filament sort schema and replaced it with an accessible native selector invoking the existing validated sort action; no alternate sort implementation retained. The main advanced filter form and results boundary are still outstanding. Added focused normalization regression coverage and corrected the workspace browser assertion to wait for visible sort UI.

### Wave 3 — temporal schedule totals and native sort contract

- Replaced minute-bucket default occurrence-page cache identity with the stable country/page-size identity and a real time boundary. The first-page query carries the earliest effective end for short pages; the existing exact count aggregate computes the minimum over all matching occurrences when the page is full, including off-page occurrences. Publication and cache reads respect the earlier of the configured TTL and that exclusive UTC-second boundary. Flooring to a whole second may expire slightly early, never late. Added a regression for an off-page expiry before TTL. This targets the default upcoming occurrence page only; parent-event and homepage featured cache transitions, durable invalidation recovery and benchmark overhead remain open.
- Updated the native sort regression and loading targets; linked the label to the native select and removed the obsolete Filament sort-schema assertion. New-head verification required.

- Predecessor [run 47974774559](https://github.com/AIArmada/ilmu360/actions/runs/47974774559) passed PHPStan, Chromium, both real-driver shards and namespace contracts. Rector requested chaining the corrected by-reference assertion; applied its exact suggestion. Pint reported Index class-attribute spacing and institution SFC class definition; adjusted the extracted Index closing spacing and grouped institution properties. Latest-head verification remains required; no suppression or lint-policy changes.

### Full-suite verification and correction — run 47975778209

- [Run 47975778209](https://github.com/AIArmada/ilmu360/actions/runs/47975778209) passed PHPStan, Chromium, the PostGIS-enabled DatabaseSeeder, both real-driver shards, nine of ten standard Pest shards, and both Commerce contract checks. Pint, Rector and one performance regression failed; the aggregate Quality check therefore failed. The new expiry column changes the selected column list but not the bounded occurrence selection. Updated the query-shape matcher to require the selected IDs, authoritative occurrence table and SQL limit separately; the one-selection, no-window-count and page-scoped hydration assertions remain intact. Applied nullable Closure and PHPDoc formatting corrections and aligned the institution SFC anonymous class with the existing multiline declaration style. New-head CI required; no quality checks bypassed, no performance-budget or release acceptance claimed.

### Wave 3 — temporal featured homepage selection

- Featured homepage selection now obtains the earliest effective end of its selected occurrences in the existing bounded SQL query. The generation cache publishes and reads the rows only until the earlier of that exclusive UTC-second boundary and the existing configured TTL. No additional count or off-page aggregate is required because the homepage has no total and removal of any selected item forces reselection. Changed the canonical reader and cache resolver contract in place, including the uncached fallback and owner-scope test; no secondary reader or compatibility shim. Added a frozen-clock integration regression for an ongoing featured occurrence ending before TTL. New-head CI required. Parent-event temporal expiry and durable invalidation recovery remain open.

### Wave 1 — preserve parent-event fuzzy sort contract

- Parent-event text and ID queries now honor explicit time and popularity sorting after fuzzy fallback instead of unconditionally ranking by title similarity. Relevance keeps the SQL similarity prefix and delegates deterministic chronological ties to the same ordering implementation as direct matches. No candidate cap or alternate fallback reader. Extended the 252-match regression to distinguish chronological and relevance first pages and assert matching ID/card order. Existing past/all parent ordering semantics are not yet changed; full sort matrix and CI remain open.
- [Run 47976904190](https://github.com/AIArmada/ilmu360/actions/runs/47976904190) reported the institution anonymous class formatting again; PHPStan and Rector passed. Increased Pint failure diagnostic verbosity without changing the lint rule set, execution scope or failure policy, to expose the exact remaining formatting diff.

### Wave 3 — remove unsafe parent search result caching

- Parent-event search now always selects from the canonical reader. Unlike the bounded occurrence cache, parent membership and ordering depend on grouped-event primary occurrence transitions, including candidates outside the current page. The former fixed-TTL IDs/total cache could return expired parents and stale totals without a write. The approved plan allows avoiding a cache when precise validity cannot be obtained cheaply. Removed its API, result DTO, injected dependency, runtime path and test fixtures rather than introducing a parallel cache or compatibility shim. Occurrence schedule and homepage featured caches remain time-aware; the country-isolation regression now exercises the retained occurrence cache. A frozen-clock parent selection regression proves the intended expiry behavior once CI passes. This is a conservative correctness decision; parent-path performance must be measured in Wave 0 before any new cache is justified. No historical data migration or cache backfill.

### Wave 0 — guarded four-tier fixture loader

- Added `scripts/seed-public-discovery.py` and its PostgreSQL SQL fixture source. The runner admits only loopback connections to the named, empty benchmark database and requires PG19/PostGIS/pg_trgm, pre-seeded Malaysian geography and explicit confirmation. Inserts are transactional and synthetic-only. Fixture rows include exact event/occurrence/institution/person targets and documented additional reference/venue targets, skewed relationships, weekly historical/upcoming windows, multilingual titles and public/private records. Reports derive observed table counts and server settings from PostgreSQL and feed the existing HTTP runner. No runtime or Commerce schema changes. Retain the same database snapshot across baseline/candidate runs. Execution on a real disposable PG19 service, shape verification, area-role/prayer corpus, EXPLAIN and four-tier results remain outstanding; no benchmark acceptance claimed.

### Wave 2/3 — full-suite regression correction

- [Run 47977753244](https://github.com/AIArmada/ilmu360/actions/runs/47977753244) passed PHPStan, Rector, PostgreSQL/PostGIS seeding, Chromium, Commerce contracts, both real-driver shards and nine standard Pest shards. The remaining shard referenced the deleted parent-cache DTO in a stale-hit hydration test; replaced that mock with a captured authoritative reader page before public revocation, preserving the stale-hit revalidation assertion. Applied the exact remaining institution follow-call indentation reported by verbose Pint. New-head verification required.

### Wave 2 — browser payload evidence harness

- Added a reusable real Chromium public asset measurement script to the existing full-suite runtime verification job. All five directory pages and the homepage are visited in fresh guest contexts with a loopback-only test server; same-origin script/style bytes, gzip equivalents, HTML, inline payloads and Livewire snapshots are recorded separately. Third-party origins/non-GET requests are excluded and enumerated, asset response failures fail the measurement, and results are uploaded in the existing runtime-verification artifact. No benchmark-budget pass is asserted: interaction-time imports, external font/network cost, authenticated navigation and Web Vitals remain independent gates. No test shard or production asset behavior changed.

### Wave 3 — separate authoritative generation storage from disposable cache payloads

- [Quality run 47978855509](https://github.com/AIArmada/ilmu360/actions/runs/47978855509) passed on `9d64a5c`, including the earlier parent-cache removal, fuzzy-sort and frontend measurement changes. This is CI verification, not four-tier or frontend latency-budget acceptance.
- The managed cache now defaults to the PostgreSQL-backed Laravel database cache for generation reads, writes and publication checks, independently of the selected payload/lock store. Redis loss or restoration cannot undo a successful generation bump. Health observations and cache-status read the same authoritative generation rather than consulting stale payload-store generation keys. No new table or backfill, no reading old Redis generation keys. The unit suite explicitly uses array generations; the separate-store outage regression retains an old file payload across a simulated unavailable payload store and proves that a generation bump invalidates it on recovery. Real Redis integration and writer transaction/after-commit failure coverage remain necessary. The database cache connection must use the authoritative database, not Redis or an asynchronously replicated read endpoint. The extra generation query per payload lookup must be included in benchmarks; this is a correctness-first decision. New-head CI required.

### Wave 0 — dedicated four-tier CI comparison

- Added an opt-in benchmark workflow and comparison script to run the approved baseline and candidate against the same synthetic PostgreSQL 19 database on isolated GitHub runners. Verified that the current baseline and candidate have identical Composer/npm locks, Commerce revision and migrations; the workflow enforces this before reusing the data. Four independent tiers, Redis payload service, actual environment and count reports, HTTP latency/errors and DB statistics; no normal-suite worker limits or load. Explicit same-repository PR label/manual dispatch only. This first comparison uses a four-worker PHP CLI server and sequential baseline/candidate trials, not production Octane or a true cold-buffer test; capture actual outcomes before marking W0 complete. Local Herd/staging/production/restored-backup evidence and full workload/EXPLAIN corpus remain separate gates.

### Wave 1 — immutable UUID-independent rank rotation

- Replaced time-biased UUID substring ordering for institutions and persons with one shared SQL ring ordering over immutable MD5 of the canonical UUID text, a bound seed pivot, bytewise C collation and UUID tie-breaker. Existing browser session and explicit mobile seed contracts are retained; the stateless default pivot changes daily. Explicit/session seeds remain fixed across midnight; stateless clients without a continuation seed still have a day-boundary risk. Removed both duplicated substring/offset implementations and migrated the parity tests to known UUIDv7 rank fixtures and distinct seed wrap ordering. No index or schema change: execution-plan evidence must justify an expression index or two-range keyset design, and deep-page/continuation behavior and distribution still need verification. New-head CI required.

### Wave 0 — fixture schema correction from real PG19 execution

- [Comparison run 48030588665](https://github.com/AIArmada/ilmu360/actions/runs/48030588665) established the disposable service, installed PostGIS, built both checkouts and migrated/seeded foundational data. Baseline and scale failed at the first fixture guard because the Addressing package resolves geography tables to `countries` and `states`, not filename-derived `address_countries`/`address_states`. Corrected the fixture SQL to the pinned package's canonical defaults. The transaction aborted before any fixture domain rows were inserted. Also scoped cache clearing to the CI Redis service container and enforced GitHub Actions execution for the comparison shell script. Rerun required; no measured tier accepted yet.

- Rotation CI follow-up: use trusted literal qualified columns supplied by the two owning models (not runtime grammar-derived SQL), satisfying the architecture PHPStan literal-SQL contract without suppression. Correct template PHPDoc formatting reported by Pint. See Quality run 48031360898; fresh verification required.

- Growth benchmark run 48031361001 successfully loaded its exact synthetic data and exposed a harness error (`cache:clear --store=database`); corrected to Laravel's positional store argument. Added a baseline-tier real Redis recovery check: populate a generation-keyed stale payload, persist Redis, stop the isolated service, bump PostgreSQL generation and resolve uncached, restart Redis, require the old payload to survive, and prove it cannot be selected. Evidence is uploaded with benchmark artifacts; no success claimed until run completes.

### Wave 2 — native advanced event filters and scoped asynchronous lookup

- Replaced the public Majlis Filament form and its schema callbacks with native date/time/select controls and keyboard-operable asynchronous lookup buttons. The same canonical filter state and cascade logic remain; date, timing and age transitions moved into the server update handler. The Majlis listing now selects the lightweight public layout, rather than shipping workspace Filament assets. Removed obsolete schema methods, imports and tests of Filament internals. The feature-owned JSON endpoint uses bounded input, a two-character minimum, the existing search throttle and public lookup APIs, explicit geography role/scope constraints, a 50-result ceiling and no-store response. Browser lookup requests debounce, abort superseded requests and reject stale responses by generation. Scope and selection changes recreate lookup state. Updated scoped lookup and cascade tests to exercise the public endpoint and native field contract. This is not the complete W2 gate: the panel still lazy-mounts via one Livewire request, result isolation and batched apply remain, static multi-select interaction and all navigation/ARIA/browser latency budgets need actual verification. New-head CI required.

- [Quality run 48032172121](https://github.com/AIArmada/ilmu360/actions/runs/48032172121) passed PHPStan, Pint, Rector, Chromium, both real-driver shards and nine standard shards. The remaining shard failed the nearby search hydration regression because `EventFactory` randomly assigns delivery mode, including online-only, which the approved geo semantics exclude. Explicit physical delivery mode for all three nearby fixtures preserves the existing assertions; no runtime relaxation. New-head verification required.

### Wave 3 — transactional PostgreSQL generations for event lifecycle

- Event creation/update/deletion listing invalidation now executes in the existing writer transaction rather than a post-commit callback. PostgreSQL-backed generations therefore roll back with the event on the canonical connection. Managed discovery cache bypasses shared payload reads/publication while that connection has an open transaction and never memoizes database generation versions; this avoids exposing uncommitted values or retaining a rolled-back generation. The global homepage invalidator previously bumped the identical generation four times through separate stats adapters; now performs a single canonical generation bump. Added nested PostgreSQL rollback coverage on an event write and a real Redis rollback/publication check to the disposable benchmark recovery script. This is not a full writer audit: occurrence and relation/package bulk writers and any writer using a different database connection still require transactional coverage. No per-record revision keys were added where no per-record discovery payload exists. Latest head requires verification.

- [Quality 48033760530](https://github.com/AIArmada/ilmu360/actions/runs/48033760530) exposed tests coupled to the removed Filament schema, an accidentally removed fixture setup, and missing translated filter copy. Restored original test setup and assertions, migrated the remaining schema-specific tests to native rendered controls and the bounded HTTP endpoint, retained translated country/language/speaker copy and section headings, and normalized timing-mode transitions in the server controls. No compatibility schema or skipped assertions. Latest CI required.

- Added disposable CI-only execution-plan sampling to the baseline/candidate benchmark: actual guest HTTP-kernel query logs, query counts and times, PHP peak memory, and the three slowest distinct domain SELECT statements per selected scenario replayed in read-only transactions with 30-second statement timeouts. The artifact captures plans or explicit errors; this is sampled evidence, not exhaustive plan acceptance. Requires a new benchmark run on the candidate head.

- Quality run [48034765483](https://github.com/AIArmada/ilmu360/actions/runs/48034765483) passed PHPStan, Rector, Pint, browser smoke and both real-driver shards; the Redis integration contract still assumed deferred invalidation. Updated that regression to exercise the actual PostgreSQL generation store, assert visibility and generation change within the same transaction, rollback restoration and committed invalidation, rather than requiring the obsolete post-commit behavior.

### Wave 0 — bounded diagnostics after four-tier timeout

- [Quality run 48035778683](https://github.com/AIArmada/ilmu360/actions/runs/48035778683) passed on `7f77058`: all ten standard Pest shards, both real-driver shards, targeted and namespace Commerce contracts, PHPStan, Pint, Rector, Chromium and the PostgreSQL/PostGIS DatabaseSeeder gate. The optional warm Composer cache job was skipped. This is full Quality evidence for that predecessor only.
- [Benchmark run 48035778584](https://github.com/AIArmada/ilmu360/actions/runs/48035778584) completed the baseline job, including the real Redis interruption/rollback recovery check, HTTP comparison and selected execution-plan capture; baseline artifact ID 16158770168. The growth, scale and stress jobs reached their 90-minute limit during the comparison phase. Do not infer any latency target pass or projection decision from successful artifact creation; inspect the actual reports. The earlier run 48032172233 likewise completed baseline but timed out on the three larger tiers.
- The HTTP harness now saves atomic checkpoints after first-pass requests and concurrent batches, schedules balanced randomized scenario rounds with a 25-minute deadline, reports expected/completed/missing samples and fails any incomplete trial. A response is counted successful only after its body is fully read; truncated bodies and transport failures are errors. The comparison shell applies an independent 28-minute process timeout and still attempts plans and the other revision after HTTP failure. The dedicated job envelope is 180 minutes, not a relaxation of any latency or sample-count target. Added four regression tests for complete, expired, unsuccessful and truncated-response trials and wired them before expensive fixture loading. No production runtime changes, worker limits or schema changes. New-head CI and four-tier evidence pending. Incomplete measurements remain diagnostic only; W4 stays undecided.

### Wave 1 — SQL directory ranking, range pagination and eligibility

- Implemented PostgreSQL strict word-similarity rank and stable UUID tie-breakers for institution, speaker, reference and venue searches; local web and frontend API directory readers now apply their authoritative filters before SQL pagination rather than materializing and PHP-sorting the complete candidate list. Removed the obsolete PHP scoring, subsequence, candidate-policy and name-order implementations; real PostgreSQL ranking regressions replace their unit-only scoring tests. The existing scalar aggregate ID contracts remain for callers that actually require ID lists; remote candidate routing/readiness and aggregate ID limits still require audit.
- Corrected the initial architecture failure from exposing ORM query builders in feature APIs: the SQL query adapter belongs to Platform and is implemented by feature-owned concrete services; cross-feature ID contracts remain scalar. Reference author matching consults the Persons owner's immutable public-eligibility SQL and requires public ancestor contributors. A minimum multiword rank threshold of 0.5 prevents unrelated shared-prefix matches; verify the multilingual recall corpus before accepting that threshold. Added direct/fuzzy rejected-author and shared-prefix regressions.
- Added disjoint rank-range selection for rotated institution and speaker pages, including exact count inference and wrap on the same pivot. Frontend APIs accept and return a bounded continuation seed, including search paths; explicit upcoming sorting remains authoritative. Added complete-ring traversal and midnight-continuation tests. No production expression index or generated rank column without measured plans. Exact numbered totals remain; a bounded deep-page UX/offset policy and index-backed execution evidence are not yet accepted.
- Consolidated institution and venue area matching into a single grouped assignment existence predicate within the same address. Retained package Eloquent global owner scopes and the existing web nonprimary-assignment semantics; the pinned Commerce AddressLocationScope requires primary assignments, so blindly replacing the web reader with it would change results. Need actual multi-area parity and execution-plan evidence before accepting the optimization.
- Quality run [48052264963](https://github.com/AIArmada/ilmu360/actions/runs/48052264963) passed on the predecessor. Initial Wave 1 [48061076564](https://github.com/AIArmada/ilmu360/actions/runs/48061076564) and [48061632560](https://github.com/AIArmada/ilmu360/actions/runs/48061632560) detected architecture/style failures and a reference eligibility regression; corrective commits are present but not yet independently green. Latest-head full quality verification is mandatory. The four-tier [48052264586](https://github.com/AIArmada/ilmu360/actions/runs/48052264586) passed baseline only; growth, scale and stress failed. The four diagnostic artifacts are available (16166920720, 16168535414, 16168212790, 16168835351); no accepted comparison or latency claim. Inspect the diagnostic reports, finish bounded continuation and remaining criteria/corpus coverage, then repeat all five surfaces at all approved tiers. No schema changes, backfills, merge or deployment. **Wave 1 remains open.**

### Waves 0–1 — correct measured regressions and extend evidence

- Quality [48064545516](https://github.com/AIArmada/ilmu360/actions/runs/48064545516) on `c1c0cf4` passed Rector, both real-driver shards, Chromium, PG19/PostGIS seeding and Commerce contracts; PHPStan rejected list return contracts and the scalar reference rank predicate, Pint reported formatting, and Pest reported duplicate institution listing queries and speaker guest query count 17 against the existing maximum 15. Corrected list normalization, scalar-expression binding and reported formatting. The two separately hydrated rank ranges were not justified without an expression index; removed that execution path and retained one canonical SQL ring sort, exact numbered totals, deterministic ties and stable continuation seed through the shared page reader. Existing query-count gates are unchanged. No index-backed pagination claim.
- Added a disposable PG19 expression-index experiment using identical synthetic data and a fixed pivot, comparing normalized ring selection against bounded SQL range union, capturing actual plans, index build time and bytes, then rolling back the indexes. This is component-level read evidence, not full-route or write-amplification acceptance. No production schema/index/backfill. Compact per-scenario HTTP and sampled query-plan metrics now appear in benchmark logs without exposing raw searches or SQL bindings; missing/incomplete reports are not accepted.
- Added a target-quality corpus exercising PostgreSQL schedule reads (Malay, typo, Arabic, Jawi, private parent exclusion), partial speaker and institution names, reference transliteration and venue typo recall. It is not green until new-head CI passes. The earlier four-tier run 48052264586 returned nonzero HTTP status on both revisions at growth, scale and stress, while both baseline HTTP trials completed. Current comparison 48064545635 remains independent predecessor evidence; inspect actual outcomes. Full environment checks, workload/concurrency proof, benchmark-derived rank index decision and remaining criteria/writer audit stay open.

### Wave 0 — artifact-level verification, invalid plan capture corrected

Downloaded and inspected all four ZIP artifacts from [48052264586](https://github.com/AIArmada/ilmu360/actions/runs/48052264586), rather than relying on the job conclusions. The HTTP candidate was `24f6463`, compared with `db90f26`; neither is the current head.

| Tier | Baseline samples / 1400 | Baseline errors | Candidate samples / 1400 | Candidate errors |
| --- | ---: | ---: | ---: | ---: |
| Baseline | 1400 | 0 | 1400 | 0 |
| Growth | 404 | 74 | 200 | 161 |
| Scale | 176 | 155 | 180 | 145 |
| Stress | 152 | 149 | 152 | 152 |

Counts refer to concurrent attempts, not the 14 initial requests. Partial-trial percentiles cannot support comparisons. On the completed baseline fixture, warm-like concurrent TTFB p95 (ms), baseline → candidate: Majlis browse 756 → 1043; Majlis typo 3988 → 1090; institution browse 689 → 870; speaker search 761 → 651; reference search 3807 → 12952; venue browse 736 → 709. All exceed the approved origin target. Reference search is a severe regression on that predecessor; the new SQL directory paths require fresh evidence. Scale baseline logs show an actual PostgreSQL 65,535-bind ceiling failure on a person ID-list query. No architecture choice based on partial or biased samples.

**Correction:** All four archives contained plan-capture logs but zero plan JSON files. Both revisions threw a Laravel URL-generator TypeError during explicit HTTP-kernel bootstrap with no request bound; the fatal handler could exit successfully. The diagnostic now binds the actual guest HTTP request before bootstrap and fails the comparison for any missing/empty scenario report. The workflow explicitly disables debug/Clockwork for comparable production-like diagnostics; the predecessor logs included debug-related baseline timeouts. This is still a PHP CLI benchmark, not an Octane production-equivalent measurement. No runtime behavior or quality gate relaxed. Earlier plan-capture success claims are withdrawn. The next run must produce real plan reports; all acceptance gates remain open.

### Wave 1 — event geography predicate consolidation

- Replaced interpolated addressable correlation with column comparison, removed redundant nesting and preserved default venue → selected primary location venue → institution precedence. Multiple selected role/area pairs now share one correlated grouped existence predicate requiring every distinct pair on the same primary address; one pair does not need grouping. Existing directory web predicates preserve nonprimary assignment behavior. No owner scope removed, no schema changes. Fresh CI, geographic parity and measured plans remain mandatory.
- Expanded the release-gate matrix to describe the current SQL sort, location and rank contracts, separating source inspection from acceptance. Full writer inventory, external environment checks, completed realistic four-tier results, bounded deep-page policy and final Wave 1 proof are not closed.

### Waves 0–1 — actual execution-plan remediation and bounded pagination

- Full Quality [48067596113](https://github.com/AIArmada/ilmu360/actions/runs/48067596113) passed on `208945b`, including the multilingual corpus. Downloaded baseline artifact [16172528178](https://github.com/AIArmada/ilmu360/actions/runs/48067596069/artifacts/16172528178): both revisions completed all 1400 concurrent requests without HTTP errors and all 24 sampled scenario JSON reports were present with no plan errors. This is not performance acceptance. Growth/scale/stress in that run were still executing at the time of inspection.
- Candidate vs baseline TTFB p95 in ms (baseline fixture): majlis typo 3678.412 → 1235.491; institution browse 3346.349 → 979.900; reference search 641.669 → 9579.676; speaker browse 590.180 → 1115.093; venue search 3316.725 → 837.358. Mixed-workload queueing from slow requests prevents attributing every regression independently. Candidate isolated reference-search request was 9082.967 ms, 9008.460 ms SQL. Actual EXPLAIN showed three correlated person scans, each repeated 1072 times (phrase and two tokens), with the count statement taking 4708.086 ms. Replaced correlated author joins with uncorrelated sets of matching author-owner references and matching parent IDs. Preserve public contributor, root, immediate-parent and intermediate ancestor eligibility and owner scopes. Predecessor `1db8363` passed all substantive Quality jobs; fresh measured latency required.
- Isolated rolled-back rank experiment: institution selection 13.215 → 0.190 ms; speaker selection 6.421 → 0.129 ms. Both indexed range plans used the experimental expression index. This is first-page component evidence only, not filtered deep-page/HTTP or write-cost acceptance. No migration or production rank index added.
- Bounded numbered pagination: configurable `discovery.pagination.max_offset` defaults to 10000. Admission uses integer division before offset multiplication, rejects excessive pages with HTTP 422, retains exact totals, exposes `max_page` in institution/person/reference frontend API metadata, caps event parent pagination metadata and hides inaccessible numbered/next links on all five web directories. Refine-filter guidance is displayed; full cursor traversal beyond the numbered budget is not yet implemented. Added overflow, exact total and API tests. No silent truncation of total. Corrected actual Pint/Rector failures in 48077088468.
- Removed materialized related-resource ID lists from canonical event text and reference-author filters. Owner feature APIs now return immutable parameterized SQL selections built with the same canonical PostgreSQL public direct predicates. Events composes these through a bound expression, including all selected author terms, and keeps the existing selected-reference family semantics. This eliminates the related-text path's dependency on PHP candidate lists, remote health and unbounded bind lists. The existing explicit family expansion and remote directory fallback still need audit. Corrected 48077817637 static expression and nullable-object violations; new-head Quality required.
- Added same-address split-role and inherited-author hierarchy regressions, and bounded query-shape counts (up to 100 shapes, no binding values) to synthetic plan capture to identify query-count regressions such as institution browse 13 → 26. No additional package changes or speculative production index. Re-run four-tier diagnostics and full Quality after the changes. All-environment PostGIS checks, realistic Octane/concurrency/workload proof, exhaustive writer inventory and rank indexing remain incomplete.

### Waves 0–3 — measured scale bottleneck, result boundary, independent filter batching and author revisions

- [Quality 48078988354](https://github.com/AIArmada/ilmu360/actions/runs/48078988354) passed at `6227c14`. [Four-tier benchmark 48078988339](https://github.com/AIArmada/ilmu360/actions/runs/48078988339) is not accepted: baseline both 1400 attempts; growth baseline 494, candidate 1400 (zero candidate errors); scale baseline 176, candidate 410 (six candidate errors); stress both 154 attempts with errors. Counts are attempts, not successful response counts. In the baseline fixture the isolated candidate reference-search request fell to 180.118 ms (85.030 ms SQL), versus 9082.967 ms on the preceding candidate in a different run. This is evidence of the improvement, not a controlled comparison across identical runners or proof of meeting route budgets.
- Scale artifact 16182825492: Majlis browse 3877 ms, count 3259.86 ms; typo 27117.87 ms, direct selection 24085.5 ms, actual plan 23556.76 ms and 461084 occurrence rows before no matches. Candidate scale reference search 2540.85 ms. Stress Majlis isolated requests 59–67 seconds. Baseline fixture candidate TTFB p95 browse 1028.347 ms, typo 1368.179 ms, reference search 856.653 ms; budgets remain unmet.
- `8d48d42`: joined one owner-scoped eligible-parent selection directly to public occurrences, removed redundant parent occurrence-existence predicate only where the outer occurrence query already establishes it, preserved deterministic sorts and parent uniqueness for text. Admitted the real Majlis default schedule cache criteria by removing text-only inclusion flags when there is no text; regression test supplies the three flags. [Full Quality 48132106030](https://github.com/AIArmada/ilmu360/actions/runs/48132106030) passed including ten normal and two real-driver Pest shards, Chromium, PHPStan, Rector, Pint and PG19/PostGIS seed. Fresh benchmark required.
- `4e1cc08`: remove remote panel-open/mount methods and mount-state property, initialize Alpine visibility from the landing preference, render bounded native controls, keep hero search outside one results island, extract schedule results partial and eliminate early results evaluation. Quality 48133283752 exposed remaining tests invoking the deleted panel method; callers in EventSearchPeopleVisibilityTest and EventSearchLocationTimingTest corrected without restoring obsolete methods. Actual browser interaction request count and payload budgets still need measurement.
- `2d45ed2`: synchronous PersonLifecycleObserver updates reference-search and listing revisions on author name, slug or status changes; remove redundant after-commit search revision bump and include status in related search-family reindex. Added nested transaction rollback regression. Direct nontransactional saves and package/bulk writers still require complete atomicity audit; no blanket claim of transactional coverage.
- `410f41e`: independent date/time/format/language/person/category/topic/reference/audience facets are staged in an Alpine draft, applied through one allowlisted, cardinality-bounded action; search remains separately debounced; preserve canonical date, prayer, audience normalization and reset pagination. Location and institution cascading remain live and are not yet included in the batch interaction gate. Test covers bounded action and search preservation. New-head verification required.
- Outstanding: all-environment PostGIS and realistic Octane read/write workload; complete writer inventory, verified route latency and scale, measured rank-index write cost and cursor continuation; geography batching, GET fallback and full browser/accessibility/INP/asset budgets; per-entity revision and old/new dependency coverage, fact-specific expiry, cache-fill contention and independent outage policy. No production deployment, schema change, backfill or merge.

### Wave 3 — author observer style verification follow-up

- [Quality 48134231858](https://github.com/AIArmada/ilmu360/actions/runs/48134231858) at `909223b` passed all ten standard and both real-driver Pest shards, PHPStan, Rector, Chromium, PG19/PostGIS seeding and both Commerce contract jobs. Pint reported exactly one class-attribute spacing issue in `PersonLifecycleObserver`; insert the required blank line without changing runtime behavior. New-head verification remains required. [Discovery benchmark 48134231362](https://github.com/AIArmada/ilmu360/actions/runs/48134231362) was still running when inspected; no acceptance inferred. Existing wave gates remain open.

### Wave 3 — canonical person status writers and synchronous reference invalidation

- Moved the synchronous author-dependent reference generation invalidation into the named `InvalidateAuthoredReferenceDiscoveryAction`, leaving `PersonLifecycleObserver` as a lifecycle adapter. Retained the existing changed-field guard and transaction timing, without a second writer or post-commit duplicate. Source inspection confirms `ChangePersonStatusAction` locks and saves on the model connection in a transaction, and `VerifyPendingPersonsAction` locks and saves each pending person in batches of 100 on that connection. `SavePersonAction` wraps its admin/API form save in a default-connection transaction. Added a regression covering both canonical status writers and generation rollback in addition to the direct model update regression. Tests and architecture verification pending on this head. Other connection, direct nontransactional and package/bulk relation writers remain open; this is not a complete writer inventory or atomicity proof.

### Waves 0–1 — rank write amplification and sparse continuation experiment

- Extended the existing disposable PostgreSQL 19 rank experiment with matched 1,000-record insert/update trials before and after candidate expression indexes, capturing actual buffers, WAL and execution time. Both write trials roll back to savepoints; the outer rollback removes the experimental indexes. Added a bounded keyset walk of both rank ranges for sparse pending institutions and featured eligible speakers, checked against canonical ordered IDs; mismatch fails the experiment. This is component-level evidence only, not a production cursor implementation or representative concurrent write workload. Ordered trials may have warm-buffer/dead-tuple effects. Dedicated benchmark execution and actual results remain pending. No production migration, backfill or runtime parallel implementation.

### Wave 1 — related-person public eligibility at PostgreSQL selection

- Canonical event keyword, person-name, PIC-name, selected speaker/PIC/role filters previously allowed a private involvement or a rejected linked profile to match through raw name/display-name or relationship predicates. Consolidated public involvement and linked-profile eligibility before matching; linked records must be person morphs with verified/pending profiles, while public free-text guests without a linked ID remain searchable. The linked-name alternatives are grouped so they cannot bypass eligibility. The speaker ID and generic name filters now share the same event-level key-person relation instead of a parallel unchecked speaker pivot path. Retained the canonical owner-scoped relationships and SQL person search candidate set. Added PostgreSQL corpus regression for public linked/free-text records, private involvement and rejected linked profile across keyword, structured name and ID filters. No new schema or remote Typesense change. New-head Quality and actual performance evidence required; remote parity remains a separate Wave 5 gate.

### Wave 1 — set-based schedule title candidate selection

- The measured scale typo path previously spent roughly 24 seconds in direct selection before falling back. Replaced the outer correlated event-to-occurrence title lookup with a single owner-scoped occurrence parent-ID subquery; PostgreSQL can evaluate the matching set separately rather than requiring an occurrence probe for each event. The same canonical public status and visibility predicates remain on occurrences and their sessions, and the three title matching branches now share one grouped title predicate with unchanged phrase/wildcard/token semantics. Parent eligibility, structured criteria, chronology and exact totals remain unchanged. Added a two-page regression for public occurrence/session text and private/draft child exclusion. This is an execution-shape change, not a measured speed claim: inspect actual scale and stress plans and route budgets on this head before accepting it. No production index or duplicate runtime path.

### Wave 0 — disposable PostgreSQL 19/PostGIS backup and restore verification

- Added a baseline-only dedicated benchmark step that streams the synthetic database through PostgreSQL 19's native custom-format dump/restore into a separate empty database, verifies nine source/restored table counts and reruns the application PostGIS/pg_trgm/spherical KNN contract against the restored connection. The restored database is cleaned up, with the counts and verification log retained in CI artifacts. Uses matching major-version clients inside the isolated service container; no production database, migration, worker cap or historical data mutation. Actual dedicated run must pass before marking the synthetic restore gate verified. Local Herd, staging, production and real backup/recovery configuration remain separate access-dependent gates.
- Explicit Bash execution for the restore log pipeline preserves `pipefail`, preventing a successful `tee` from masking a failing restore or spatial verification command.

### Wave 1 — scope-bound keyset continuation for rotated directory APIs

- Added encrypted/authenticated directory cursor tokens binding the daily seed, surface, scoped SQL predicates/bindings, actor and page size. Rotated institution and person browse APIs return a next cursor alongside existing numbered page metadata; continuing with the same seed uses bounded keyset ranges and crosses the pivot once, without an offset or daily data writes. Numbered SEO/UX requests retain exact totals and offset admission; cursor requests also retain exact current totals, but may traverse beyond the numbered offset budget. Invalid tokens, changed filters/actor/page size/seed, explicit page plus cursor, search and alternate sorts fail closed. This is live traversal, not a snapshot: concurrent additions/deletions can change totals and eligible rows; the immutable rank prevents already-passed IDs from being repeated. Added corpus regression for exact filtered traversal and rejected altered scope/tokens. API transport and measured SQL plans still require full CI and benchmark evidence. No production rank index introduced; the approved index decision remains evidence-dependent.
- Prior-head [Quality 48138467014](https://github.com/AIArmada/ilmu360/actions/runs/48138467014) passed AST architecture, Pint and Rector but PHPStan rejected the Eloquent subquery supplied to the typed EventBuilder::orWhereIn. Converted it to the existing PublicSearchIdsSql/PublicSearchIdPredicate boundary using the scoped base SQL and bindings; preserves set-based execution without a suppression or array materialization. Added HTTP continuation regression for both public APIs across midnight and beyond the numbered offset cap, with tampered/mixed paging rejection. Latest-head verification required.

### Wave 0 — persistent-worker and mixed-write benchmark execution

- Predecessor baseline [48134231362](https://github.com/AIArmada/ilmu360/actions/runs/48134231362/job/147718263245) completed 1,400 concurrent requests per revision, zero errors and all sampled plans. Majlis typo p95 6794.319 → 1416.532 ms; majlis keyword 1552.123 → 1392.305 ms; reference keyword 1245.969 → 1072.013 ms. Institution browse 1007.6 → 1112.116 ms and speaker browse 1017.643 → 1089.093 ms regressed; candidate baseline is not a blanket acceptance pass.
- Replaced dedicated comparison's PHP development server with the verified repository PHP 8.6 FrankenPHP/Octane runtime, same binary/config for both revisions and loopback binding. Added concurrent canonical author status write pair every third round (33 batches/66 committed transitions for a full 1,400-read trial); restore public eligibility after each pair, require completion and record action/wall-clock timings. Added benchmark-runner tests for mixed success/failure. Actual Octane results, varied writers, cache/pool measurements and external environment access remain outstanding. No production schema or dependency changes, worker limits in ordinary CI, legacy runtime or backfills.
- [Quality 48138467014](https://github.com/AIArmada/ilmu360/actions/runs/48138467014) completed with five event-person search regressions in shards 4/8 and the already-corrected PHPStan subquery issue. Confirmed the exact pinned Commerce migration leaves involvement visibility/status nullable; canonical `SyncEventKeyPeopleAction::normalizeRows` always writes explicit public/active values. Updated raw test-only fixtures to provide canonical public/active values, preserving positive assertions, and expanded the golden corpus to assert that unspecified visibility remains excluded. No null-to-public fallback, production data mutation, compatibility branch or weakened privacy checks. Latest-head tests remain required.

### Wave 0 — reproducible canonical writer inventory

- Added source inventory generation against the exact application checkout and verified pinned Commerce checkout. It traverses all app feature manifests and discovery-relevant Commerce package manifests, resolves declared table/store writer classes to tracked source paths, retains package-owned claims, and records lexical mutation/transaction candidates (including the single-layout References action/persistence source and observer/listener files). Missing registered source paths fail the benchmark step; JSON retains precise revision, paths and source line leads. This is a repeatable ownership/source enumeration, not a semantic proof of caller reachability or transaction boundaries. The direct cross-repo audit confirmed the pinned Events involvement migration's nullable visibility and the app's public/active writer normalization. Remaining caller audit and external environment verification are not silently accepted.
- Added one-second PostgreSQL connection/active/lock-wait sampling during each mixed HTTP revision and retained CSV evidence; fail if the sampler exits early. Verify the synthetic author starts and finishes in its original verified state, so an interrupted write batch cannot silently contaminate a subsequent revision. Connection counts are database activity samples, not proof of production pool sizing. New benchmark evidence still required.

### Wave 0–1 — benchmark artifact-confirmed corrections

- [Baseline job 147745091584](https://github.com/AIArmada/ilmu360/actions/runs/48141781578/job/147745091584) produced artifact 16208325241: synthetic PostgreSQL 19/PostGIS dump/restore and all nine table counts passed; Redis interruption/recovery passed; writer inventory generated successfully. The HTTP trial failed before serving any traffic: Caddy treated the generated filename as JSON, and Octane's testing-environment HTTP fake rejected the subsequent admin inspection. Launch the same verified binary directly with the explicit Caddyfile adapter and installed Octane worker entry point, matching Octane's environment/recycle settings. Preserve application testing-environment outbound HTTP safeguards, loopback-only binding and process-group cleanup. Log startup failures to the job as well as artifact. The rank experiment executed the before/after reads and writes but failed on malformed dollar delimiters in the traversal block; corrected both delimiters. No claim of mixed workload success or rank adoption from the failed run.

### Wave 1 — browser continuation and measured rank evidence

- Baseline rank artifact 16208325241: unindexed institution/speaker reads 11.433/5.757 ms; indexed bounded ranges 0.065/0.053 ms; 786,432/401,408 bytes. 1,000-row person status update 24.636 → 91.257 ms and WAL 2,058,714 → 2,631,081 bytes. Scale artifact 16205697197: unindexed reads 93.017/110.713 ms; indexed 0.177/0.125 ms; index bytes 3,891,200/7,749,632. Scale person status updates 48.759 → 56.512 ms; WAL 2,079,027 → 2,068,346 bytes. These are component-level single ordered trials, not route or concurrent acceptance evidence. Do not install a production index yet.
- Baseline writer inventory: 28 application manifests, 114 declared writer/resource pairs, 73 additional candidate files, 27 package ownership claims; 30 Commerce manifests, 261 declared pairs, 48 additional candidate files. All declared source paths resolved. Semantic audit still outstanding.
- Rotated web browse now uses the same authenticated keyset paginator and scope-bound token as the API, preserves the daily seed in Livewire URL state, retains numbered SEO pages within the bounded offset cap, and offers continuation beyond it. Cursor mode supports restart, clears continuation on filter/followed-set changes, and rejects incompatible search/name-order requests. For speaker upcoming-only, the only volatile server-derived Carbon binding is the current-clock predicate; preserve its SQL identity while allowing time to advance across requests. Exact totals remain current rather than snapshot counts. Added browser-component traversal regression. The old arbitrary session seed is no longer the web browse pivot; search and separate remote behavior still require parity audit. New-head Quality required.
- Prior-head [Quality 48141781936](https://github.com/AIArmada/ilmu360/actions/runs/48141781936) completed all 12 Pest shards, PHPStan, Rector, Pint, Chromium, workflow lint, Commerce namespace/targeted contracts and PG19 seeding successfully. Aggregate required Quality failed solely because historical shard-timing refresh was cancelled; no gate weakened. New-head full verification remains necessary.
- The benchmark Caddyfile now explicitly routes dynamic requests to the installed Octane worker (index and try-files settings from pinned Octane's own Caddyfile stub), not classic index.php request execution. Retains the repository's PHP ini and isolated service settings. No deployment config mutation.

### Wave 1 — consistent public speaker occurrence scope

- Consolidated the three previously duplicated person directory occurrence queries (counts, next speaker event, upcoming eligibility) into one owner-scoped public parent join and canonical public occurrence/involvement predicate. A private or unspecified involvement is not a public count or eligibility signal; event-level participation covers eligible occurrences, occurrence-level participation correlates to its own occurrence, and session-level participation additionally requires a public eligible session with matching event and occurrence. Existing count semantics (distinct upcoming occurrences, speaker-only next event) remain. Added regression for private and past-occurrence participation not making an otherwise public future occurrence count or qualify a speaker. Uses the scoped Event query instead of bypassing root owner scope through an unchecked raw parent join. New-head Quality required; further directory/hydration and package writer audit remains open.

### Wave 0–1 — four-tier rank traversal evidence and worker diagnosis

- [Quality 48144953734](https://github.com/AIArmada/ilmu360/actions/runs/48144953734) passed all twelve Pest shards, PHPStan, Rector, browser smoke, Commerce contracts, workflow lint and PG19 seeding; only Pint failed on a fully qualified name in the new speaker regression. Corrected the exact reported formatting.
- [Benchmark 48144953394](https://github.com/AIArmada/ilmu360/actions/runs/48144953394) now completes the rank experiment in **all four tiers**. Artifacts baseline 16206368684, growth 16207458682, scale 16206278936, stress 16208407819. Exact filtered institution/speaker traversals: 434/50, 1086/249, 2173/997, 4347/2494. Isolated scale reads: 82.787/92.992 ms unindexed → 0.137/0.127 ms indexed. Scale 1,000-person status update 48.831→139.101 ms; stress 27.205→71.343 ms. Baseline status update 34.608→84.024 ms. Index read effect is reproducible; write cost is material and noisy. Production adoption still requires real mixed route evidence, including actual filtered selection. Backup/restore and Redis recovery again passed.
- Both baseline and candidate launched four actual FrankenPHP workers successfully but the first /up request returned HTTP 500 with a truncated Octane BindingResolutionException (Target class [config] does not exist). This is not a passing application workload. Added a baseline-tier failure-only isolated CLI probe using the pinned Octane Worker and actual ApplicationFactory, capturing complete exception stacks without argument values and checking root container config across requests. The probe is diagnostic only, does not replace or modify the measured runtime, and preserves the CI/loopback/test database guards. No claim of a resolved underlying worker defect until evidence. External PostGIS environments remain inaccessible.
- Removed remaining per-session random directory seed constants and helper; both model scopes use the same date-derived rank pivot, and institution direct search propagates the caller's explicit daily seed through both PostgreSQL and remote-candidate ordering. Removed the obsolete institution rotation wrapper. Added model-scope regression across midnight. No old seed fallback or dual ordering policy. Remote parity/readiness remains a later milestone.
- [Baseline diagnostic job 147765258804](https://github.com/AIArmada/ilmu360/actions/runs/48147476245/job/147765258804) was blocked by HTTP 403 on the unauthenticated GitHub release-metadata API before seeding or worker launch. The workflow now passes its existing read-only GitHub token only to the official release metadata API, not to the public asset download; the installer still verifies the release digest and embedded PHP 8.6. Moved the independent baseline/candidate worker lifecycle probe after foundational seed but before the binary install, so it produces evidence even if release retrieval fails. Real mixed traffic continues to require the verified runtime; missing evidence never satisfies acceptance. No production deployment settings changed.

### Wave 0 — canonical write-path source audit: venue creation

- Inspected the current application save seams (SaveInstitution, SavePerson, SaveReference, SaveVenue and event SaveOccurrence/SaveSession/SyncEventSchedule) and the pinned package Venue model. Institution/person/reference/venue use a transaction and lock existing rows; occurrence/session actions delegate to Commerce; primary schedule synchronization uses the event model connection. The directory effects actions were inspected for all four entity directories. Found one concrete create-path bypass: SaveVenueAction suppressed all model events on initial persistence, preventing the model's StampVenueStatusTransitionAction and the registered after-commit VenueObserver from running (a no-address create has no address observer to incidentally invalidate the search). Restored the normal canonical save for create/update, relying on the model's UUID generation and keeping the deliberate quiet post-address slug correction. The observer is the single derived effect path, not duplicated in the save action. Added regression covering verified timestamps, prewarmed empty search and search-version bump. New-head CI required. Remaining writer caller/transaction audit (including import/bulk/relationship paths and all package actions) is still open; no claim that enumeration alone proves consistency.

### Wave 1 — separate direct schedule text candidate sets

- Refined the previous set-based event text predicate: the eligible occurrence-title and eligible session-title scans are now independent SQL candidate branches joined with UNION ALL inside the existing typed IN predicate, instead of an OR with a session relationship probe on every occurrence. Session branch requires the actual eligible occurrence and matching parent event id; each model query retains its package scope. Duplicate parent IDs are harmless within membership (added a fixture matching both branches and retained the two-page exact-count assertion). This allows PostgreSQL to filter by title before probing a session's parent; it targets the observed costly direct no-match schedule scan, but no speed claim before a fresh actual plan. No new index or compatibility implementation.
- Pinned Events source audit: CreateEventOccurrenceAction creates a single occurrence and emits its domain event after commit; UpdateEventOccurrenceAction and Create/UpdateEventSessionAction own transaction and locking boundaries; SyncPrimaryEventOccurrenceAction uses the event connection transaction; SyncEventInvolvementsAction serializes its scoped writes with the parent event lock. App SaveOccurrence/SaveSession delegate and enforce event-scoped resolution, while SyncEventSchedule wraps primary occurrence and time expression writes on the event connection. Default-connection package calls still require cross-connection/outer transaction evidence; do not treat these inspected seams as exhaustive invalidation proof.

### Wave 0–1 — persistent worker failure isolated to shared package path

- [Quality 48148775368, Rector job 147770296525](https://github.com/AIArmada/ilmu360/actions/runs/48148775368/job/147770296525) reported one assertion style change in the new venue lifecycle regression. Applied the exact Rector suggestion, retaining the empty-search assertion. Pint had passed on the predecessor; new-head Quality is required.
- [Benchmark 48148046709, baseline job 147767294545](https://github.com/AIArmada/ilmu360/actions/runs/48148046709/job/147767294545) independently reproduced the worker failure in both revisions. The complete stack identifies Commerce `FilamentCommerceSupportServiceProvider::packageRegistered` request listener → `NavigationConfigurator::refreshForRequest` → Spatie database settings → Eloquent DatabaseManager with a container missing `config`. Error reporting itself hits the same missing binding. Authenticated runtime retrieval succeeded and actual HTTP still failed. This is shared baseline infrastructure/runtime behavior, not evidence of a discovery query failure or a successful workload. Investigate the pinned package and Octane container lifecycle before any companion fix; no bypass or change to acceptance gates. Growth and scale comparisons also failed; stress was still running at inspection.

### Wave 0 — linked Commerce Octane lifecycle remediation

- Opened draft [Commerce #115](https://github.com/AIArmada/commerce/pull/115) at `e8b9857` against current main. The pinned and current-main FilamentCommerceSupportServiceProvider and NavigationConfigurator blobs are identical. Pinned Octane v2.26.0 registers its configured listeners during boot, including CreateConfigurationSandbox and GiveNewApplicationInstanceToDatabaseManager; the Commerce listener was registered during package registration. The companion changes only registration timing to application booted, retaining the optional dependency guard and canonical refresh. This is a source-backed remediation candidate, not a verified fix. Existing package tests and actual downstream Worker and FrankenPHP lifecycle regression remain required. No Commerce repin or merge: the comparison workflow currently checks identical dependency manifests and pin, so the controlled corrected-dependency baseline must be coordinated before rerunning comparative performance acceptance.
- Rector correction committed at `ffc372a`; [Quality 48149321751](https://github.com/AIArmada/ilmu360/actions/runs/48149321751) was pending at inspection. No production index or infrastructure change.

### Wave 0 — matched-dependency companion trial and strict worker evidence

- [Commerce #115 CI 48149724370](https://github.com/AIArmada/commerce/actions/runs/48149724370) passed active static analysis and Dune architecture; the selective workflow skipped Pest shards. No claim of package behavioral coverage. [Ilmu360 Quality 48149798539](https://github.com/AIArmada/ilmu360/actions/runs/48149798539) at `ad87a8e` passed Pint, Rector, PHPStan, Chromium, workflow lint, Commerce namespaces and both real-driver shards at inspection; other jobs were still running.
- Dedicated label `benchmark-discovery-octane` runs the existing four-tier comparison with the exact unmerged Commerce #115 provider blob on both baseline and candidate, leaving the authoritative dependency pin and normal benchmark unchanged. Requires the original pinned provider blob, clean sibling checkout, exact fetched revision, exactly one changed source path and both vendor symlinks resolving to that same path; records patch and revision metadata in each artifact. The ordinary dependency equality guard remains unchanged. This is a disposable matched-source experiment, not a production repin or final release evidence; remove the special trial branch of the workflow after coordinated dependency integration.
- The independent real Octane worker probe now checks sandbox configuration and an actual database connection after every handled request, flags WorkerErrorOccurred even when a response was already sent, and records both diagnostic exit statuses. The workflow still collects actual HTTP and rank evidence on diagnostic failure, but separately fails the baseline gate if either diagnostic fails. Persisted navigation change/reload behavior and latest-head CI remain unverified. No production index, backfill or deployment.

### Waves 0–1 — canonical quick-add venue writer and public venue eligibility

- Found a second creation seam in `CreateVenueAction`: it generated an explicit random UUID and suppressed all model events before and after relation writes. Quick-add now delegates the distinct pending/public creation policy and address/social payload to the owning `SaveVenueAction`, removing duplicate persistence, slug normalization, transaction and quiet-save code. Removed the obsolete direct table-writer claim. The normal status stamp and after-commit discovery invalidation now run for no-address quick-add as well as admin creation. Regression checks pending/public status, timestamp, generation change, exclusion from verified-only directory search and inclusion in active public catalog.
- Found concrete visibility leakage in `VenueDirectoryQuery`, `VenueSearchService` direct/fuzzy IDs and `EloquentPlaceCatalog::venues`: verified private venues (and pending private in catalog) were admitted by status alone. Added one owning model public-visibility scope, used for browse/direct/fuzzy directory selection, cached search IDs and public catalog. Preserved verified-only directory vs verified/pending catalog semantics, left distinct admin/authoring candidates untouched and made catalog name ties deterministic. Added public/private fixtures, exact total and prewarmed-cache revocation regression, plus unfiltered/filtered catalog regressions. This slice does not certify all venue detail, related event hydration, or all write-flow lookups; those remain separate eligibility/caller audit work. Full latest-head CI and real-driver behavior remain required.
- [Four-tier matched Commerce source trial 48150810870](https://github.com/AIArmada/ilmu360/actions/runs/48150810870) was launched at `daf1b20`; all four tiers reached foundational seeding after the exact source overlay at inspection. No performance or worker success inferred. Requested targeted Commerce Pest via the existing `run-tests` label on #115.

### Wave 1 — remove obsolete session-seed test caller

- [Quality 48149798539, shard 4](https://github.com/AIArmada/ilmu360/actions/runs/48149798539/job/147773853600) completed with exactly one failed test, `InstitutionResultsTest` still referencing the deleted `PUBLIC_DIRECTORY_SESSION_KEY`; other eleven Pest shards, browser, PG19 seed, package contracts and static checks passed. Migrated that test to the canonical date-derived rank with a frozen clock and independent component mount; no restoration of the deleted session API. Latest-head full verification is required.
- [Commerce #115 targeted CI 48150915289](https://github.com/AIArmada/commerce/actions/runs/48150915289) completed successfully with the `run-tests` label: selected Pest shard, static analysis, Dune architecture and required CI passed. Actual downstream worker acceptance is independent and still pending.

### Wave 0 — actual persisted navigation lifecycle regression

- Commerce #115 package CI remains green. The matched four-tier trial 48150810870 reached the actual HTTP comparison across all four tiers; job logs were not yet available at inspection. The earlier diagnostic step records exit status but its success is not proof until the explicit gate reads those statuses.
- Extended the real pinned Octane Worker diagnostic to read the original navigation settings in a separate bootstrapped PHP process, exercise repeated real public requests, then persist two successive group/item changes via Commerce's canonical SaveNavigationSettings action in that separate process. The *same* worker must observe each update on /up and /majlis, see restoration on subsequent requests, retain usable database/config bindings, and never contaminate its root config. The disposable guard applies to both processes; original settings are restored on success and attempted on failure. No simulated Octane events or vendor mocks. This is a genuine regression test, not yet a passing result.
- Added a focused `verify-octane-navigation` label to run the same matched-source preparation and strict worker gate on the baseline tier only, without synthetic scale fixtures or long mixed workload. Normal benchmark labels retain all four tiers and complete workload. The temporary companion source overlay and label should be removed after the package is integrated; the actual lifecycle regression remains. No production repin or merge.

### Wave 0 — Commerce #115 real-worker acceptance passed

- [Focused verification 48152875203, job 147784373693](https://github.com/AIArmada/ilmu360/actions/runs/48152875203/job/147784373693) completed successfully against the exact `e8b9857` provider blob, unchanged dependency manifests and original `ea142e1` pin. Both baseline and candidate diagnostics exited 0. Each performed 13 requests, all status 200 with root config bound, and a sandbox DB probe after every response. The same worker observed two successive persisted group/item changes, restored the original settings and passed root-config isolation. The explicit diagnostic exit gate and artifact upload passed. This proves the independent Commerce lifecycle remediation; it is not four-tier mixed workload acceptance.
- Commerce #115 marked ready for review, with package acceptance gates and exact logs recorded; unmerged pending explicit authorization. Comparing current Ilmu360 Commerce pin to the companion head shows two commits and five files (four affiliate-network files plus the provider), no Composer or migration changes. After authorized merge, inspect resulting main delta, repin both comparison contexts to the same verified dependency revision, preserve provenance of original app baseline and common dependency revision, remove temporary overlay/label path, and rerun actual downstream regression and quality/performance gates. No unchecked manifest drift.
- [Quality 48151782040](https://github.com/AIArmada/ilmu360/actions/runs/48151782040) at `d071fa5` passed all twelve Pest shards, browser, Rector, Pint, PHPStan, namespace and integration contracts, workflow lint and DatabaseSeeder. Aggregate failed solely because the historical shard-timing job was cancelled (see aggregate job 147785133966). Not a test failure and not a fully green aggregate. Latest-head Quality and four-tier comparison 48150810870 remain in progress at inspection. No production index or deployment change; Wave 0–1 release gates remain open.
