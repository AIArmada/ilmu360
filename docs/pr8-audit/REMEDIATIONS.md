# Historical remediation ledger

Source: PR #8 description at `c108b2a16fa0342436f33f07f52d48fc3e8596f1` ([PR](https://github.com/AIArmada/ilmu360/pull/8)). 68 recorded entries copied as written. These are historical implemented-fix claims and regression descriptions, not per-file review certifications. Use commit and changed-path inventories for navigation. Check CI separately; historical "CI pending" notes are preserved rather than silently upgraded.

- [x] SavedSearches: use primary-key pagination when deleting an owner's searches so deletion does not skip rows across chunks. Preserve per-model deletion behavior and both owner predicates.
- [x] Add regression coverage with 1,001 owned searches and unrelated owner/type controls.
- [x] Events: use keyset iteration for submission, announcement and media cleanup to avoid skipping rows as they are deleted.
- [x] Registration: use keyset iteration for participants, answers and attendance; bound memory for event check-in cleanup. Add direct pre-vendor-cascade regression tests for Events and Registration with 1,001 records and unrelated-record controls.
- [x] Identity / Shared: reject nonlocal or ambiguous redirect paths, including absolute same-host URLs that normalize to network-path references; preserve valid local paths and queries.
- [x] Platform CAPTCHA: honor explicit enablement and reject verification when credentials are missing or blank, rather than silently selecting the null verifier. Add regression tests for both security fixes.
- [x] Organizations: validate state and city against canonical country/state identifiers; reject malformed or inconsistent IDs before changing the address. Regression verifies existing address is preserved on rejection.
- [x] Communications: bound encrypted push-installation lookup to 100-model batches; preserve recipient and channel scoping. Regression covers 101 destinations and cross-account rejection.
- [x] ShareTracking: reject ambiguous or non-HTTP destinations, credentials, malformed paths and traversal; treat method mismatches as unavailable and preserve URL fragments when adding tracking parameters. Regression covers unsafe URLs and valid query/fragment handling.
- [x] DonationChannels: reject nonexistent update targets rather than creating replacement records; reject non-array synchronization payloads rather than interpreting them as a destructive empty set; bound removal of unmatched channels. Regression tests cover both invalid mutation paths.
- [x] Inspirations: revalidate active status and locale when hydrating cached candidate IDs; prevent stale cache entries from exposing inactive or wrong-locale content. Regression tests simulate stale cache candidates.
- [x] Community: enforce the complete seven-day delay from the UTC month boundary, not the last whole second of the month. Test both sides of the exact threshold.
- [x] Reports: serialize immutable resolution data rather than a live model reference in queued notifications, preserving the original status and resolution note after reopening. Regression tests queue serialization and reopening.
- [x] Feedback: ensure triage notification copy reflects the triage transition, even when the feedback is closed before delivery. Regression tests queue serialization and later closure.
- [x] Membership: use Commerce's canonical subject lock around application invitation issuance, validate inviter and expiry, respect configured token length, check save success, and defer queued email delivery until commit. Preserve app-specific duplicate-recipient and owner-role guards. Regression coverage for expiry and after-commit delivery.
- [x] Discovery: normalize area assignments without coercing nested arrays or retaining numeric keys, empty roles, invalid UUIDs or malformed non-array input. Regression covers mixed valid/invalid assignments.
- [x] Persons: validate affiliation replacement payloads and institution IDs before mutation; serialize synchronization, attach and edit operations using the person row lock; allow explicitly nullable affiliation fields to clear; reject missing or foreign person-name update targets rather than creating replacements. Regression tests cover invalid replacements, nullable fields and ownership.
- [x] Institutions: lock the institution and replace names inside a single transaction, preserving original names if any later row fails. Regression covers atomic rollback.
- [x] Shared directory persistence: preserve explicit private contact/social visibility and reject malformed boolean flags before replacement; lock and transact contact/social replacement; clear omitted state, city and area selections on country changes and validate final regional IDs. Regression covers privacy and country changes.
- [x] Registration: batch parent/child graph validation with up to 500 IDs per lookup and use a min-heap for deterministic leaf-first ordering; preserve missing-parent, cross-event and cycle rejection. Add a query-budget regression for a 41-registration tree.
- [x] ShareTracking: stream abandoned guest affiliate links and attributions by primary key instead of loading all records at once; add a regression covering 1,001 attribution rows.
- [x] Rewards: rotate quiet-hour and ambiguous in-flight slots by last inspection time to prevent a bounded dispatch/reconciliation batch from starving later work; keep frozen due times and delivery states intact. Regression covers both starvation cases.
- [x] Prayer: reject malformed seconds and non-integer JAKIM day/month echoes and Ummah monthly echoes before accepting provider data. Add provider and clock regressions.
- [x] SlugRedirects: update redirect usage counters with one atomic SQL increment instead of read-modify-write, preserving concurrent increments and eliminating model hydration. Regression verifies the one-query update.
- [x] References: reject malformed author replacement payloads and invalid UUIDs before syncing with Commerce; preserve explicit null/empty clearing, normalize duplicate UUIDs in linear time. Regression verifies existing authors survive invalid inputs.
- [x] Places: make space record and institution link mutations atomic under a row lock; reject malformed institution lists and prohibit assigning a linked catalog space to a venue. Serialize venue-wide facility synchronization. Regression tests cover rollback and ownership invariants.
- [x] Engagement: bind restored follow and bookmark actors to the actual account instead of snapshot-supplied actor IDs; stream response deletion by primary key. Regression covers cross-account restoration.
- [x] Synchronize with merged PR #7 at refactor 576cd87a; verified all 37 previously modified files against full Git trees with zero overlap.

