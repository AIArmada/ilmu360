# Public discovery benchmark runner

`scripts/benchmark-public-discovery.py` is a retained, standard-library-only HTTP measurement tool for the five public discovery surfaces. Run it only against an isolated, disposable environment; it does not seed, mutate, flush or provision a database.

Before running, use the actual database to verify the four dataset counts and create a JSON fixture report with `counts` (events, occurrences, institutions, persons) and `environment` (PHP and PG versions, PostGIS, CPU/RAM, database settings, Octane workers, cache settings, and workload notes). Do not substitute target numbers for observed counts.

Example (after independently creating and verifying the baseline fixture):

```sh
python3 scripts/benchmark-public-discovery.py \
  --base-url http://127.0.0.1:8000 \
  --tier baseline --fixture-report /tmp/discovery-fixture.json \
  --revision "$(git rev-parse HEAD)" --workers 4 \
  --requests-per-case 100 --output /tmp/discovery-baseline.json \
  --confirm-disposable-environment
```

Repeat against the baseline and candidate revisions with identical fixtures and environment settings at each approved tier. The report includes first-pass and concurrent request latency, TTFB, response wire bytes and errors by scenario. A nonzero exit indicates HTTP/network failures or incomplete sampling. The report is atomically checkpointed as requests finish; `complete`, `expected_concurrent_requests`, `completed_concurrent_requests`, and `missing_concurrent_requests` distinguish a full trial from partial evidence. The scheduling deadline defaults to 1,500 seconds; a running batch may finish after that deadline. Each randomized round attempts all scenarios once, preserving the requested sample count when complete. Never use partial percentiles as acceptance evidence. The first pass is not guaranteed cold; isolate and explicitly reset infrastructure outside this tool for controlled cold trials. This runner does not measure browser LCP/INP/CLS, selection/hydration latency, SQL execution plans, concurrent writes, or search recall. Those remain independent acceptance gates. The report stores scenario IDs rather than URLs or search terms. Do not record credentials in environment metadata.

## Environment verification and application timing

Run `php artisan discovery:verify-database` against each environment, including a restored backup. The read-only check requires PostgreSQL major 19, enabled application PostGIS config, installed `pg_trgm` and `postgis`, and verifies spherical geography distance, KNN equivalence and radius boundary behavior using synthetic points. It exits nonzero on missing prerequisites or mismatches. Record the actual command output by environment; the command is not evidence that an environment has been checked until it runs there. Production invocation is read-only and must use the approved operational connection; do not seed production.

For isolated schedule benchmark trials, set `DISCOVERY_PERFORMANCE_LOGGING=true` before boot/reload. The structured `Discovery schedule performance` event emits selection and hydration milliseconds separately, engine, selected/hydrated counts and zero-result flag. Selection includes cache handling and SQL totals. No raw search, request URLs, filter values or record IDs are passed to the logger. This opt-in diagnostic is disabled by default; capture log transport overhead separately. Other surfaces and fallback/cache-outcome metrics remain outstanding.

The full-suite `Verify DatabaseSeeder` CI job now installs the PostgreSQL 19 PostGIS package in its disposable service container, enables the application's spatial configuration, seeds the isolated database, and executes `discovery:verify-database`. Installation or contract failure fails the job. This is one CI environment check, not evidence for all shards, local Herd, staging, production or backup/restore. The package availability and successful execution must be confirmed by CI.

`DISCOVERY_PERFORMANCE_LOGGING=true` additionally emits `Discovery directory page performance` for direct SQL pages on `/institusi`, `/penceramah`, `/rujukan`, and `/tempat`. `page_query_ms` includes page selection and Eloquent eager hydration together; `count_ms` measures total calculation, and `count_executed` distinguishes an independent count from short-page inference. No additional SQL is issued for the metric. Candidate-path and card-fact timings are not included in this event; use the HTTP runner for total request cost.

## Synthetic fixture generation

Create a dedicated PostgreSQL 19 database named `ilmu360_discovery_benchmark` on an isolated local service with PostGIS enabled. Run application migrations and only the foundational Malaysian geography/role/catalog seeders; the six domain tables must be empty. Do not use the demo DatabaseSeeder or a copy of production data. Set the actual local PostgreSQL connection environment (PGHOST, PGPORT, PGUSER, PGPASSWORD). The generator rejects non-loopback hosts, fixes the database name, checks the major version/extensions/empty domain tables within a transaction, and never truncates or updates existing rows. It is a test-data-only SQL loader, not a production writer, migration or backfill.

```sh
python3 scripts/seed-public-discovery.py \\
  --tier baseline --clock 2026-12-08T00:00:00Z \\
  --environment /tmp/discovery-environment.json \\
  --output /tmp/discovery-fixture.json --confirm-disposable-environment
```

Use a reference clock appropriate to the actual trial; freeze/hold the measurement clock for the baseline/candidate comparison. The loader creates the exact four tier counts, five weekly occurrences per event, synthetic Malay/Arabic/Jawi search terms, skewed institutions and speakers, dense and sparse addresses, missing geocodes, non-public roots/relations, featured occurrences, reference work/edition families, and event/venue links. The previously unspecified venue/reference targets are one-half the institution target and one-quarter the person target respectively. It records observed counts and PostgreSQL settings rather than claiming requested counts. Reuse one resulting database snapshot for baseline and candidate: UUIDv7 IDs are not reproducible across independent seeds. The script does not verify all domain relationships, browser/search correctness, or write-load behavior; those are separate gates. See the implementation ledger for execution evidence and remaining gates.

