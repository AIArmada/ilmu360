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