- [x] Moderation: use primary-key iteration when deleting reviews to avoid skipping rows; direct 1,001-review regression preserves unrelated reviews.
- [x] Contributions: deduplicate selected IDs and process at most 500 requests per batch, retaining per-model deletion and error isolation. Regression covers 501 requests, duplicate selection and an unselected control.

- [x] AI: preserve incurred monthly spending when account attribution is detached, store only usage log IDs in the lifecycle snapshot, restore only unassigned rows and ignore non-USD charges in the USD ledger. Bound pricing bulk deletion to 500 IDs and deduplicate selections. Added budget and bulk deletion regressions and updated account restoration expectations.

- [x] GitHubIssues: enforce existing feedback bans in both MCP tools, match API authorization, return an explicit uncertain-creation error on connection failure without retrying non-idempotent requests, and reuse a single request ID for issue content and API response. Added regressions for API/MCP authorization and connection failures.

- [x] Referrals: resume outstanding rewards for an already-qualified source, validate the live reward source before fulfilment, skip fulfilled/reversed rewards, bound candidate reads, and propagate failed job/rail operations to the queue after attempting remaining rewards. Added replay and exception-propagation regressions.

- [x] MCP: isolate documentation preflight acknowledgement by authenticated account, audience and explicit session; retain account-only context for clients without a session identifier, hash context keys, bound metadata traversal and remove duplicate context parsing. Fail closed if required guide content is unavailable. Regression covers shared session identifiers across accounts and distinct sessions within an account.

- [x] Platform: replace MCP remote media download transport with Commerce PinnedHttpClient bounded downloads, disable redirects, redact raw connection exceptions, and key telemetry request limits by authenticated Sanctum account or network IP instead of untrusted request identifiers. Added oversized-response and rate-limit isolation regressions.

- [x] AI: correct architecture write resolution with an explicit owned-table query, preserving attribution-only updates without changing ledger timestamps.
- [x] Moderation and Contributions: scope moderation account attribution to its morph type, restore only fully unassigned actors, validate UUIDs and deduplicate/batch restore writes in groups of 500. Regression coverage for morph isolation and 501 contribution requests with already-attributed controls.

