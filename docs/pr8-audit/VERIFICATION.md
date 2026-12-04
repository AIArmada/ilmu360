# Verification ledger

Source snapshot: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`. These results refer to that source snapshot only, before addition of this tracking folder. They do not certify later code changes.

| Workflow | State | Result | Evidence |
|---|---|---|---|
| fix-code-style | completed | success | [Run 47070749992](https://github.com/AIArmada/ilmu360/actions/runs/47070749992) |
| Quality | in_progress | Pending | [Run 47070749891](https://github.com/AIArmada/ilmu360/actions/runs/47070749891) |

## Quality jobs (run 47070749891)

| Job | State | Result | Evidence |
|---|---|---|---|
| Detect changes | completed | success | [Job 144129435431](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144129435431) |
| Warm Composer dependency cache | completed | success | [Job 144129584877](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144129584877) |
| Commerce namespace contracts | completed | success | [Job 144129585007](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144129585007) |
| Validate workflow configuration | completed | skipped | [Job 144129587028](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144129587028) |
| PHPStan | completed | success | [Job 144129783869](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144129783869) |
| Rector (check) | completed | success | [Job 144129783947](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144129783947) |
| Pint (check) | completed | success | [Job 144129783963](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144129783963) |
| Commerce targeted integration contracts | in_progress | Pending | [Job 144130263681](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144130263681) |
| Browser smoke (Chromium) | completed | skipped | [Job 144130265953](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144130265953) |
| Pest (PHP 8.5) - Shard ${{ matrix.shard }}/18 | completed | skipped | [Job 144130266192](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144130266192) |

## Final verification gates

| Gate | Status | Evidence |
|---|---|---|
| Complete applicable file coverage | PENDING FINAL HEAD | |
| All confirmed findings resolved | PENDING FINAL HEAD | |
| Commerce package contract audit | PENDING FINAL HEAD | |
| Architecture / owned-write checks | PENDING FINAL HEAD | |
| PHPStan level 8 | PENDING FINAL HEAD | |
| Rector | PENDING FINAL HEAD | |
| Pint | PENDING FINAL HEAD | |
| Composer dependency audit | PENDING FINAL HEAD | |
| Frontend dependency audit and build | PENDING FINAL HEAD | |
| Targeted Commerce integration | PENDING FINAL HEAD | |
| PostgreSQL / real-driver tests | PENDING FINAL HEAD | |
| Full Pest suite (all required shards) | PENDING FINAL HEAD | |
| Browser smoke | PENDING FINAL HEAD | |
| Final diff and security review | PENDING FINAL HEAD | |

Skipped tests are not passes. Record final head and exact runs/commands; investigate failures without suppressing them.

## Wave 1 local evidence at the matched PR head

| Check | Result | Evidence |
|---|---|---|
| PR and source baseline | Pass | GitHub confirmed draft PR #8 at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`. Local source matches. Direct Git fetch is blocked by read-only Git metadata and DNS. |
| Dune AST boundaries | Pass | `composer arch:check` completed its AST stage with 0 violations across 28 features. The following owned-write stage could not complete. |
| Owned writes and PHPStan | Blocked | Parallel mode cannot open a loopback socket. Both serial `--debug` invocations reach Larastan bootstrap and fail on missing `Spatie\\Sluggable\\HasSlugWithUuids`. Local Sluggable is 4.0.6 and the lock specifies 6.0.1. |
| PHP syntax screening | Pass | PHP-Parser parsed 3,132 non-Blade PHP files from app, bootstrap, config, database, routes, tests and tools with 0 parse failures. |
| Rector | Pass for installed tooling | `vendor/bin/rector process --dry-run --debug --no-progress-bar` returned no changes and no errors. Installed dependency drift remains. |
| Composer manifest | Pass | `composer validate --no-check-publish --no-interaction`. |
| Composer dependency advisories | Blocked | `composer audit --locked` could not resolve the repository host. |
| Locked dependency installation attempt | Blocked | Isolated offline install from the pinned sources could not obtain required package archives absent from the local cache. Workspace dependencies were preserved. |
| Authentication / registration baseline tests | Blocked | One corrected filtered parallel Pest invocation targeting AuthApiTest, AuthSecurityHardeningTest and RegistrationDeletingCascadeTest failed on the same application bootstrap dependency. The browser plugin also reported loopback socket denial. |
| HTTP route inspection | Blocked | `php artisan route:list --path=auth --no-interaction --json` hits the same bootstrap error. Route, vendor and middleware source contracts were inspected directly. |
| Audit patch | Pass | `git diff --check` and inventory SHA/link validation. All audited changes are under `docs/pr8-audit/`. |

