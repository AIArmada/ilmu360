# Public discovery benchmark evidence

This document describes how public discovery release evidence is collected and
classified. It does not change application behavior or performance targets.

## Hosted functional release gate

`.github/workflows/discovery-benchmarks.yml` is called by Quality on the
reviewed `.github/discovery-normalized-revision` pin (Baseline and Growth
tiers). Each tier runs the exact pinned comparator and candidate against the
same seeded disposable PostgreSQL 19 / PostGIS / Redis fixture with the same
FrankenPHP binary and workload:

- 21 public scenarios × 100 requests per case (2,100 concurrent requests) plus
  the deterministic first pass.
- 33 successful concurrent canonical two-transition write batches (66
  committed writes), with independently checked PostgreSQL deadlock counts
  unchanged across each trial.
- HTTP 200, populated schedule content, rendered schedule telemetry, exact
  fixture report, exact revisions, dependency lock/path provenance and schema
  migration provenance.
- Per-trial PostgreSQL temporary-file counters and server logs. Both measured
  trials enable session-level `log_temp_files=0` on the guarded disposable
  benchmark database, recording spill sizes and SQL where PostgreSQL supplies
  statement context. These logs are diagnostic evidence, not new acceptance
  thresholds; no production database setting is changed.
- Hosted Growth runs additionally collect post-workload, read-only `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` for the actual browse, nearby and search schedule selection queries under `candidate-spill-plans/`. Cache resets and plan execution occur after the measured trials and their semantic, backup and lifecycle checks. Controlled repetitions and existing release thresholds are unchanged; the plan step reports capture errors independently.
- The upcoming chronological and distance schedule paths materialize matching rows once, aggregate the exact total and earliest end, and select the ordered page within the same SQL snapshot, including out-of-range pages. On the preceding exact-head Growth diagnostic, the read-only repeatable-read comparison of the materialized CTE and window query passed ordered result parity for browse, nearby and search; temporary block writes fell from 1,343 to 1,121, 2,972 to 883, and 437 to 0, respectively. Subsequent capture reports measure the production query directly; these results do not certify release latency.
- Independent worker lifecycle, live worker telemetry, Redis interruption
  recovery and PostgreSQL backup/restore verification for both release tiers.
- Semantic parity for the eight `majlis-*` schedule scenarios, including the
  independent exhaustive nearby two-page oracle and rollback-only
  international (`SG`) oracle.

The final hosted gate requires `release_evidence_valid`. The exact historical
comparator may be marked unavailable for a narrowly scoped execution
deadline, never for an unexplained transport failure. Policy v11
recognizes the existing request-correlated PostgreSQL statement timeout
(HTTP 500, configured 25-second statement timeout, independently matching
PostgreSQL and application logs) and, only on Growth's observed historical
`majlis-typo` and `institusi-typo` requests, a PHP execution timeout. The PHP
case requires HTTP 500, the exact 30-second fatal exception, a single access
record matching request ID and URI with a duration at the execution deadline,
and the corresponding FrankenPHP baseline worker termination/restart
(exit 255). Statement and PHP timeouts are classified separately, with
independent PostgreSQL evidence still mandatory for each statement timeout.

The 30-second application and benchmark request budget, 25-second statement
timeout, concurrency, 100 requests per scenario, 33 successful mixed write
batches, and total scheduling duration are unchanged. Only those two serial
Growth comparator requests may collect a late failure response for five
additional seconds, to avoid losing a fatal HTTP 500 to the client/server
deadline race. A successful response outside the original 30-second budget
is rejected. No candidate request, concurrent request, other route, or
controlled-certification criterion receives this grace.

All 21 first-pass scenarios must be classified, every unaffected scenario must
complete all 100 concurrent requests, and all 33 mixed write batches must
succeed. If a known PostgreSQL-timeout scenario passes first-pass screening
but fails during concurrency, the runner retains the complete batch's client
samples and unique request IDs. Isolation is allowed only for a sole failed
HTTP 500 in that batch, with matching access records for every request, a
single application SQLSTATE 57014 statement-timeout error with the expected
SQL shape, and an independent PostgreSQL ERROR/STATEMENT pair of that shape
within two seconds of the failed access. The failed scenario is omitted only
from subsequent rounds; all its prior successes and failed request remain
in the raw report, and its partial metrics are not comparable. The validator
reconciles the exclusion round against the exact per-scenario and global
request counts. Every peer access must match its canonical scenario URI,
HTTP status and observed duration; its successful sample must have valid
timing and payload evidence. Every statement timeout, including first pass, must have one distinct
independent PostgreSQL ERROR/STATEMENT pair matching its SQL shape and
access timestamp within two seconds. Unrelated cancellations and reuse of
the same cancellation across requests are rejected. Complete
reports containing contradictory failure records are rejected. All measured
GETs require a direct HTTP 200, nonempty response and valid timing evidence:
redirects are not followed, and the minimum successful response size is
retained and validated for complete and partial reports. No generic
concurrent failures or concurrent PHP timeouts
are exempted. This is partial historical comparison, not a complete
comparator certification. Malformed, forged, missing, unrelated HTTP failures, untyped transport
errors, incorrect counts and failed writes remain blocking. An eligible
comparator is recorded as `unavailable_workload_timeout`, with each excluded
scenario and timeout kind explicitly reported; `full_parity` remains false,
unavailable metrics are `not_comparable`, and no speedup is claimed for them.
Valid matched complete cases still use the material regression rule strictly
above `max(50ms, 20% of baseline)` on either p95 metric; a material regression
in any valid matched scenario fails hosted release acceptance.

