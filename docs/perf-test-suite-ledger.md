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
| 2 | Implemented, verification pending | Native test-only baseline seeding for Feature/Browser; no duplicate hooks; reset mode includes seed profile; transaction/truncation probe; broader mutable fixture audit and deterministic cross-mode run pending |
| 3 | Implemented, verification pending | Five audited Feature files use DB-free tier with beforeExecuting guard; all 97 Unit file bindings inspected; browser and real-driver partition retained |
| 4 | Implemented, verification pending | Five highest-priority monoliths split; original declaration sequence and renderer classification validated mechanically; CI timings and runtime parity pending |
| 5 | In progress | Real 1,001-row attribution fixture batched; two attachment/audit suites use smaller real images; protected conversion suites unchanged; complete per-file audits pending |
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

### Wave 2 implementation and audit

- Confirmed exact Laravel 13.44.1 source: RefreshDatabase runs configured migrate:fresh before opening the transaction; DatabaseTruncation invokes the seeder on initial migration and after truncation. Native properties on SeedsTestBaseline are applied only to Feature/Browser DB tiers, preserving explicitly bound Unit database tests without new fixtures.
- The reset boundary now distinguishes seeded and unseeded modes in addition to reset trait, preventing Unit/Feature ordering from sharing an incorrectly initialized database. Existing worker identity check remains intact. Removed the schema-existence memoization introduced by PR #12 solely for the retired global tracked-property guard.
- Reviewed DonationBankAdminTest, DonationBankCatalogTest, DonationChannelInternationalTest, SaveDonationChannelActionTest, SignalsIntegrationTest, CommittedShareSignalsTest, ProductSignalsTelemetryTest, AppFeedbackSignalsTest and PlaywrightSmokeTest. Existing explicit scenario setup, foreign-country catalog initialization, deleted/retired-bank proofs, missing tracked-property deletion and browser domain override remain unchanged. Further exact-reference audit is pending.
- New regression probes use an independently connected PostgreSQL session to verify the baseline is committed before a transaction starts; each dataset case mutates English and checks visibility from that connection. Both reset tiers check country, timezone, title, bank catalog, language and tracked-property fixtures, plus database identity. A deterministic mixed-mode execution is still required to prove both boundary directions.
- No global per-test baseline seed or exception swallowing remains. Existing non-seed global setup remains unchanged.

### Wave 3 implementation

- Inspected all 97 Unit files (including the new image fixture regression). Thirty-one files have no application TestCase binding; the other 66 opt in explicitly. No global Laravel binding or filesystem hook was added for Unit. Existing explicitly database-bound Unit files retain their own reset semantics.
- Five Feature files (CommercePackageConfiguration, FilamentScriptVersion, OctaneCompatibility, RouteCachingGuard, SocialIcon) only exercise application configuration, routing, assets or filesystem behavior in their test bodies. Excluded them from seeded RefreshDatabase and attached a beforeExecuting SQL rejection hook. Existing non-seed application hooks remain in place. CI must verify indirect boot/hook behavior before treating this tier as proven.
- Real-driver group and Browser partition unchanged. No LazilyRefreshDatabase introduced.

### Wave 4 split inventory

Original test declarations, body ranges, datasets, hooks and helpers preserved. Shared fixture functions extracted to `tests/Support/*Fixtures.php` and explicitly loaded from each split. All split files remain in the ordinary 18-shard partition (renderer regex checked). Existing `describe` labels retained. File identity changes are intentional relocations, not test removals. Normalize final JUnit file paths using the following relocation table before comparing test names and dataset rows with Wave 0.