Source-confirmed findings and pending behavioral regressions are documented in the implementation queue. These checks do not complete the independent Wave 3 verification.

## Wave 1.5 baseline (2026-12-04)

Reviewed head `1d89dac4bb79ef1f1d334386b814a86c57100b88`; [Quality run 47110232004](https://github.com/AIArmada/ilmu360/actions/runs/47110232004) failed. [Focused integration job](https://github.com/AIArmada/ilmu360/actions/runs/47110232004/job/144267703565): 42 failed, 1 skipped, 1,227 passed (7,052 assertions). ShareTrackingTest 14, Wp1TrustBoundaryTest 14, CommittedShareSignalsTest 7, ContributionPagesTest 7. PHPStan, Rector, Pint, namespace contracts and cache passed; full Pest and browser skipped. This is historical failure evidence, not a pass on the corrected head.

Wave 1.5 changes address the two owner-scope/identity guards, configured explicit owner predicates and strict marker checks, and seven unauthorized contribution reviewer fixtures. New regression coverage for enabled/disabled scoping and unauthorized direct review is added. Runtime verification pending; no local execution in the GitHub connector environment. Focused CI must run without `run-tests`; after it passes, use full suite and browser verification (label or dispatch). Exact run URLs and results must be recorded against the tested commit. Wave 2 locked.

### First Wave 1.5 implementation commit

`7a76c5576e9688bcb4a67e1ffd1fbec4cdd270e8` — 16-file baseline fix and tracker reconciliation. [Code style 47146421558](https://github.com/AIArmada/ilmu360/actions/runs/47146421558) succeeded. [Quality 47146421571](https://github.com/AIArmada/ilmu360/actions/runs/47146421571): PHPStan/feature boundaries/owned writes, Rector, Pint, dependency warmup and Commerce namespace contracts passed. Focused integration [144396961199](https://github.com/AIArmada/ilmu360/actions/runs/47146421571/job/144396961199) was in progress; full Pest and browser jobs skipped on draft workflow. Subsequent tracker-only revision has identical runtime/test sources but requires exact-head CI evidence. No runtime pass claim.

### Focused pass and full-matrix baseline corrections

At `b20d88d0dffea322c36113d81325ce89f56cf427`, [focused Quality 47147742305](https://github.com/AIArmada/ilmu360/actions/runs/47147742305/job/144401881086) passed: PostgreSQL 1,272 passed, 1 skipped, 7,408 assertions; Redis 3 passed, 17 assertions. The previous 42 failures are absent. Full [Quality 47153844794](https://github.com/AIArmada/ilmu360/actions/runs/47153844794) with `run-tests` passed static, contracts, and Chromium smoke checks, but 9/18 Pest shards failed (32 failures). Reviewed all nine failing logs. Corrections in the next revision are confined to baseline failures:

- Contribution reviewer fixtures in six suites now use authorized reviewers; self-review denial keeps the original explicit message and policy checks remain before mutation (shards 6, 8, 9, 11, 15).
- OAuth state tampering tests use the actual hashed cache key, not an unrelated key (shard 11).
- Membership role restore fixtures use the account-bound signature; organization ownership test uses a UUID; cancelled application discard must fail, pending discard succeeds; MCP evidence failure verifies transactional rollback without post-failure explicit clearing (shards 4, 7, 9).
- Media rollback tests capture paths by reference in the outer closure so assertions inspect actual files; no change to media cleanup logic (shard 13).
- Space institution null remains explicit clear, non-list input rejected; directory coordinates are validated before normalization can erase invalid input; digest categories require a list (shards 6, 9, 13).
- Social restoration tolerates existing provider identities, but a failed insert without the corresponding identity raises an error rather than silently losing the snapshot. Existing rollback test asserts that error, unchanged preservation of the other account. Registration factory supplies unique registration numbers even for quiet creation; cascade fixtures supply required question; name validation expects ValidationException (shards 7, 12).

The correction has not yet passed CI; the next full run must resolve all 32 and verify no new regressions. Scope remains Wave 1.5. See PR comments 7384560314, 7385316301, 7385349777 for client, public origin, audit snapshot and media contract evidence. Production configuration/exposure and invitation contract remain outstanding. No Wave 2 release or merge.

### Style-bot reconciliation

Full [Quality 47156781710](https://github.com/AIArmada/ilmu360/actions/runs/47156781710) on `591a159a1268b2b121bd93dcd6edd5d1bd4ba3ad` passed PHPStan, Commerce contracts and Chromium smoke. At the last inspection, 12 Pest shards had passed, shard 15 had four failures caused by unseeded reviewer roles, and five shards were still running. This is partial evidence, not a full pass. Rector/Pint reported style differences; bot commit `2dee77aaca44ffe891fbc520b2d07c31d8a844c6` also incorrectly removed the digest list-shape check because the input PHPDoc claimed `list<string>` before runtime validation. Both workflows at the bot head ended in action_required without jobs. The next correction retains legitimate formatting, accurately types the unvalidated boundary as `array<array-key, mixed>`, validates list shape and string elements, and provisions authorized reviewer roles through the existing Role::findOrCreate pattern in the four unseeded test files (including one preventive correction in PersonSlugGenerationTest). No authorization relaxation, Rector suppression or workflow workaround. Full verification remains mandatory on the resulting head.

Further results from 47156781710: shard 9 confirmed the unseeded reviewer in PersonSlugGenerationTest (already corrected in 14b4b08a). Shard 7 exposed the additional mandatory registered_at field when creating registration fixtures quietly. Verified pinned Commerce EventRegistrationFactory::definition and registration table migration: the package supplies registered_at and all required defaults. Host factory now extends parent defaults instead of duplicating them, retaining host event factory, unique registration number and randomized status. This also avoids future drift in required defaults. At last inspection of the superseded run, 13 shards passed, three failed (six test failures total), two had been interrupted or were otherwise non-successful. Fresh exact-head full CI is required; do not infer a pass from the partial run.

### Exact-head full PostgreSQL baseline and final review follow-up

At `81707b4fcf0e58d03bf02ed11e59d2ca49c13157`, [Quality 47158736365](https://github.com/AIArmada/ilmu360/actions/runs/47158736365) and [style 47158736444](https://github.com/AIArmada/ilmu360/actions/runs/47158736444) succeeded. All 18 PostgreSQL Pest shards: 5,884 passed, 39,034 assertions, 4 skipped, 2 warnings, zero failures. PHPStan, Rector, Pint, Commerce namespace contracts and aggregate Quality passed. Chromium: 2 passed, 5 assertions. Real Redis: 3 passed, 17 assertions. Production-only Composer install passed; dedicated focused step intentionally skipped with run-tests (earlier focused run passed at b20d88d0). See [exact-head checkpoint](https://github.com/AIArmada/ilmu360/pull/8#issuecomment-7386407262).

Independent follow-up confirmed the original institution-name invalid-row test exercises pre-transaction validation, not rollback. Retain it under an accurate title and add a separate two-valid-row replacement test whose second creating event throws after confirming the first insert exists and original rows have been deleted. Assert all original stored attributes, including IDs and primary flags, restored. No production code change. Reconcile all 26 changed non-doc paths (11 previously incorrect PR flags), all 15 findings headers and severity totals (2 critical, 11 high, 51 medium, 4 low). New regression and exact-head CI remain pending at commit time. No additional SQLite verification: owner expressly waived it in conversation; no SQLite pass claimed and no CI workflow change. PostgreSQL remains the verified runtime driver.

External gates: source inspection of majlisilmu-app e4669ef9 confirms OAuth access-token exchange and immediate session issuance; deployed audiences and coordinated release unverified (A03-001/A03-004). Public sharing origin configuration must be confirmed (R1-PR-006). A03-010 should enforce host policy via canonical locked acceptance boundary; design held for Wave 2. Actual demo-account and membership evidence exposure remain operational checks (A14-001/A03-011). No production access. Hold affected tickets until prerequisites resolved; unrelated Wave 2 batches may proceed only after explicit release. No merge authorized.

## Wave 3 checkpoint — 2026-12-04

Exact inspected source head: `26c1541e2a1e1f79d7513a4ddf6e9fb51efed5c3`; Commerce pin: `268721f7c90d090b9ff9e68dc6164db7d4d0b7c1`. This checkpoint does not certify a later commit.

- Wave 2: 68/68 implementation queue entries are IMPLEMENTED, not independently VERIFIED. Wave 3 remains active.
- [Quality 47271109928](https://github.com/AIArmada/ilmu360/actions/runs/47271109928) passed all required jobs at `1789d4da0687a7e68478ce7ca554b3243fffa746`; later changes supersede that result.
- [Quality 47290705661](https://github.com/AIArmada/ilmu360/actions/runs/47290705661) at `fa621b83`: 17/18 PostgreSQL shards passed, shard 11 failed six Google signup attribution cases; PHPStan, Rector, Pint, namespace, targeted Commerce and Chromium passed.
- [Quality 47292830032](https://github.com/AIArmada/ilmu360/actions/runs/47292830032) at `e9f1e95acc3ae131bb41aab0088995df0aa8ef19`: all 18 PostgreSQL shards, Chromium, PHPStan, Rector, namespace and targeted Commerce passed; Pint alone failed. The Google attribution fixtures now have a matching hosted-domain claim (example.test), consistent with the resolver's authoritative email rule. This preserves the security boundary. The eight-file regression candidate listed in [the earlier checkpoint](https://github.com/AIArmada/ilmu360/pull/8#issuecomment-7404970239) is represented in the subsequent integrated changes; do not cherry-pick the older candidate over them.
- The style bot `26c1541e` changes only three test files (import order and class qualification). [Quality 47293091266](https://github.com/AIArmada/ilmu360/actions/runs/47293091266) and [style 47293091269](https://github.com/AIArmada/ilmu360/actions/runs/47293091269) ended action_required; no Quality jobs were returned. Exact-head full CI remains required.
- Recursive Git tree comparison against all 15 inventories: 5,072 historical baseline paths, 5,081 current non-tracker blobs; 259 previously REVIEWED paths with different blobs, 3 other changed dispositions, 3 removed baseline paths, 12 newly tracked paths. [WAVE_3_PATHS.tsv](WAVE_3_PATHS.tsv) is the exact-head reconciliation worklist. These entries require current-source review or explicit removal/exclusion disposition, not automatic sign-off. Historical baseline and prior review hashes are unchanged. Removed paths are the obsolete LoginRequest and RegisterRequest (A03-008) and retired media migration command; final reference checks remain required.
- External gates still open: deployed demo account exposure, historical membership evidence exposure, mobile Google ID-token and 2FA client coordination, deployed sharing origin/audience configuration. Dependency-audit and frontend build evidence, complete ticket-by-ticket independent review, and final exact-head CI remain outstanding. SQLite waived, not passed. No merge authorized.

### Wave 3 independent follow-up — evidence identifiers and signup atomicity

Reviewed source at `632487d95c405b28c7eaa091801814d794360a72`. The media table uses a bigint primary key; both private evidence download controllers previously accepted any digit string, including values exceeding PostgreSQL's signed bigint range. Centralized positive integer-range validation in MediaEvidence before querying, preserving account, collection and disk authorization. Extended both existing route regressions with malformed, zero, overflow and excessively long numeric IDs.

Signup attribution recording used unchecked Eloquent create(), which can return an unsaved model on a creating/saving veto. The direct signup workflow could then commit an account without its immutable attribution receipt. Explicitly check save() before constructing the snapshot. Added a real creating-event veto regression verifying account and receipt rollback. Runtime verification pending; no authorization relaxation or compatibility shims.

### Wave 3 green checkpoint and additional review

At `a10ebe600ddcb125f0fae1cdbe2e6ec59b5939db`, [Quality 47300317680](https://github.com/AIArmada/ilmu360/actions/runs/47300317680) and [style 47300317717](https://github.com/AIArmada/ilmu360/actions/runs/47300317717) passed: all 18 PostgreSQL shards, PHPStan, Rector, Pint, Chromium and targeted Commerce integration. Workflow-configuration validation skipped because workflows were unchanged.

Confirmed two additional defects. The pinned Commerce RegisterForFreeAction looks up idempotent registrations by event/scope/key but not registrant, and normalizes the key with mb_trim. The host previously captured existing IDs before the canonical scope lock and with an untrimmed key. The host now uses the same canonical scope lock inside its transaction, checks the original registrant morph and identifier before replay, and uses the normalized key in the pre-read. Regression covers same-account replay, whitespace normalization, cross-account and anonymous replay rejection. The upstream package's generic replay contract is still a separate Commerce review item; no upstream edits were made here.

Discovery previously removed explicit null/empty matching_event_id constraints during normalization, permitting broad search instead of an empty result. Preserve explicit matching constraints, normalize IDs, and route to the existing database constraint; regression checks empty, malformed and valid constraints. New exact-head CI pending. SQLite remains waived. No merge.

### Wave 3 push delivery response integrity

Reviewed notification preference and destination transaction boundaries, push delivery, report lifecycle and changed member attribution writers at `a80aad6ef7aa75d8627f072066e63a28b81836f6`. Confirmed PushChannel marked any HTTP 2xx response delivered, even without an FCM message name or with a non-string value; it also retained arbitrary provider response metadata. Require a nonblank string message identifier and retain only the canonical identifier. Extend mixed-success and all-failure regressions to cover malformed and missing message IDs and ensure unexpected provider metadata is not retained. The previous Rector finding (empty-array assertion) was already corrected by style commit `a80aad6ef7aa75d8627f072066e63a28b81836f6`; runtime checks for the previous registration/discovery pass were still running at review time. New CI pending.

### Wave 3 authoring and media write review

At `6339d988a96529ded625d85686c95f1337c7dac5`, reviewed the changed DonationChannels catalog and reconciliation writers, Organization address writer, Venue and Reference lifecycle actions, Events organizer, taxonomy, escalation, series, moderation, account ownership, change announcements and schedule writers, plus Inspiration and Media infrastructure. Confirmed three further gaps: series save could send a malformed identifier to a UUID query and silently clear language assignments on malformed payloads; prayer expression updateOrCreate issued an unchecked preliminary write before the checked write; shared multiple-media synchronization silently discarded non-upload entries and could then clear the existing collection. Reject invalid series inputs, build the prayer expression with firstOrNew and one checked save, and reject non-upload media entries within the locked transaction. Added regression coverage for all three. Previous Quality 47302777976 was superseded during its runtime shards; its sole completed static failure was corrected by the style commit. Latest Quality 47303335930 was still running when this review began. New exact-head tests pending; no merge.

### Wave 3 membership review and prayer correction

At `6a448da5b8ca6eff0464baa337ed7d477fa0f9f4`, audited invitation writes and acceptance, application submit/review/discard, membership policy, membership hooks and organization workspace authorization. App approval/rejection had combined an arbitrary global role assignment with a context-dependent admin/moderator role check rather than requiring a global reviewer role. Align with the global reviewer predicate already used by the resource and evidence policy; discard authorization also explicitly checks the global super-admin role. Invite/revoke now validate both UUID inputs. Regression checks mixed global-viewer/scoped-admin privileges and malformed write identifiers. The previous prayer firstOrNew change also required explicit fill for existing records; corrected and added an existing-expression update regression. AppMembershipHook keeps the full membership audit snapshot as the approved A03-018 specification explicitly requires; do not claim the snapshot is bounded. The preceding push delivery checkpoint passed all static checks, but runtime CI was superseded; latest quality pending.

### Wave 3 saved-search and engagement lifecycle review

At `a649a5fb519d21bc6b8d37f969ddb81522977df5`, reviewed the discovery selection and saved-search notification contracts, account lifecycle contributors, identity persistence and GitHub issue transport. Saved-search notification matching constrained to one event still inherited request pagination, so page 2 could suppress a match (including synchronous notification jobs). Provide an explicit first-page selection in the notification path while preserving ordinary search pagination; update the interface, implementation and characterization double, with a real page-2 regression. Engagement restoration previously snapshotted cancelled going responses as active attendance and retained removed event bookmark rows on detach. Snapshot only active event responses and bookmarks, scope event-going queries to the event morph, and detach all event bookmark states. Regression covers active and cancelled attendance and removed bookmarks. Previous Quality 47304651942 passed PHPStan and Rector; Pint failure was addressed by the two-file style commit `a649a5fb519d21bc6b8d37f969ddb81522977df5`. Runtime and exact-head verification still outstanding.

### Wave 3 contribution, MCP and registration export review

At `3262219f94be5c6f463c1640e13159ac573221e4`, reviewed AI budget checks, community release authorization and suppression, MCP documentation resources/session context, contribution apply writers, registration export, participants and refund authorization. Participant identity lookups in the CSV export and participant workspace searched the complete serialized metadata with a substring match. This could include records whose unrelated metadata contained the same hash, and prevents exact JSON-path query planning. Both now use equality on the canonical event_checkout.identity_document.lookup_hash field. Workspace text search also treats LIKE wildcards literally, consistent with the export. Added canonical versus unrelated/partial-hash regression cases. Prior Quality 47304651942 passed PHPStan, Rector and targeted Commerce integration but its runtime shards were superseded; latest CI pending. No merge.

### Wave 3 search reader pagination correction

At `eadef0526ce390e2082f41650e8717975af433d5`, independently traced the previous explicit notification page fix through both concrete readers. PostgreSQL hydrated direct and nearby queries and Typesense hydrated text and geo queries still used ambient pagination rather than the criteria page. Propagate the criteria page across every hydrated branch, matching the already explicit ID-only readers. Extend the Typesense engine regression to assert page 1 despite a page-2 request, and the real geographic notification regression to exercise the same boundary. Reject malformed raw Typesense document UUIDs before PostgreSQL lookup. Reviewed public-event rehydration and schedule/card relationship constraints. Exact-head runtime verification pending.

### Wave 3 identity and token persistence review

At `b4b734e06b44199527cd8d5902ddc9939f35d23b`, reviewed OAuth identity linking and callbacks, authenticated account settings, administrative persistence, and token creation. A stale email-verification request could otherwise verify a concurrently replaced email address because the default model method writes only the verification timestamp. Lock and compare the currently persisted email before verification, and lock the profile writer before reading contact state. Explicitly reject vetoed account creation, provider verification, and API/MCP token creation instead of returning a false success. Regressions cover stale-address verification, verification veto, and vetoed token creation across both paths. Quality 47306251127 passed PHPStan, Rector and Pint before the runtime matrix; new exact-head verification required. No merge.

### Wave 3 public occurrence discovery and contribution picker review

At `e7d1c8bbf158d2a33def5c2895f7bf120569f3b1`, reviewed person title writes, inspiration lifecycle/read paths, prayer preview and anchor resolution, event schedule/authoring paths, public contribution target search, contribution/referral/saved-search entry points, and MCP preflight. Public PostgreSQL discovery's non-grouped time expressions selected the earliest occurrence regardless of visibility/status; this allowed a hidden earlier date to exclude a public event or influence sorting/time filters. Add explicit public-only occurrence selection to the discovery reader without changing management schedule semantics. The contribution target picker also used an unconstrained occurrence existence check; apply the shared public predicate and constrain hydrated occurrences, with stable ordering and bounded limit. Regression covers a public event with an earlier private draft and an event with only private occurrences. Exact-head runtime verification pending; no merge.

### Wave 3 membership Livewire and taxonomy mapping review

At `62cf7d9a32f5513586179b045c8a7b83376bd94e`, reviewed membership claim and invitation entry points, the mapping/service/evidence path, saved-search reader, referral/attribution and identity entry points, rate-limit configuration, media URL routing, bootstrap exception handling and production seeder guards. The invitation redirect and claim subject/form-context properties were client-writable Livewire state; lock server-derived fields to prevent redirect or claim target/context substitution. The taxonomy mapping writer accepted arbitrary values, cast arrays to strings, and used potentially stale metadata; validate a canonical list of active domain UUIDs, deduplicate, acquire a row lock and merge into fresh metadata. Regression tests exercise property tampering, malformed and cross-taxonomy values, duplicate IDs and stale metadata. Source confirms that production seeders exclude demo users, but existing deployed accounts remain unverified. At this checkpoint Quality 47307951717 passed static analysis, Chromium and targeted Commerce integration; runtime matrix still running. No merge.

Runtime follow-up: [Quality 47307951717](https://github.com/AIArmada/ilmu360/actions/runs/47307951717) passed static checks, browser smoke and targeted Commerce integration. At the final pre-push inspection, 16/18 PostgreSQL shards passed, 1 failed and 1 remained running. Shard 6 identified a regression in the series language writer: the documented admin API explicitly permits null to clear all assignments. Normalize only that valid null to the empty list, while rejecting non-list and malformed values. Also validate taxonomy UUIDs before form-option lookups. The new WAVE_3_SOURCE_REVIEW.tsv is a scoped evidence ledger, not certification: inspected_base_blob refers to the pre-change snapshot, and pending rows may have earlier narrative review evidence. Final runtime, remaining source and external production gates remain open.

### Wave 3 static correction, dashboard aggregate and evidence reconciliation

At `e0ac6a26d59ac15709bfbedf28227e8d38d898db`, checked the style commit and Quality 47309622503. Its Pint and Rector findings were corrected by the three-file automated style commit; PHPStan owned-write analysis reported four errors from the union result of findOrFail(mixed). Use a single-key query plus firstOrFail to maintain a precise EventTerm type without ignores. The prior PostgreSQL runtime run 47307951717 finished 16 successful shards, one failure corrected in c340974 and one cancelled. The institution registration count previously hydrated every event model and then summed relation counts in PHP; aggregate the same scoped relation counts in SQL, preserving existing semantics, and cover multiple institutions and zero model hydration. Confirmed the pinned Commerce resolver maps registration scope IDs through CatalogApi and free checkout replays only write metadata for new registrations. Inspected remaining listed API contracts, frontend view mutation/URL sites, deployment and CI configuration, and selected registration boundaries. Reconciled prior scoped review evidence only where the corresponding historical blob exists; a changed blob requires reinspection. Ledger counts at candidate creation: {"PENDING_OR_PRIOR_NARRATIVE_REVIEW":68,"PRIOR_SCOPED_SOURCE_INSPECTION":107,"PRIOR_INSPECTION_CHANGED_RECHECK":31,"FIXED_PENDING_CI":10,"SCOPED_SOURCE_INSPECTION":70,"REMOVED_REFERENCE_CHECK_PENDING":3,"CHANGED_SINCE_DRIFT_SNAPSHOT_PENDING":8}. These are scoped inspections, not exhaustive certification. Final runtime and dependency audits remain pending; no merge.

### Wave 3 aggregate and discovery filter follow-up

At `6e7ab4ce518428078ae6819bb45cec2d50df811b`, Quality 47311801041 passed PHPStan, Rector, Pint, Commerce namespace contracts and Chromium; the PostgreSQL shards and targeted Commerce integration were still running at inspection. The institution registration aggregate now starts a new query builder on the existing query connection, eliminating the previous undefined ConnectionInterface::query() static error without changing SQL semantics. Inspected the current discovery criteria, both readers, filter vocabulary and storage normalization. Role-specific UUID lists were omitted from criteria normalization, and structured string filters could retain nested values or Typesense filter delimiters. Normalize role-specific identifiers, validate enum facets, language-code tokens and area-field identifiers at the shared execution boundary, and guard the readers against malformed role/reference values. Added a criteria-to-Typesense regression. Full exact-head CI pending; no merge.

### Wave 3 engagement restoration integrity

At `d01373b206f35402456fe168658c25e9fdfda625`, rechecked account access/settings persistence, event notification dispatch and engagement restoration against the pinned Commerce Follow, Bookmark and ManageResponsesAction contracts. Venue follows were recreated before the general follow snapshot, losing notification level and source because the subsequent firstOrCreate found the existing row; restoration also ignored creating-event vetoes from firstOrCreate and did not independently roll back earlier writes. Carry the recorded follow preferences and unfollow timestamp, require persisted rows, validate the account identifier, and restore within a transaction under the current account lock. Added preference preservation and later-bookmark-veto rollback regressions. Exact-head CI pending; no merge.

### Wave 3 participant workspace, export and submission reader review

At `81a13c9ae72bc0adf452ed4fd6e658d126a9d75b`, the style-bot Quality 47313278453 ended action_required with no jobs; prior Quality 47313081856 passed PHPStan, Pint, Chromium, Commerce namespace and targeted integration. Rector's test assertion formatting was corrected by the style bot; six PostgreSQL shards had passed at inspection, twelve were still running. Rechecked participant and contribution entry points, submission readers, media synchronization, and the export filters. Participant view authorization is now repeated on Livewire hydration (including after membership revocation) and pagination has a stable primary-key tie-breaker. Export UUID filters reject arrays, nested lists and comma-separated values instead of silently broadening the export; search terms are bounded to 255 characters. Submission reader UUID guards, bounded dashboard page sizes and deterministic ordering prevent malformed PostgreSQL queries and unbounded recent reads. Added three regression groups and reconciled 29 scoped source/fix entries with exact inspected blob and revision evidence. Pending statuses are not full verification. No merge.

### Wave 3 public reminder schedule follow-up

At `44f845e5a94331beb18ae9f4a3c091f1a431fda2`, Quality 47314546800 concluded action_required with no jobs after the style bot applied the Rector expectation changes. Prior Quality 47314280619 passed PHPStan, Pint, namespace and targeted integration checks; runtime coverage remained incomplete at inspection. Rechecked EventNotificationService and User model paths. Reminder selection previously used the unrestricted primary occurrence projection; private early occurrences could hide an eligible public reminder or select a hidden-only schedule. Query candidates using the public display occurrence relationship, eager-load that projection, and verify its actual start window and status before dispatch. Use the same selected timestamp for notification text and fingerprint. Added mixed/hidden-only schedule regression. Exact-head CI pending; no merge.

### Wave 3 global role isolation and regression evidence

At `f5a9962cb78fdf1f4729aaeb5cf3b87886572936`, Quality 47316307913 passed PHPStan, Rector, Pint, and Commerce namespace contracts; runtime jobs were still pending at inspection. Rechecked global role relation, EventPolicy, event approval, global audit gate/policy and announcement recipient selection. Ambient Spatie team role checks could grant an unrelated scoped administrator global event privileges or audit access. Global privilege checks now use the existing globalRoles relation; actual scoped event permissions remain delegated to MemberPermissions. Global moderator/super-admin announcement recipients are selected independently of the ambient team. Added negative unrelated-scope and positive global moderator regressions. Rechecked the changed account, feedback, email, push, series, media, membership, registration, prayer and saved-search regression blocks and the listed configuration/test helper paths; 23 source-evidence rows updated with verified pre-change blobs (scoped evidence, not a runtime pass). Exact-head full suite and external gates remain pending; no merge.

### Wave 3 canonical global authorization contract across policies

Inspected every feature policy containing ambient hasRole/hasAnyRole global privilege checks. The same root cause extended beyond Events to institution/person/reference, reports, contributions, community publishing, donation and inspiration administration, series/venue/space, pricing, registration, slug redirects and rewards finance/award/benefit/payout/recovery operations. Introduce AccountActor::hasAnyGlobalRole backed by the existing team-less globalRoles relation, route all identified global policy checks through it, and retain separately scoped membership authorization. Existing hasGlobalAdminAccess delegates to the canonical global role method. Preserve the style bot's intervening test import correction at `eab4042d85db0ede43565d1d13f696456edc8142`. Regressions check global actor contract and scoped administrator denial versus global finance staff permission. Added or updated 34 path evidence rows; exact-head CI pending. No merge.

### Wave 3 administrative entry points and dependency gates

At `9b5827647ac58f6c0e169016790892ff7cfaa693`, Quality 47317588583 passed PHPStan, Rector, Pint, browser smoke (including frontend build), Commerce namespace contracts and targeted integration. Sixteen PostgreSQL shards passed, shard 1 failed because SpaceModelRemediationTest mocked hasRole rather than the canonical global authorization contract, and shard 4 remained in progress at inspection. Replace the mock with a real globally assigned super administrator. Apply hasAnyGlobalRole at eight confirmed administrative or visibility entry points: moderation/review service and Filament access, private follow target lookup, deleted-account access and institution/person public-submission toggle visibility. Extend scoped administrator and global moderator regression to cover actual entry-point service/resource authorization. Add composer audit --locked and npm audit to existing integration/browser runners; findings are not suppressed and no new runner is required. Path-restricted GitHub default-branch search was used only to identify candidates; checks were confirmed at the exact PR revision. 11 path rows recorded against pre-change blobs. Full exact-head verification, remaining action/entry-point review and operational gates remain open. No merge.

### Wave 3 owner-bound organization donation and contribution reads

At `c1b6b0539c587cc8bf9dc26fd5b58e987614a5c3`, inspected the organization workspace, donation workflow and locked save action, owner-directory lookup and contribution detail/cancellation reads. An owner check performed before entering an unscoped donation writer could be invalidated by a concurrent administrative reassignment; implement distinct owner-bound save/delete commands with a transaction and the owner morph tuple on the locked row query. Owner fields are derived from the explicit command, not payload overrides. Preserve trusted global administration's intentional reassignment path. Reauthorize workspace hydration against live membership; replace the contribution receipt/cancellation double lookup with a single proposer-and-UUID constrained query, validate full inspection UUIDs and add deterministic tie-breakers to contribution pagination. Added regression coverage for reassignments and membership revocation. 6 rows updated. CI pending; no merge.

### Wave 3 engagement restoration privacy

Inspected exact pinned Commerce ManageResponsesAction and response/follow schemas. The account snapshot omitted response visibility, source and metadata, so restoration selected Event::defaultResponseVisibility (public). Snapshot and explicitly restore these fields, reject missing or malformed visibility rather than default to public, and skip preexisting responses under a row lock (including cancelled ones). Follow snapshot restoration retains notification preferences, mute/block timestamps, nullable notification level and metadata for both venue and general rows. Regression covers private response restoration, preservation of a newer cancellation and follow preferences. The prior revision passed PHPStan, Pint, Commerce namespace and workflow validation before runtime completion. CI pending; no merge.

### Wave 3 npm security findings

Quality 47320310060 browser job 145000015675 executed the new npm audit gate and reported nine vulnerable packages (seven high, two critical): axios, follow-redirects, form-data, nanoid, postcss, shell-quote, concurrently, source-map-js and vite. All were reported fixable without --force. The local execution environment cannot resolve registry.npmjs.org. Use a temporary, same-repository PR #8-only workflow to resolve the lockfile using npm's own solver with scripts disabled, audit the result and verify a clean install, then commit only package-lock.json via a non-force push. Remove the temporary workflow after the remediation run; do not relax the permanent audit gates. PHP dependency audit remains pending. No merge.