Baseline semantic reader failures are accepted only for a typed
`statement_timeout` on `majlis-nearby` covered by the candidate's independent
exhaustive nearby oracle. A timeout on any other semantic scenario requires an
independent authoritative expected-result oracle or the run fails.

The existing 600ms TTFB / 1000ms HTTP and per-scenario targets are reported
objectives on variable GitHub-hosted runners, not hard hosted-CI latency gates.
Objective misses and material regressions remain in `latency-comparison.json`
and in the final gate output. Objective misses alone are informational;
material regressions in valid matched cases are blocking. Controlled-hardware certification is reported as
`unverified` whenever it was not explicitly performed.

## Manual diagnostic mode

`workflow_dispatch` supports `workload` (`release`, `scale`, `stress`), `mode`
(`mixed`, `profile`) and `diagnostics`. `scale` and `stress` remain
informational capacity characterization. Scale/Stress capacity runs report
objectives without becoming identical-hardware release gates.

Expensive diagnostics are opt-in with `diagnostics=true`: SQL execution-plan
captures, rank and query index experiments, mixed-writer generation contention,
and Chromium mobile UX measurement are not repeated automatically by release
CI. Profile cache measurements require explicit `mode=profile`. No diagnostic
step uses `continue-on-error` to mask failures.

## Controlled runner certification

Controlled-hardware certification is a separate, opt-in manual mode. It runs
on an explicitly controlled non-hosted runner (a dedicated self-hosted Actions
runner or controlled local runner environment) with the same fixture,
data-tier seeding, pinned comparator, exact candidate revision, FrankenPHP
binary, workload, semantic oracles and existing budgets. Request it with:

- `runner`: dedicated self-hosted runner label (default `ubuntu-latest`).
- `runner_class`: `controlled_self_hosted` or `controlled_local` (default
  `unverified`).
- `repetitions`: integer `>= 3` (default `1`; only valid with a controlled
  class).

`scripts/run-controlled-discovery-benchmark.sh` executes the repetitions and
`scripts/prepare-controlled-discovery-evidence.py` validates each repetition's
strict complete matched comparator, objectives-within-target, no material
regression, full semantic parity and dependency provenance. It writes
hash-bound `controlled-evidence.json` plus
`repetitions/<n>/latency-comparison.json`. Controlled certification is emitted
only when every repetition passes the existing budgets with no target changes.
GitHub-hosted runners (`RUNNER_ENVIRONMENT=github-hosted`) cannot emit
certification and remain explicitly `unverified`; the final gate fails if
certification was explicitly requested but not achieved.

Controlled evidence requires recorded hardware and runtime metadata from the
actual runner environment, the exact pinned comparator revision, the exact
candidate revision, the release tier, at least three completed repetitions,
one strict summary per repetition, and no objective misses or material
regressions. `controlled_certification.status` is `certified` only when all of
these conditions hold; otherwise it is `unverified` (not performed, incomplete
attestation or hosted runner) or `failed` (controlled run did not meet strict
evidence requirements). It never changes the policy targets.

## Companion Blood CLI (`tools/ilmu-bench`)

An official native Blood companion CLI lives in `tools/ilmu-bench/` (launcher at
`bin/ilmu-bench`, Composer scripts `composer ilmu-bench:build` and
`composer ilmu-bench:test`). It tracks source, lockfile, docs, and tests in Git
while keeping the compiled platform-specific binary and build artifacts ignored
(same convention as `/frankenphp`).

It implements the `discovery-v11` policy, canonical scenario list, streaming-TTFB
concurrent HTTP runner (with Prometheus `0.0.4` export), rendered-HTML and
telemetry verifiers, trial comparator, and deterministic `.tar.zst`/`.tar.gz`
evidence bundler. See `tools/ilmu-bench/README.md` for subcommands and usage.

Blood TLS 1.3 is pre-alpha/unaudited; run `ilmu-bench run` against loopback HTTP
(or behind Caddy/nginx TLS termination) in disposable test environments only.
The pinned comparator's forensic server/PostgreSQL timeout log classifier and
controlled-hardware replay attestation remain in Python
(`scripts/verify-discovery-benchmark.py` and
`scripts/summarize-discovery-benchmark.py`).
