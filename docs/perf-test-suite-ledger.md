# Test suite performance ledger

Base: `refactor@2e24850033194eaa80381f686c59a6bcffb6ef9e`. Working branch: `perf/test-suite-optimization`.

## Wave 0 — baseline (partial)

[Quality run 47618265915](https://github.com/AIArmada/ilmu360/actions/runs/47618265915), attempt 1, push, exact base SHA, 18/18 Pest shards green, 29 jobs green. The shard script uses --no-tia and automatic CPU-based allocation. Runners labelled ubuntu-latest.

| Metric | Baseline | Final |
| --- | ---: | ---: |
| All job elapsed times summed (not rounded billing) | 61m 02s | Pending |
| Per-job rounded minute estimate (not billing API) | 77 min | Pending |
| Shard job elapsed sum | 52m 25s | Pending |
| Shard Pest step elapsed sum | 35m 06s | Pending |
| Shard non-Pest overhead sum | 17m 19s | Pending |
| Shard PHP/Composer setup sum (subset of overhead) | 7m 07s | Pending |
| Slowest shard job | 3m 29s | Pending |
| Slowest Pest step | 2m 33s | Pending |
| Summed JUnit testcase times | Pending | Pending |
| Individual worker elapsed times | Pending | Pending |
| Test identities/datasets/assertions/skips/incomplete | Pending | Pending |
| SQL queries, migrations, initialization, conversion jobs, peak memory, worker distribution | Pending | Pending |

Per-shard job/Pest step seconds (shards 1–18): 172/110, 136/85, 179/118, 161/90, 132/80, 197/141, 158/97, 120/68, 209/153, 196/141, 168/110, 198/143, 162/100, 166/111, 205/149, 192/128, 191/135, 203/147.

18 JUnit timing artifacts exist on the baseline run; exact parity and diagnostic metrics are not yet extracted. Do not treat job wall time as summed test execution time or actual billed time. Cache hit state and runner CPU count still require log verification.

## Wave status

| Wave | Status | Verification |
| --- | --- | --- |
| 0 | Partial | Exact-base run and job durations verified; JUnit and profiling outstanding |
| 1 | In progress | Worker XML deprecation, canonical user factory and batched language inserts implemented; CI pending; projection and image helper outstanding |
| 2 | Pending | Audit mutable fixtures before native committed baseline |
| 3 | Pending | Explicit tiers and SQL guard |
| 4 | Pending | Split using JUnit timings; verify identities and partition |
| 5 | Pending | Individual RBAC/media/bulk fixture audit |
| 6 | Conditional | Only with measured evidence |
| 7 | Pending | Static, isolation, parity and exact-head full Quality |

Hard constraints: PostgreSQL 19 only; 18 shards and automatic worker allocation; Pest closures; no compatibility, legacy, leftovers, backfill or warning suppression; preserve every original test, assertion and real-driver proof; no production testing branches or Commerce changes; preserve PR #12 worker identity and reset-mode safeguards. Draft without run-tests until full benchmark is warranted.