- [x] GitHubIssues: remove raw upstream error content from public API/MCP responses, preserve failure codes and upstream status, reject redirects and map unexpected non-error statuses to 502. Add error sanitization and redirect regressions.
- [x] MCP OAuth registration: limit redirect lists to 20 unique URIs of at most 2,048 characters, require list shape, reject URI fragments and user information, and add six invalid-registration regressions verifying no client is persisted.

- [x] Platform API: use the canonical validated request ID for GitHub reporting and remove the separate ID generator; regressions cover missing, valid and malformed headers. Resource reads use one schema listing for default ordering and already-loaded attributes for generic titles, with primary-key tie-breakers. Added zero-query title and ordering regressions.

- [x] Platform API: enforce per-record view authorization on admin collection pages and related pages for registered resources before returning attributes; reject pages containing denied records. Consolidate schema queries for generic/admin/member search columns and reuse the record-binding builder. Added authorization and single-schema-query regression coverage.

- [x] Communications and Membership: reject snapshot rows belonging to a different account or recipient type; validate and deduplicate application IDs, limit membership-pivot inserts to 100 rows and application updates to 500 IDs. Added cross-account restoration and large application restoration regressions.

- [x] Membership/Authz and Identity: require restored account ID and morph type for scoped and global authorization snapshots; restrict global rows to null scope, bound inserts to 100 and scoped definition/scope locks to 500 IDs in deterministic order. Delete Passport refresh tokens via a subquery without materializing token IDs. Events: keyset owner detachment, validate and deduplicate restoration IDs, lock ownerless rows during reassignment and require both submitter fields null. Added scoped/global snapshot isolation and 501-submission restoration regressions.

- [x] Identity/SavedSearches: validate snapshot ownership and preserve live social identities on uniqueness conflicts; require explicit saved-search owner in the restore contract and skip existing records. Registration/Reports: validate and deduplicate UUIDs, bound restore updates to 500 IDs, require both morph fields null, and bound retained-fact counts. Added social identity conflict, saved-search isolation and 501-registration regressions.

- [x] DonationChannels, Institutions, Persons, Places and References: validate and deduplicate directory verifier restoration UUIDs, sort IDs and bound updates to 500 IDs while preserving existing verifier assignments. Added malformed-ID, unrelated/reassigned row and 501-channel restoration regressions.

- [x] SlugRedirects: filter malformed UUIDs before batched bulk deletion so invalid IDs cannot abort valid deletions on PostgreSQL. Feedback: reauthorize reply access on the locked current feedback row to prevent stale reporter authorization. Added regressions for both paths.

- [x] Inspirations: enforce valid status, title/source length and category shape at the direct save boundary; reject explicit null titles; deduplicate and validate bulk deletion UUIDs and bound SQL ID lists to 500. Regression coverage for six invalid mutations and 501 selected records with malformed/duplicate IDs and an unrelated survivor.

- [x] Persons: validate/deduplicate pending-verification UUIDs, lock current pending rows in deterministic 100-ID batches and preserve model lifecycle events. References: bound family selection/descendant SQL lists to 500 IDs and reindex family members in 100-record batches without removing hidden descendants from the reindex path. Added verification status/selection and reference query-binding regressions.

- [x] CI remediation: resolve the canonical socialite table and configured authorization pivot tables explicitly for owned-write analysis; accept the actual model-key types at the reference batch boundary, reject malformed UUIDs and accumulate batch rows without repeatedly merging collections. Extended reference regression to cover invalid UUIDs.

- [x] Reports: enforce existing moderator authorization at the triage action boundary, validate malformed UUIDs in bulk deletion and report-subject lookup before querying; regression coverage for unauthorized direct triage and malformed IDs.