| Original | Declarations | Destination files (declarations) |
| --- | ---: | --- |
| `tests/Feature/Api/Frontend/FrontendApiParityTest.php` | 112 | `FrontendApiParityTest.php` (9), `FrontendContributionUpdateTest.php` (26), `FrontendInstitutionDirectoryTest.php` (26), `FrontendContributionCreateTest.php` (8), `FrontendPersonReferenceDirectoryTest.php` (22), `FrontendMembershipWorkspaceTest.php` (9), `FrontendEventSubmissionTest.php` (7), `FrontendDetailPayloadTest.php` (5) |
| `tests/Feature/Api/Admin/AdminApiTest.php` | 89 | `AdminApiTest.php` (20), `AdminResourceWorkflowTest.php` (20), `AdminPersonInstitutionWriteTest.php` (16), `AdminSchemaReferenceTest.php` (9), `AdminGeographyEventWriteTest.php` (12), `AdminBatchWriteTest.php` (12) |
| `tests/Feature/ContributionPagesTest.php` | 90 | `ContributionPagesTest.php` (25), `ContributionMediaAndUpdateTest.php` (20), `ContributionMaintainerUpdateTest.php` (20), `ContributionInboxAndAccessTest.php` (15), `ContributionChangeDetectionTest.php` (10) |
| `tests/Feature/Mcp/AdminServerTest.php` | 90 | `AdminServerTest.php` (23), `AdminWorkflowSchemaTest.php` (16), `AdminWriteToolsTest.php` (16), `AdminTransportDocumentationTest.php` (18), `AdminBatchToolsTest.php` (14), `AdminIssueSecurityTest.php` (3) |
| `tests/Feature/EventSearchTest.php` | 120 | `EventSearchTest.php` (35), `EventSearchTextTest.php` (25), `EventSearchLocationTimingTest.php` (20), `EventSearchPeopleVisibilityTest.php` (24), `EventDetailPageTest.php` (11), `EventRegistrationTest.php` (5) |

Weight refresh: pending post-split CI JUnit artifacts; do not claim benchmark improvement before measurement.

### Static verification loop

- Runs 47629616086, 47630153153 and 47630497824: shard planner, Commerce namespace/owner boundaries and PHPStan passed; Pint step passed on each (last job canceled by newer push). Rector requested expectation chaining and a native `toBeFile()` assertion in the two new regression probes. Applied exact Rector diffs without deleting assertions. Full tests not yet enabled.

### Wave 5 targeted audit (partial)

- Bulk: `ShareTrackingTest.php` already uses batched inserts for 1,001 rows; `UserRestoreTest.php` retains all three `createQuietly()` 501-row restore proofs. `InspirationTest.php` retains its 501-row quiet factory fixture and full media lifecycle. `PruneGuestShareProfilesTest.php` previously replicated and saved 1,000 existing attribution rows one at a time. The pinned Commerce model's creating callback only assigns a resolved owner; this fixture explicitly uses global owner context. Reuse the original serialized attributes, generate IDs using the model's native UUID generator, retain null owner and every original field, explicitly set timestamps, and insert the 1,000 copies in one query; total remains 1,001. This exercises pruning, not attribution creation or its events. Original deletion assertions unchanged.
- Media attachment/serialization: `MediaChangeListenerTest.php` (created/updated/deleted listener events) uses 64×64 logo; `AuditedMediaObserverTest.php` (audit identity, updates, rollback and original storage) uses 80×100 portrait with unchanged aspect ratio. Real media registrations/conversion jobs and storage operations remain enabled. No file-size, resolution, resizing, cropping or responsive conversion assertion in either suite.
- Full conversion/fallback lifecycle preserved without fixture changes: `MediaConversionsTest.php`, `InspirationTest.php`, `MembershipApplicationAdminResourceTest.php`, the relocated frontend reference fallback test (`FrontendPersonReferenceDirectoryTest.php`), `MediaCollectionSyncTest.php`, `SubmitEventMediaTest.php`, `EventListBatchLoadingTest.php`.
- RBAC: retained explicit seeders in `BulkDeleteAuthorizationTest.php`, `EventListBatchLoadingTest.php`, `AdminBatchToolsTest.php`, `InspirationTest.php`, `MembershipApplicationAdminResourceTest.php` and `ShareTrackingTest.php` for actual role, access, authorization and event-person relations. No global RBAC seeding or blanket removal. Remaining exact-branch file audit is outstanding.
- `PruneOrphanedEntitiesTest.php`, `BatchEventIdentifierLookupTest.php`, `BulkDeleteAuthorizationTest.php`, `AdminBatchWriteTest.php`, `AdminBatchToolsTest.php` checked for real 501/1,001 boundaries; none of those files requires a bulk fixture rewrite.

