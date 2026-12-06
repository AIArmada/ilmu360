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
| Summed JUnit testcase times (18 shards) | 7,105.197043s (118m 25.197s) | Pending |
| Sum of 72 Pest worker-reported durations | 7,117.55s (118m 37.55s) | Pending |
| Test cases / unique identities / dataset rows / assertions / skips | 5,928 / 5,928 / 899 / 39,414 / 4 | Pending |
| SQL queries, migrations, initialization, conversion jobs, peak memory, worker distribution | Pending | Pending |

Per-shard job/Pest step seconds (shards 1–18): 172/110, 136/85, 179/118, 161/90, 132/80, 197/141, 158/97, 120/68, 209/153, 196/141, 168/110, 198/143, 162/100, 166/111, 205/149, 192/128, 191/135, 203/147.

All 18 JUnit timing artifacts were downloaded and parsed. 605 files, 210 dataset-bearing test definitions, zero duplicate identities, zero failures/errors. Identity SHA-256: `b8d6e09b72ee21d3421d01780ab09a59086f8037ae20d7dd8c459b06ab3ddb06` (sorted file path before ::, tab, testcase name, newline, UTF-8, including trailing newline). JUnit records four skips and does not distinguish incomplete tests in these reports; separate focused/renderer/browser partitions are not included in these counts. Existing skipped identities: Wave2InfrastructureTest (real Redis fill and queue), SpatialDiscoveryFiltersTest (nearby event distance), RefactorLedgerTest (resolvable verified commit). Diagnostic metrics remain outstanding. Do not treat job wall time as summed test execution time or actual billed time. All 18 shard logs confirm PostgreSQL 19, vendor cache hits and 4 available CPUs / 4 workers. Worker-reported durations are distinct from JUnit testcase time; the slowest worker reported 152.43s and the fastest 27.83s.

## Wave status

| Wave | Status | Verification |
| --- | --- | --- |
| 0 | Partial | Exact-base run, all 18 JUnit reports and job durations verified; separate partitions and profiling outstanding |
| 1 | Implemented, verification pending | Worker XML deprecation, canonical user factory, projection guards, batched languages, immutable image bytes and regression tests |
| 2 | Pending | Audit mutable fixtures before native committed baseline |
| 3 | Pending | Explicit tiers and SQL guard |
| 4 | Pending | Split using JUnit timings; verify identities and partition |
| 5 | Pending | Individual RBAC/media/bulk fixture audit |
| 6 | Conditional | Only with measured evidence |
| 7 | Pending | Static, isolation, parity and exact-head full Quality |

Hard constraints: PostgreSQL 19 only; 18 shards and automatic worker allocation; Pest closures; no compatibility, legacy, leftovers, backfill or warning suppression; preserve every original test, assertion and real-driver proof; no production testing branches or Commerce changes; preserve PR #12 worker identity and reset-mode safeguards. Draft without run-tests until full benchmark is warranted.

### Wave 4 prioritization (baseline JUnit)

| File | Cases | Summed testcase seconds |
| --- | ---: | ---: |
| FrontendApiParityTest.php | 115 | 152.26 |
| EventSearchTest.php | 127 | 147.08 |
| AdminApiTest.php | 97 | 145.46 |
| ContributionPagesTest.php | 98 | 139.85 |
| Mcp/AdminServerTest.php | 90 | 109.06 |
| InstitutionContributionLocationPickerTest.php | 58 | 108.90 |
| SubmitEventSubmissionTimezoneTest.php | 29 | 107.53 |
| ContributionEventPrayerTest.php | 31 | 101.43 |

Wave 1 first commit: `49eacc8e4d11c9e0ae839ee2c14b62cad92448fe`.

### Wave 1 implementation evidence

- Checked all 42 application migrations: none invokes the person projection or Eloquent person mutations. The pinned Commerce persons base migration (revision `c78acb5d905c4758751c1a0eba3c5fd9a68af74e`) creates `searchable_name`; app migration `2026_07_25_095942` creates the search terms table. The November discovery migration adds an index, not the column. Runtime person, title and name observers route through PersonSearchService and PersonWorkflowService. The reindex command is runtime-only. No migrations changed.
- Image-byte memoization retains encoding, fresh temporary file paths and fresh UploadedFile instances; regression exercises identical bytes, dimensions, MIME and independence after the first file is removed.
- Existing runner configuration remains 18 shards and automatic worker allocation; all base logs show four CPUs/four workers. No Composer or Commerce changes.
- Worker distribution baseline: eight shards assign a single dominant file to one worker (1, 5, 6, 8, 9, 11, 15, and 18); shard 9 assigns the largest estimated file 122.2s against approximately 32s for each remaining worker. Actual elapsed times vary independently of weights.
- Wave 1 image/ledger commit: `65047a5abc383d980fe4975a3154c818c527e344`.