- [x] Multi-package batch: Institutions pending verification uses deterministic locked 100-ID batches; AI and Contributions bulk deletes skip malformed IDs; Identity prayer preferences validate UUIDs, serialize on the account lock and bound insert/delete statements; SavedSearches serialize creation limits, guard malformed restore rows and update stale regression caller; ShareTracking validate profile/child IDs and snapshot section shape; Engagement validate restored subject morphs, IDs and response types; References stream child hierarchy refreshes in deterministic 100-row pages. Added/extended seven regression files.

- [x] Communications/Identity/Organizations/Feedback: serialize push mutations and inbox-read signals at the account lock, reject malformed restoration records and preserve live communication destinations, bound email destination hydration, resolve organization slugs without UUID cast errors, consolidate account hydration, validate issue URL scheme/credentials/port/number. Five regression files.

- [x] Registration/Membership/Discovery/SavedSearches/Rewards: isolate attendance reads by canonical attendee morph, reject foreign registration IDs under lock at self-check-in, deterministic attendance locks and planner reads, bound planner IDs, validate membership and search scalar inputs, batch label resolution, keyset-stream subscribed searches and pending digest cancellation. Four regression files.

- [x] Engagement/Events/Institutions/Persons/References/Reports/MCP: validate IDs at reader boundaries, batch aggregate state and report/label reads to 500 IDs, preserve anonymous engagement counts, eager-load reference parent/media relations, deduplicate event submission IDs in SQL, reject invalid Passport identifiers. Four regression files.

- [x] Contributions/Institutions/Persons/Places/DonationChannels: recheck locked cancellation proposer, reject malformed name/title replacements, retain title award/expiry metadata, serialize title and affiliation writes, batch bridge deletions, reset payout verification on owner change, lock institution donation reconciliation and index stored fingerprints. Fixed inspiration regression baseline to use persisted attributes; six regression files extended.

- [x] Platform: track all MCP multi-upload temporary paths and clean partial files, bound token names and query only MCP tokens, register rollback cleanup for newly synced media, bound mobile telemetry properties to 16 KiB encoded per event and require list-shaped batches, update frontend contract. Three regression files extended.

- [x] Events: serialize verified guest submission claims against current account and submission state, lock related event creator records, reject malformed account IDs and partially assigned submissions, and process 100 submissions per batch. Added four regression cases covering stale verification, partial attribution, batched claims/replay and malformed identifiers. CI pending.

- [x] Registration: share one scope-aware pass resolver across staff check-in and attendance corrections, select only compatible registration/occurrence/session passes with deterministic specificity ordering, reject foreign occurrence IDs before writing, and eliminate redundant post-check-in hydration. Reports: permit explicit null descriptions and resolution notes, matching nullable storage. Three regression cases added; CI pending.

- [x] Contributions: enforce the existing review policy at the approval/rejection mutation boundary, recheck under the request lock, validate UUIDs in lifecycle and reader lookups, restrict subject types to the canonical enum, and order pending selection deterministically. Updated authorized reviewer fixtures and added direct unauthorized-review and malformed-identifier regressions. CI pending.

- [x] Reports/SavedSearches: enforce strict report field types and 2,000-character text limits, reject explicit null required fields and malformed report UUIDs, skip escalation counts for non-event subjects, serialize saved-search deletion against the current owner and reject vetoed deletions before attribution reversal. Membership/SlugRedirects: validate mutation identifiers before UUID predicates, reject malformed redirect targets and overlong recorded slugs. Four regression files extended. CI pending.

- [x] DonationChannels: reload and lock current status before transitioning, preserve existing verifier/timestamps on repeated verification, validate mutation and reader UUIDs, bound bulk deletion/report-subject reads and count successful deletions. Referrals: isolate source reader failures per reversal rail while preserving retry propagation; validate account identifiers in qualification and landing. Inspirations: guard admin UUID lookups. Six regression cases across four test files added; CI pending.

