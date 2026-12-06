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
| 1 | Full-suite verified at f9145842 | Worker XML deprecation, canonical user factory, projection guards, batched languages, immutable image bytes and regression tests |
| 2 | Full-suite verified at f9145842; fixture audit pending | Native test-only baseline seeding for Feature/Browser; no duplicate hooks; reset mode includes seed profile; transaction/truncation probe; broader mutable fixture audit and deterministic cross-mode run pending |
| 3 | Full-suite verified at f9145842 | Five audited Feature files use DB-free tier with beforeExecuting guard; all 97 Unit file bindings inspected; browser and real-driver partition retained |
| 4 | Full-suite verified at f9145842 | Five highest-priority monoliths split; original declaration sequence and renderer classification validated mechanically; CI timings and runtime parity pending |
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

### Wave 7 benchmark checkpoint — green candidate f9145842

[Quality run 47634459434](https://github.com/AIArmada/ilmu360/actions/runs/47634459434), attempt 1, exact head `f9145842532d6f7c44444cfdb3805fe44f163739`: all 29 jobs passed including all 18 actual Pest shards, Chromium smoke, focused integration, harness isolation, Pint, Rector, PHPStan and timing-weight refresh. All 18 candidate shard logs confirm four workers on four available CPUs and vendor cache hits. Both measured runs use ubuntu-latest. Original Wave 0 remains historical; matched comparison uses synchronized refactor run 47630930638. Job and step durations are taken from GitHub Actions jobs API timestamps, not actual billing.

| Metric | Synchronized baseline | Green candidate | Reduction |
| --- | ---: | ---: | ---: |
| Aggregate elapsed (all jobs) | 61m 41s | 47m 42s | 22.7% |
| Rounded per-job minute estimate | 79 | 61 | 22.8% |
| Shard job elapsed sum | 51m 52s | 39m 21s | 24.1% |
| Shard Pest step elapsed sum | 35m 07s | 23m 38s | 32.7% |
| Shard non-Pest overhead sum | 16m 45s | 15m 43s | 6.2% |
| Shard PHP/Composer setup sum | 6m 48s | 5m 58s | 12.3% |
| Slowest shard job | 4m 18s | 2m 57s | 31.4% |
| Slowest Pest step | 3m 21s | 2m 00s | 40.3% |
| Summed JUnit testcase seconds | 7114.941190 | 4614.044378 | 35.1% |
| Sum of worker-reported seconds | Not collected for synchronized baseline | 4626.06 | Not comparable |
| Test cases | 5948 | 5955 | +7 |
| Dataset rows | 903 | 910 | +7 |
| Assertions | 39482 | 39597 | +115 |
| Test files in ordinary shards | 605 | 634 | +29 |
| Skipped / failures / errors | 4 / 0 / 0 | 4 / 0 / 0 | Unchanged |

Candidate per-shard job/Pest seconds, shards 1–18: 98/51, 123/78, 119/66, 146/93, 163/105, 140/78, 177/120, 112/68, 139/89, 118/62, 132/80, 165/110, 141/84, 107/60, 108/60, 110/62, 114/60, 149/92. Worker durations span 17.44s–118.21s. All 72 workers reported durations.

Downloaded all 36 JUnit archives (18 synchronized baseline, 18 candidate), parsed every testcase and normalized relocated paths using Wave 4's relocation table. Zero missing original identities, zero duplicate identities, zero files executed in multiple shards. The four skipped identities are exactly unchanged. Seven additions: two transaction baseline datasets, two truncation baseline datasets and three generated-image fixture datasets; each executes 16 assertions. Of 5,948 original identities, 5,946 retain identical assertion counts and result status. The only differences are the unchanged RewardDigestRaceTest.php dispatch/cancel case (39→43) and RewardPayoutRaceTest.php submit/cancel case (39→38). Both files have identical blob SHAs at the synchronized base and candidate. Their outcome-dependent branches explain the respective four-assertion and one-assertion differences; no assertion was removed. Do not force a race outcome to make aggregate counts identical.

Normalized candidate identity digest: `563d59b317b4e86502cac812f841d650b19e7895ef526985b3af28970490894a`. Full path/name/assertion/status digest: `a4b12415cf080b1991d8f20c3f4c8e0fac85c0ece78783d1119a3c433af2dc15`. These use the same tab-delimited UTF-8 format and final newline as the synchronized baseline.

Waves 1–4 now have passing full-suite and harness evidence at f9145842. Wave 5 remains incomplete; Wave 6 remains conditional and no template cloning or Scramble bypass is justified by the measured evidence. Separate-partition per-case parity, full per-file RBAC/media audit, baseline/candidate SQL counts, migration counts, initialization time, conversion-job counts and peak memory remain outstanding. No final sign-off yet.

### Wave 5 continued after green candidate

- Audited all 25 guest-only EventSearchText declarations and fixture helpers. The saved-search case exercises filter normalization without an authenticated actor. Key-person role codes are event taxonomy values, not application RBAC assignments. RoleSeeder and PermissionSeeder populate application authorization definitions only; removed their per-test execution from this file, retaining all assertions, datasets, event fixtures and the real 252-result fuzzy search cap proof. New exact-head full CI and parity are required.
- Retained existing role/event-role seeders in ContributionEventPrayer, SubmitEventSubmissionTimezone and SubmitEventEndTime because they exercise contribution permissions or public event submission setup. Retained media fixtures in EventShowPage and InstitutionContributionLocationPicker because they prove hierarchical cover rendering and media preservation/QR lifecycle. DashboardPages authorization and membership proofs remain unchanged.

### Second full benchmark and continued Waves 4–5

[Quality run 47636420750](https://github.com/AIArmada/ilmu360/actions/runs/47636420750) at c830db203fb26578451010592e7e88ffe7bd371c: all 29 jobs passed, including all 18 non-TIA shards, Pint, Rector, PHPStan, focused contracts, harness isolation, Chromium, and historical timing refresh.

| Metric | Synchronized baseline | Second green candidate | Reduction |
| --- | ---: | ---: | ---: |
| Aggregate job elapsed | 61m 41s | 49m 06s | 20.4% |
| Rounded runner-minute estimate | 79 | 65 | 17.7% |
| Shard job elapsed sum | 51m 52s | 40m 56s | 21.1% |
| Shard Pest step sum | 35m 07s | 24m 14s | 31.0% |
| Shard non-Pest overhead | 16m 45s | 16m 42s | 0.3% |
| Shard PHP/Composer setup | 6m 48s | 6m 37s | 2.7% |
| Slowest shard job | 4m 18s | 3m 04s | 28.7% |
| Slowest Pest step | 3m 21s | 2m 08s | 36.3% |
| Summed JUnit testcase seconds | 7114.941190 | 5067.934209 | 28.8% |

All 18 new JUnit archives parsed against the synchronized baseline: 5,955 unique cases, 634 files, 910 dataset rows, 39,597 assertions, four unchanged skips, zero failures/errors, zero duplicate file assignments, zero missing identities after relocation normalization. Only the same two unchanged race cases differ in assertion count (39→43 and 39→38). Seven harness cases remain the only additions. Runtime varies between repeated green runs; do not attribute the difference to the last RBAC removal in isolation.

Latest measured largest file: SubmitEventSubmissionTimezoneTest.php, 29 cases / 100.355225 summed seconds. Split into selection and validation/policy responsibilities. Preserve the complete beforeEach hook in both and extract the three unchanged fixture functions into tests/Support/SubmissionTimezoneFixtures.php. All 19 original declarations and dataset bodies preserved byte-for-byte; both paths remain in the ordinary shard partition. Existing workflow focused list does not explicitly enumerate this file. Extend the relocation normalization: tests/Feature/SubmitEventTimezoneValidationTest.php → tests/Feature/SubmitEventSubmissionTimezoneTest.php (11 declarations / 20 cases moved; 8 declarations / 9 cases retained). Require full CI and refreshed weights.

- EventSearchPeopleVisibilityTest: audited 24 guest-only declarations; no authenticated actor, role assignment or permission checks. Public/private record visibility remains tested, including adapter parity; remove application RoleSeeder/PermissionSeeder only, keep taxonomy fixtures, locale, state, and real cover-media fallback.
- InstitutionContributionLocationPickerTest: retain all real donation QR and Maps cases; the visitor text-only update case verifies logo identity, unchanged attachment count and no staged media, not source resolution. Change its direct model logo fixture from 640×640 to 128×128, retaining real PNG encoding, square aspect, storage, conversions and every assertion.
- Retained required role setup in UserSeederTest, ProductionSeederTest, InstitutionSeederTest, MemberInvitationUiTest, SubmitEventNotificationTest, ContributionRequestAdminResourceTest, ModerationQueueTest, and the authorization cases in AdminResourcesCoverageTest and NotificationCenterTriggersTest. The latter two already seed only the cases that need roles. Retained EventRoleSeeder in SubmitEventInputValidationTest and SubmitEventAdaptiveFormTest (submission/permission/taxonomy scenarios); kept EventSearchTest and frontend contribution/directory setup where authenticated follow or authorization scenarios remain.
- Retained actual image fixtures in InstitutionShowPageTest, EventDetailPageTest, EventImageGenerationToolTest, FrontendInstitutionDirectoryTest, FrontendContributionUpdateTest and ContributionMediaAndUpdateTest because they exercise card/preview metadata, attachment or conversion/fallback/approval lifecycle. SpeakerSeederAvatarTest is an actual seeder/idempotency proof, not a generic media fixture.
- Wave 5 complete inventory and Wave 0/7 diagnostic profiling still outstanding; no Wave 6 speculative changes. Exact-head verification remains necessary after this commit.

### Additional case-level RBAC audit

- EventSearchTest: preserve the original PermissionSeeder and RoleSeeder calls in all eight cases that create/authenticate a user for saved/going filters and re-entry behavior. The other 27 cases are public search/rendering/cache/location checks; they retain locale/state setup and scenario taxonomy data, but no longer create unused application RBAC definitions.
- FrontendInstitutionDirectoryTest: preserve the EventRoleSeeder globally because real event fixtures may use event role codes. Scope PermissionSeeder to the eight cases that create users (including authenticated follow and bearer-token behavior). Preserve the global owner context, team-id reset and cache invalidation, including cache invalidation after the explicit case seed. The 18 other cases exercise public search, metadata, card/cache/QR serialization, and geography. No media pipeline or test assertions changed in either file. Require exact-head CI and JUnit parity.
- Additional media inspection: PublicPagesTest and InstitutionIndexTest retain actual poster/avatar/logo fallback and responsive presentation fixtures. Existing source search uses the default branch and returned stale paths for several moved/deleted tests; those results are not counted as an exact-branch audit.

### Third full benchmark and fixture/profiling continuation

[Quality run 47637689608](https://github.com/AIArmada/ilmu360/actions/runs/47637689608), exact head d4ab636b4b8971fa603470e47472d4e7273f2903: 29/29 jobs and 18/18 shards passed. Previous intermediate run cancelled on superseding push; all its completed static checks passed.

| Metric | Synchronized baseline | Third green candidate | Reduction |
| --- | ---: | ---: | ---: |
| Aggregate job elapsed | 61m 41s | 47m 14s | 23.4% |
| Rounded runner-minute estimate | 79 | 61 | 22.8% |
| Shard job elapsed sum | 51m 52s | 38m 19s | 26.1% |
| Shard Pest step sum | 35m 07s | 22m 04s | 37.2% |
| Shard non-Pest overhead | 16m 45s | 16m 15s | 3.0% |
| Shard PHP/Composer setup | 6m 48s | 6m 16s | 7.8% |
| Slowest shard job | 4m 18s | 2m 50s | 34.1% |
| Slowest Pest step | 3m 21s | 1m 47s | 46.8% |
| Summed JUnit testcase seconds | 7114.941190 | 4649.007126 | 34.7% |

Reparsed all 18 candidate archives against all 18 synchronized baseline archives and normalized every Wave 4 relocation (including SubmitEventTimezoneValidationTest). Results: 5,955 unique cases across 635 files; 910 dataset rows; 39,593 assertions; four unchanged skipped identities; zero missing originals, duplicates, cross-shard duplicate files, failures or errors. Only the unchanged RewardPayoutRaceTest case differs (39→38 assertions according to its actual concurrent outcome); the other 5,947 original case counts/statuses match. Seven regression cases contribute 112 assertions. Normalized identity digest: 563d59b317b4e86502cac812f841d650b19e7895ef526985b3af28970490894a. Full path/name/assertion/status digest: 5bb75d8b18a86263504fa2a16ea16b658086d680e0074c69116e12dbc9873818.

- PersonSlugGenerationTest: the 14 cases include only one creating an event and syncing key people. Move EventRoleSeeder into that case; retain explicit authorization setup elsewhere.
- MembershipApplicationPagesTest: two actual 1200×800 PNG evidence uploads are used to assert two persisted attachments and application metadata. Keep both real uploads and 3:2 aspect ratio, reduce to 120×80. The form requires accepted MIME and maximum size, not minimum dimensions. No change to the evidence-validation, profile-image, or conversion lifecycle cases.
- Reviewed exact-branch PersonAdminEditSocialMediaLabelTest, PersonAdminFollowersTableTest, MembershipApplicationActionsTest, MembershipManagedScopeTest, ModerationServiceTest, PublicSubmissionLockActionsTest, LatestEventSubmissionTest, PublicSubmissionOccurrenceGroupingTest, SubmitEventSubmissionSecurityTest, AdvancedBuilderMembershipOptionsTest, AuthzGlobalRoleCacheTest, DirectoryCardFollowTest, DirectoryPublishingPermissionTest, FilamentGlobalRolePanelAccessTest, EditInstitutionSocialMediaTest and PersonFollowTest. Retained authorization, role mutation, submission and real attachment rollback setups. DirectoryPublishingPermissionTest already uses small images. DonationBankCatalogTest and DonationChannelInternationalTest retain scenario-specific foreign-country catalog initialization.
- Exact-checkout inventory: the shard-timings job scans every tracked PHP file under tests and uploads file/line-level candidate references for RBAC, media, batch boundaries, and mutable baseline fixtures. It records the checked-out SHA and counts. The lexical inventory is a review queue, not a claim of exhaustive semantic audit; default-branch search results are not used.
- Worker diagnostic metrics: every worker now records its assigned files, estimated workload, measured subprocess elapsed seconds, GNU time peak RSS in KiB, exit code, and isolated empty database creation time. Upload alongside JUnit without changing JUnit collection, automatic worker count, or database identity safeguards. Empty database creation is distinct from migration/schema initialization. These are new diagnostic measurements; comparable baseline RSS and database creation metrics remain unmeasured.
- All new source changes require exact-head full Quality and parity. SQL counts, migration counts/times, conversion-job execution counts, separate-partition per-case parity and complete semantic fixture review remain outstanding. No speculative Wave 6 template cloning or Scramble changes.

### Fourth full benchmark and diagnostic continuation

[Quality run 47638478146](https://github.com/AIArmada/ilmu360/actions/runs/47638478146), head b2e4dfe1d552a23aa84fcb45baae4ffde3b93e76: all 18 shards, static, focused integration, browser and timing refresh successful; aggregate Quality gate still queued at capture. Merge checkout d673b569be20c4ba0bb166491d7b47b44dd1380a has the identical tree 72e9870f2edcbf5f52eb792831c4cdd20bba6464 as the head. Shard job sum 2,366s, Pest steps 1,367s, slowest Pest 111s, setup 386s. All 18 artifacts parsed: 5,955 cases across 635 files, 39,598 assertions, four unchanged skips, zero missing original cases, duplicates, failures or errors; 4,946.057293 summed testcase seconds. Only the same unchanged RewardDigestRaceTest differs (39→43).
- Worker metrics: 72 processes, 635 distinct assigned files with no duplication; 4,971.836129 summed subprocess seconds, min/median/max 46.303768/65.138590/109.737196s. Peak RSS min/median/max 248,644/319,288/435,852 KiB. Empty database creation min/median/max 0.068552/0.089277/0.164885s; aggregate 6.711488s. Empty database creation is not material; migration/reset costs still need profiling. No template cloning or Scramble bypass.
- Exact-checkout inventory: 707 tracked PHP files; 140 files / 562 RBAC references, 55 files / 461 media references, 21 files / 34 numeric batch-boundary references and 20 files / 88 mutable baseline references. These lexical counts include support code and intentional fixtures, not the number of changes still necessary.
- Removed EventRoleSeeder from SubmitEventTranslationCoverageTest (2 declarations), SubmitEventAgeGroupTest (5) and SubmitEventReviewPreviewTest (8), which verify enum/translation/taxonomy, age group form behavior, and review/confirmation content rather than event role writes. Retain EventTaxonomySeeder in translation test. In SubmitEventCountryFilterTest retain role seed in all five submission cases and omit it from four option/filter-only cases. Preserve all assertions and datasets. Retained setup in EventOrganizerInvolvementSyncTest, SubmitEventReactiveFieldTest (role repeater), SubmitEventZeroHttpTest, SubmitEventLanguageTest, SubmitEventPrayerPreviewFormTest, SubmitEventOrganizerAutoSelectTest and SubmitEventInstitutionOptionsCacheTest (actual authorization and submission scenarios). PersonIndexTest, EventListBatchLoadingTest, ReferenceAuthorsTest, InstitutionSlugGenerationTest, InstitutionStatusTest and PublicListingCacheInvalidationTest already seed at the relevant cases; keep real media and batch proofs.
- Capture renderer, Redis and browser JUnit artifacts separately, with no change to their test commands or membership. Historical baseline reports for these partitions were not uploaded; ordinary shard parity is verified, but separate baseline runtime parity is not yet proven.
- Opt-in profile-tests PR label enables identical diagnostic instrumentation of baseline and candidate representative files (MediaChangeListener, EventCardFacts, PersonSlugGeneration) in disposable PostgreSQL databases. Both use identical locked dependency files and sibling Commerce revision; instrumentation is injected only into disposable checkout test harness, restored in finally, and does not affect normal shards. Records reset and elapsed time, PostgreSQL QueryExecuted counts from setUpTraits until beforeApplicationDestroyed (excludes earlier boot and rollback teardown), migration batch/individual events and duration, conversion job processing events (not direct synchronous actions), per-process RSS and JUnit. Baseline archive source commit recorded separately. No profiling performance claim until run artifacts are retrieved. This label is intended to be removed after comparison so normal CI does not bear the extra benchmark cost.

### Diagnostic setup correction

Run 47639319317: all 18 Pest shards, Chromium, PHPStan, workflow validation and timing refresh passed. Pint found one extra blank line in SubmitEventCountryFilterTest; Rector required readonly TestProfile::$started. Integration renderer and Redis tests passed; subsequent diagnostic setup failed before executing any profiling because .gitattributes marks /.github export-ignore, omitting .github/commerce-revision from git archive. Use a detached sibling git worktree at the real baseline SHA instead of an archive/synthetic commit; keep strict dependency comparisons. Disable test-run history in both diagnostic configurations to avoid differences in history overhead and remove the obsolete cacheResult attribute from the temporary diagnostic XML only. No original assertions, fixture behavior, dependency pin or CI gate changed by these corrections. Profile evidence is not yet available.

### Matched diagnostic comparison and final targeted changes

Run [47640227443](https://github.com/AIArmada/ilmu360/actions/runs/47640227443), head ebfbf90f5a2c77d78e1ea110ec46f8e63fccf15b, matched merge checkout 4a093de34cecf3fbe20ef7eb679a7d1824ec3889 (identical tree 0cc4d47b0e36af286ccb55e19aab76c26bab92d0). All 18 ordinary shards, Pint, Rector, PHPStan, browser, contracts including profiling, and timing refresh passed at capture; aggregate Quality pending. Profile artifact 15984026077 contains actual baseline 939d96323254c72961541c637a7983127ede2dd2 and candidate reports for MediaChangeListenerTest, EventCardFactsTest and PersonSlugGenerationTest.

| Profile metric (24 cases) | Baseline | Candidate |
| --- | ---: | ---: |
| Assertions / failures | 101 / 0 | 101 / 0 |
| SQL queries during reset | 3,582 | 3,815 |
| SQL queries after reset | 10,358 | 4,343 |
| Total observed SQL queries | 13,940 | 8,158 |
| Reset seconds | 2.244101 | 2.452778 |
| Elapsed seconds from reset entry to profile callback | 14.798886 | 11.185843 |
| JUnit case seconds | 18.872044 | 14.883875 |
| Migration batches / individual events | 1 / 358 | 1 / 358 |
| Migration seconds | 2.135272 | 2.111859 |
| Conversion job processing events | 1 | 1 |
| Peak RSS KiB | 290,064 | 287,304 |

The 58.1% reduction in post-reset SQL and 24.4% profile elapsed reduction justify committed baseline seeding; per-process migration runs once and empty DB creation is negligible. Wave 6: no evidence to warrant template database cloning or bypassing Scramble, so retain existing behavior. Profile sampling is not whole-suite instrumentation. Remove profile-tests label for final ordinary CI benchmark.

Separate partitions (run 47639319317): renderer 176 cases/800 assertions (2 warnings); real Redis 4/27; browser 2/5; no failures. All 12 underlying files byte-identical to synchronized baseline and unchanged renderer partition predicate. Historical baseline per-case JUnit is unavailable, so source parity plus green baseline and candidate runs is the available evidence, not a claim of exact historical runtime assertion parity.

- Reviewed the complete 20-file mutable baseline lexical inventory (including shared helpers, seeder/probe and independent real-driver fixture). Preserve real Redis/race fixtures, tracked property deletion/creation/domain overrides, catalog initialization after foreign countries, and bank mutation/idempotency proofs. No new per-test default baseline seed needed.
- Reviewed 21 numeric batch-boundary candidates. Retain original 501/1001 sizes, including ID-only queries, genuine persisted rows, auditable creation, existing quiet factories, already batched saved-search notification fixtures and range-validation values. Do not replace model-backed rows with raw inserts when lifecycle/default/event semantics have not been established. Existing ShareTracking and PruneGuestShareProfiles optimizations remain. 
- Additional RBAC review covers audit/admin dashboards, feedback and reports, Community and Rewards authorization/lifecycle, event/occurrence/series authoring, member/management workspaces, API/MCP, contribution forms, identity, reference forms and role-sensitive seeds. Keep real role assignments, staff exclusion and unauthorized paths, moderation and ownership contracts. Remove EventRoleSeeder from 7 location-visibility form-only declarations, restrict it to the actual API throttling case in SubmitEventRateLimitTest and the two submission cases in SubmitEventCaptchaTest. Move three standalone contact validation declarations (30 dataset cases) verbatim from SubmitEventSubmitterContactTest to guarded DB-free SubmitterContactRulesTest; retain all five submission cases and their fixtures in the original file. Extend parity relocation map: tests/Feature/SubmitterContactRulesTest.php → tests/Feature/SubmitEventSubmitterContactTest.php. Do not remove Validator application boot.
- Media review retains all protected conversion, responsive metadata, aspect-ratio, extraction, original fallback, real storage and rollback proofs. Reduce only attachment/receipt/audit fixtures where assertions concern persisted counts, identifiers, file names, URLs, storage and metadata, not image dimensions: AdminAuditFollowUp, ReportApiModeration, AdminResourceWorkflow report evidence, ContributionBoundarySeams staged logo, ContributionsHub receipts, FrontendMembershipWorkspace evidence. Preserve MIME and aspect ratios, real storage and conversion processing. Other media suites retained; no conversion fakes added.
- Broaden randomized harness execution with seed 361 across both reset modes, guarded DB-free tier, actual submission, person slug, real media listener, event card, donation catalog and signals mutation cases. Existing forward/reverse and seed 360 run remain.
- Final exact-head JUnit comparison and CI pending after the latest changes. The RBAC/media lexical inventory is a candidate queue and the conservative review retains many fixtures; it is not a measured percentage of per-case semantic coverage.

### Partition evidence and static correction

Retrieved synchronized baseline run 47630930638 integration and browser logs. Baseline: Redis 4 passed / 27 assertions, renderer 174 passed + 2 warnings / 800 assertions, browser 2 passed / 5 assertions. These match candidate partition totals and warning counts exactly; all 12 source blobs match. No historical per-case JUnit for these three partitions exists. Ordinary shard per-case parity reverified at ebfbf90f: 5,955 cases, 635 files, 910 dataset rows, 39,597 assertions, 4 unchanged skips, zero missing or duplicate cases/files, 4,941.967804 summed case seconds; same unchanged two concurrent race outcome variations. 

The first final run 47641071572 was cancelled by profile-tests label removal, which triggered 47641079114. Rector required strict_types in the newly separated standalone contact validation file; apply its exact requested declaration. No test body changes. Final CI and parity still required at the corrected head.