- Wave 4 split static run 47630785305: shard planner and PHPStan passed; Pint and Rector found split-file require path formatting, imports and anonymous class style. Added failure-only Pint diff output temporarily to obtain exact fixer patch (restore original command after patch). Updated focused integration file list to retain all relocated ContributionPages/EventSearch cases; added draft-only harness isolation check in forward/reverse order and fixed-seed randomized DB-free tier verification. Full benchmark remains gated until the static and harness checks pass.

### Continuation checkpoint

- Applied all 12 reported Rector corrections (11 direct fixture paths, strict types on frontend fixture helper) and corrected concatenation spacing across all 31 split files. Removed identified unused imports. Static checks must be rerun against the new head; remaining Pint findings may require the actual formatter. Removed temporary diagnostic workflow change; original Pint gate restored.
- Additional RBAC audit retained explicit scenario seeds in ReportAdminResourceTest, HorizonConfigurationTest, SignalsAdminFormsCopyTest, AdminDashboardTest, SlugRedirectFeatureTest, InstitutionSlugGenerationTest, ContributionWorkflowActionsTest, AdminShareAnalyticsPageTest, AdminAuditIntegrationTest and AdminAuditFollowUpTest. No blanket RBAC seed removal. GeographyFormCountryCodeTest has no direct seed; MemberPermissionGateTest, EventPolicyTest and ReferenceAuthorizationTest retain existing authorization helpers. Full 148-file RBAC and 43-file media inventory remains incomplete.
- Wave 0 measured aggregate elapsed, JUnit, worker and shard metrics from exact baseline CI. SQL query/migration counts, initialization duration, conversion job counts and peak memory remain unmeasured; do not estimate them. Wave 6 not justified by empirical post-Wave-5 results yet; no speculative template cloning or Scramble changes.
- Wave 7 remains open: exact-head static and isolation checks, full non-TIA benchmark, updated timing weights, normalized identity/assertion parity and green full CI. No run-tests label or merge until verification. Local environment lacks PHP 8.5 and Composer, so CI is the executable verification path.

### Runtime classification correction

Run 47630785305 on 618e62255d129ea9bb5f6ecb8dd10b1f1aa49bd4: Redis contracts 4 passed (27 assertions); renderer 174 passed (800 assertions, 2 warnings); focused integration 1,127 passed, one existing skip, one failure (6,658 assertions). The Tier 1 SQL guard correctly rejected OctaneCompatibilityTest's indirect settings query through NavigationConfigurator. Restored that entire file to transactional Tier 2 without weakening the SQL guard or changing tests. Four DB-free Feature candidates remain; randomized-order verification remains pending. Pint and Rector findings were addressed in 1cfcca1957c36498bddd59ca132c7b30de0e1723 but exact-head static proof is outstanding.

### Additional Wave 5 / parity hardening

- Re-read exact-branch frontend split suites and EventSearch split suites. Kept all explicit authorization, membership, moderation, ownership and event-person role fixtures in the access-sensitive files; no global RBAC seed. Removed RoleSeeder/PermissionSeeder from the 20 guest-only location/timing discovery tests (no authenticated actor, role assignment, policy or permission assertions). FrontendApiParityTest retains both original seeders in the two form/contract tests; the seven public directory read tests no longer seed RBAC/event roles. HorizonConfigurationTest retains original authorization setup for its gate test but no longer seeds roles for its configuration-only test. All test declarations, datasets and assertions are unchanged. Runtime parity still required.
- Shard timing collection now rejects unmapped testcases, omitted test files, or files appearing in multiple shard reports, rather than accepting any 50% mapping. Supports Pest's file::test identity format and includes negative self-tests. Zero-duration cases still count towards complete file execution.
- Independently parsed all 18 baseline JUnit archives again: 5,928 cases, 39,414 assertions, 605 files, four skipped. SHA-256 of sorted tab-separated original path, testcase name, assertion count, and status (UTF-8, final newline): `c29c2d260a067988b702721a8051d50b9a55ad938ae726f3096a3cff7b99b1f8`. This supplements the identity-only digest; exact per-case result/coverage parity remains pending final artifacts.