- [x] Organizations: serialize primary-address mutations on the aggregate, authorize under lock, prevent address clearing while country-dependent donation channels remain, reject malformed organization/account identifiers. Engagement: centralize validated mutation model resolution. Feedback: bound reporter pages and recent lists to 100, avoid impossible offset queries, stabilize ordering and reject malformed reporter identifiers. Four regression files extended; CI pending.

- [x] Institutions/Persons/Places/References: reject unsafe or malformed prune ages at CLI and action boundaries, validate account UUIDs in directory verifier detach/restore operations, serialize explicit status transitions and preserve timestamps on repeated same-status requests. Added parameterized regressions for prune input, verifier identities and replayed transitions. CI pending.

- [x] Contributions: clear staged media within the locked decision transaction; defer review notifications through the actual outer commit; fail cancelled saves before applying downstream state. Membership: reject failed application deletion so evidence cleanup rolls back. Communications: fail closed for vanished partial accounts and malformed notification preference IDs. Feedback: isolate note updates from dirty model snapshots, reauthorize GitHub linking under lock, require successful saves before notifications/escalation, reject query/fragment-bearing GitHub links. Added regression cases for outer rollback, malformed notification accounts, dirty feedback snapshots and tokenized links. CI pending.

- [x] SavedSearches: lock owner-scoped deletion batches in one transaction, rollback vetoed deletions, deduplicate restoration snapshots and batch existing-ID lookups, reject failed updates and malformed restoration owners. SlugRedirects: atomic redirect-chain updates, lock administrative updates, validate bulk and usage identifiers, detect vetoed writes. ShareTracking: reject nonpositive pruning limits, rollback failed guest/link/attribution deletions, guard link-detachment UUIDs. Added five regression cases. CI pending.

- [x] Rewards: require durable saves for digest planning, dispatch, reconciliation and cancellation; reject malformed digest category arrays before recipient resolution. Three parameterized regression cases added. Concurrent saved-search/slug-redirect and share-tracking commits retained. CI pending.

- [x] Registration: serialize participant attendance with fresh participant row locks, validate selected passes using configured Commerce models, detect vetoed attendance/log saves before reversing rewards, defer self-check-in notifications until outer commit, validate refund identifiers and require persisted offline payment metadata before confirmation. Rewards: reject malformed program/version identifiers for enrollment, leave, reacceptance and preclaim. Six regression cases added; CI pending.

- [x] AI: remove configurable currency labeling from USD-denominated usage accounting and stream ordered pricing candidates without hydrating the entire catalog. Extended the usage logging regression to assert USD currency. CI pending.

## Remaining scope at snapshot

- [ ] Ai, Communications, Community, Contributions, Discovery, DonationChannels, Engagement, Events
- [ ] Feedback, GitHubIssues, Identity, Inspirations, Institutions, Mcp, Membership, Moderation
- [ ] Organizations, Persons, Places, Prayer, References, Referrals, Registration, Reports, Rewards, SavedSearches, ShareTracking, SlugRedirects
- [ ] Host, Platform, Shared, routes, configuration, database and Commerce package integration boundaries
- [ ] Verify authorization/owner isolation, input validation, concurrency and transaction integrity, query plans/indexes, bounded reads, caching/invalidation, external requests and dependency security
- [ ] Static analysis, formatting, regression and full CI suites

The checked items represent source-level fixes and added regression coverage, not a completed repository-wide audit. Quality passed on 90f771c5. On 0aa2d64f PHPStan, Rector and Commerce namespace checks passed; Pint failed and the code-style workflow committed formatting fixes on 2663a42d. Latest CI verification is pending; full Pest suite has not yet run. PR #7 merged; synchronized the audit branch with refactor at 576cd87a. Latest merged-baseline CI pending.

## New work

Record new findings in the owning agent's findings file. Link exact commit and tests; the coordinator may summarize integrated changes here without altering the historical record.
