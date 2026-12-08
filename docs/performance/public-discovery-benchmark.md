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

Repeat against the baseline and candidate revisions with identical fixtures and environment settings at each approved tier. The report includes first-pass and concurrent request latency, TTFB, response wire bytes and errors by scenario. A nonzero exit indicates HTTP/network failures. The first pass is not guaranteed cold; isolate and explicitly reset infrastructure outside this tool for controlled cold trials. This runner does not measure browser LCP/INP/CLS, selection/hydration latency, SQL execution plans, concurrent writes, or search recall. Those remain independent acceptance gates. The report stores scenario IDs rather than URLs or search terms. Do not record credentials in environment metadata.

## Environment verification and application timing

Run `php artisan discovery:verify-database` against each environment, including a restored backup. The read-only check requires PostgreSQL major 19, enabled application PostGIS config, installed `pg_trgm` and `postgis`, and verifies spherical geography distance, KNN equivalence and radius boundary behavior using synthetic points. It exits nonzero on missing prerequisites or mismatches. Record the actual command output by environment; the command is not evidence that an environment has been checked until it runs there. Production invocation is read-only and must use the approved operational connection; do not seed production.

For isolated schedule benchmark trials, set `DISCOVERY_PERFORMANCE_LOGGING=true` before boot/reload. The structured `Discovery schedule performance` event emits selection and hydration milliseconds separately, engine, selected/hydrated counts and zero-result flag. Selection includes cache handling and SQL totals. No raw search, request URLs, filter values or record IDs are passed to the logger. This opt-in diagnostic is disabled by default; capture log transport overhead separately. Other surfaces and fallback/cache-outcome metrics remain outstanding.

The full-suite `Verify DatabaseSeeder` CI job now installs the PostgreSQL 19 PostGIS package in its disposable service container, enables the application's spatial configuration, seeds the isolated database, and executes `discovery:verify-database`. Installation or contract failure fails the job. This is one CI environment check, not evidence for all shards, local Herd, staging, production or backup/restore. The package availability and successful execution must be confirmed by CI.

`DISCOVERY_PERFORMANCE_LOGGING=true` additionally emits `Discovery directory page performance` for direct SQL pages on `/institusi`, `/penceramah`, `/rujukan`, and `/tempat`. `page_query_ms` includes page selection and Eloquent eager hydration together; `count_ms` measures total calculation, and `count_executed` distinguishes an independent count from short-page inference. No additional SQL is issued for the metric. Candidate-path and card-fact timings are not included in this event; use the HTTP runner for total request cost.
