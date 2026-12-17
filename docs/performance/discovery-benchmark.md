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

The final hosted gate requires `release_evidence_valid`. A pinned comparator
workload failure is eligible for the comparator-unavailable classification only
when the report is an incomplete release-tier HTTP 500 failure at the configured
statement timeout, both the comparator application log and independent
PostgreSQL log contain the actual statement-timeout message, and the partial
trial contains no unrelated HTTP failures, failed write batches, or invalid
successful schedule content. Generic SQLSTATE 57014 cancellation is not a
statement-timeout proof.
Malformed, forged, missing, transport, non-HTTP, wrong-count or untyped failure
evidence is rejected. When eligible, the comparator status is recorded as
`unavailable_workload_timeout`, baseline state is reset, and the candidate trial
still runs. Unavailable comparator metrics are explicitly marked
`not_comparable`; `full_parity` is false and no speedup is claimed. Valid
matched complete cases still use the material regression rule strictly above
`max(50ms, 20% of baseline)` on either p95 metric; a material regression in
any valid matched scenario fails hosted release acceptance.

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