## Browser payload measurements

The existing Chromium CI job runs `node scripts/measure-public-assets.mjs "$VERIFY_APP_URL" "$VERIFY_ARTIFACT_DIR/public-assets.json"` against the disposable verification server. It measures each public route and homepage in a fresh guest browser context, recording decoded HTML and deterministic gzip-equivalent bytes, inline script/style and Livewire snapshot bytes, and loaded same-origin script/style resources (including dynamically imported assets loaded by the load event). External origins and non-GET requests are excluded and reported, not treated as zero-cost resources. The gzip numbers are compression estimates, not observed wire transfer sizes; the document includes the inline payloads, so do not sum them again. This is a direct-load guest payload inventory, not LCP/INP/CLS, authenticated navigation, or interaction-time request measurement. Report failures and inspect the runtime-verification artifact before claiming any target has passed.

## Dedicated CI comparison

The `Discovery benchmarks` workflow runs only on an explicit `benchmark-discovery` label event for a same-repository PR (or manual dispatch after the workflow is available). It creates a separate PostgreSQL 19/PostGIS and Redis service for each of the four approved tiers, rejects differences in dependency locks or application migrations against the approved baseline revision, installs both checkouts, seeds the exact synthetic tier, then runs baseline and candidate against the same data on the same runner. Reports include actual fixture counts, hardware and PostgreSQL settings, HTTP timing/error distributions, application timing logs where instrumented, and cumulative database statistics. The Redis payload database and Laravel database cache are cleared between revisions, on the disposable services only. The first pass is not a cold database measurement; baseline runs first and warms shared buffers. The PHP CLI server is not Octane. This is an initial diagnostic comparison, not the complete final benchmark: realistic Octane/Redis configuration, frozen application time, cold and warm repetitions, exact EXPLAIN plans, read/write mixes and production-like hardware remain necessary. No ordinary CI shard changes. Use the uploaded artifact for each tier even when HTTP failures occur; do not interpret a failed run or missing report as acceptance.

## PostgreSQL execution-plan capture

The comparison runner now also launches a separate PHP process for each selected guest route and revision, clears disposable Redis and database caches before each capture, records actual Laravel query counts, query time and PHP peak memory, and replays the three slowest distinct domain SELECT statements with `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` on the same fixture. Each EXPLAIN is read-only and limited to 30 seconds; each capture process is limited to 180 seconds. Missing domain queries, non-200 responses, timeouts and SQL errors fail the comparison and preserve available evidence. This is an isolated diagnostic sample, not exhaustive coverage or a cold PostgreSQL buffer measurement. Do not run this diagnostic on production data.

## Bounded comparison diagnostics

The baseline tier of run [48035778584](https://github.com/AIArmada/ilmu360/actions/runs/48035778584) completed; growth, scale and stress reached the 90-minute job timeout. Each revision now has a 25-minute HTTP scheduling budget and a 28-minute process timeout, after which the existing independent execution-plan captures still run. The dedicated benchmark job has a 180-minute envelope to accommodate both revisions, plan captures, fixture setup and artifact upload. All requested sample counts and acceptance budgets remain unchanged; a partial trial is explicitly failed, not accepted. The diagnostic sample schedule uses randomized rounds instead of queuing the entire workload. No changes to ordinary CI shard allocation or production timeouts. The new benchmark regression tests execute before expensive fixture loading.

## Rank experiment and compact diagnostics

The dedicated benchmark job logs fixed scenario identifiers, sample completeness, latency percentiles, status counts, sampled query counts and PHP peak memory, in addition to retaining the machine-readable artifacts. Partial results are diagnostic only. After the comparison, the disposable PG19 database runs `scripts/benchmark-discovery-rank.sql` in a single rolled-back transaction to compare unindexed ring sorting and two bounded indexed ranges; build time and index storage are recorded. This deliberately does not change application migrations or the baseline/candidate HTTP comparison. It tests the rank component only; use complete route plans, representative filters, write costs and measured latency before adopting an index or range query in production.

Artifact inspection corrected an earlier false positive: run 48052264586 contained no plan JSON in any tier because the explicit Laravel HTTP-kernel bootstrap lacked a bound request. The capture script now binds the actual request before bootstrap, and the comparison fails if a scenario report is missing or empty even when the PHP process exits successfully. The workflow explicitly sets APP_DEBUG and CLOCKWORK_ENABLE false. Refer to the modernization ledger for actual predecessor HTTP sample/error counts; the larger-tier results are incomplete and cannot establish latency improvements.

The rank experiment also compares identical 1,000-row institution/person inserts and subsequent timestamp/status updates before and after adding the candidate indexes, with `EXPLAIN (ANALYZE, BUFFERS, WAL, FORMAT JSON)`. Each write trial rolls back to its savepoint; the entire experiment, including indexes, rolls back. The ordered trial is diagnostic: the second trial may benefit from warmed pages or encounter dead tuples from the first, and raw SQL excludes domain side effects. It is not a concurrent production write-cost measurement. The experiment additionally walks both indexed rank segments in bounded keyset batches for sparse pending institutions and featured eligible speakers, requiring exact equality with the canonical sorted population. This proves only the SQL component on unchanged fixtures; application cursor signing, criteria binding, live mutations, and browser/API continuation remain separate requirements. No schema, source-data mutation or production index is introduced.