### Required refactor synchronization

PR #10 merged into refactor at `939d96323254c72961541c637a7983127ede2dd2`, advancing 98 commits from the original Wave 0 base and preventing GitHub from scheduling PR #13 Quality checks due to merge conflicts. Merge uses the current refactor tree and retains all 53 optimization paths. Four overlaps resolved: Quality workflow retains upstream extraction/schema acceptance and the optimization-specific draft harness checks; upstream reference enum assertions are retained in the relocated AdminSchemaReferenceTest and ContributionPagesTest; addTestMember retains the canonical bootstrapOwner action. No upstream Commerce pin, production migration, or extraction assertion was reverted. The exact original baseline remains historical; it must not be compared as an isolated optimization effect after the dependency and test changes. Use green refactor push [run 47630930638](https://github.com/AIArmada/ilmu360/actions/runs/47630930638) as the additional matched baseline before final sign-off.

| Metric | Original base | Synchronized refactor baseline |
| --- | ---: | ---: |
| All-job elapsed sum | 61m 02s | 61m 41s |
| Rounded runner-minute estimate | 77 | 79 |
| Shard elapsed sum | 52m 25s | 51m 52s |
| Pest step sum | 35m 06s | 35m 07s |
| Shard non-Pest overhead | 17m 19s | 16m 45s |
| Shard PHP/Composer setup | 7m 07s | 6m 48s |
| Slowest shard job | 3m 29s | 4m 18s |
| Slowest Pest step | 2m 33s | 3m 21s |
| Passing shards | 18/18 | 18/18 |

Synchronized baseline JUnit artifacts and exact per-test parity must be checked separately. No run-tests label until draft verification.

### Synchronized baseline parity inventory

All 18 refactor run 47630930638 JUnit artifacts were parsed: 5,948 unique test identities, 605 files, 903 dataset rows, 39,482 assertions, four skips, no failures or errors. Summed testcase time 7,114.941190s. Original skip identities unchanged. Identity digest `8803eff715608c416629b851221eb720eef31bbbdd3f8f05fe9cef4e0b0c3a10`; full sorted path/name/assertion/status digest `7f50c31fa4fd6169d1f2fa451ddec0ab8aab35477a8f2dceb74495f6fed86648`. These supersede the original base for matched final comparisons; both baselines are retained.

Draft Quality run 47633690516 on merged candidate `be5af4fec8df2e026299d5e184869b327a1f9d62`: workflow validation, namespace/owner boundaries, PHPStan, Rector, shard planning and forward/reverse/randomized harness isolation step passed. Pint reported only two split-fixture style issues. Removed the two unused Event imports (lexical false positives due to RegistrationScope::Event), and used equivalent Eloquent doesntExist() for the fixture role check. No assertions or conditions weakened. Focused integration was still running when preparing the full benchmark. Apply run-tests for full non-TIA 18-shard execution after this commit.

### Full benchmark execution gate

Run 47634100834 on `2448b139805613774ba1ad70a02b1cf40fda0461` was requested with the run-tests label applied, but both the matrix and browser jobs were skipped despite test changes. Resolve the current draft/label state in the existing changes job via the read-only GitHub PR API, verify the expected PR head, and publish one authoritative full-suite output. Both test jobs and the focused integration selector consume that output. The harness isolation proof now runs in both draft and full verification. Successful full runs also validate complete JUnit coverage and refresh timing weights, including PR runs; the aggregate Quality job rejects skipped full-suite requirements. No worker or shard changes, no skipped test bypass, no changes to production runtime. This prevents a falsely green full benchmark.
