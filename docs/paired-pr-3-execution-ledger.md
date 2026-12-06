# Paired PR 3 execution ledger

Temporary tracking for the complete implementation contract in this branch's pull request description. Remove before final merge.

- Baseline inventory: pending
- Runtime implementation: pending
- Exact-head verification: pending
- Dependency synchronization: pending

Record exact SHAs, source evidence, test counts, query budgets, CI links and unresolved blockers here or in the PR description; do not duplicate previous work.

## Wave 6 batch 1 — guest claim integrity and inventory

- Baseline head `1cc926ebdec4597fa33371880110fcafa4a69fad`. Read feature manifest and exact source of AffiliatesShareTrackingService (2,999 lines), ShareCohortAuthority (500), AdminShareAnalyticsService (748), AffiliatesShareTrackingAnalyticsService (1,004), ShareTrackingAnalyticsService (274), ClaimGuestProfileAction (216), ManageShareTrackingAccountLifecycleAction (265), GuestClaimLookup, GuestClaims and GuestClaimSnapshot.
- W6-I2 partial: align lock ordering with upstream affiliate-before-capability; explicitly restrict capability queries to global scope, revalidate affiliate/verifier while locked; same-claimant retry requires the actual claim verifier; sealed-race fallback uses exact verifier and affiliate. Claim page read also requires matching verifier. Host consent, marked-profile policy, recipient selection and history evaluation limit unchanged.
- Added superseded-capability regression covering write retry and read-only claim page, retaining existing Wp3 claim and two-connection race tests. Not executed locally; exact-head CI pending.
- W6-I1 partial source map: AffiliatesShareTrackingService already delegates landing/outbound/touchpoint writes and outcome posting, but direct package mutations remain in deleteUserTracking, disarmPreservedShareFacts, revokeGuestCredentials, disarmClaimedGuestSources, createOrReuseAffiliateLinkInTransaction, issueGuestAffiliate and findGuestAffiliateForCredential. Lifecycle snapshot/restore still uses package models. Analytics services use package models and collection aggregation; ShareCohortAuthority uses host-specific SQL and must retain cohort policy. Host receipt tables/writers are declared in ShareTracking feature.json. Full caller map and baselines still pending.
- W6-I3/I4/I5/I6 and W7-I1/I2/I3 remain open; coordinate with #19 and upstream #101. No dependency pin change until usable synchronized candidate; no merge authorization.

## Wave 6 batch 2 — canonical identity provisioning and usage

- W6-I2 partial: guest profile creation and separate proof issuance now use package-owned CreateGlobalAffiliateIdentity with typed input and immutable result. Host retains display/purpose/marker/cookie transport and retry policy. Credential usage is delegated to TouchActivityCredential under explicit global context after marked-profile validation. Removed direct affiliate creation and credential last-used mutation from service. Existing guest claim and race tests remain relevant.
- Pin synchronized to Commerce candidate `4a06f43930ef82b5ef38a1fad53cac72e3594bd0` (previous `6b3fa6c8449ddd85777cf25f608c59c39006f6ec`). This is a usable contract for integration testing, not the final accepted revision. Full test gates still pending; PR remains draft.

## Wave 6 batch 3 — bounded daily analytics

- W6-I5 partial: replaced per-day query loop in ShareMetricReader with one PostgreSQL timezone-aware grouped aggregate over the same host-authorized affiliate IDs and UTC reporting bounds; zero-fill days in memory. Verified touched_at is timestampTz in upstream owning migration. No fallback or schema change.
- Structural count improvement: for a 91-day nonempty scope, daily series executes one grouped query instead of up to 91 indexed count queries. Added executable query-count regression and DST/zero-day parity cases. Actual PostgreSQL execution and measurements still pending CI.

## Wave 6 batch 4 — link reuse cutover

- W6-I3 partial: the existing host eligibility, token issuance and locked destination/origin lookup are retained. Subject refresh now delegates to Commerce UpdateTrackingLink with a typed TrackingLinkSubjectData; direct model fill/save/touch and host managed redirect synchronization removed. Existing missing-managed-row direct redirect behavior remains deliberate and tested, not a compatibility writer.
- Candidate pin updated to `5b5339410086c6cf9afe7e46b09470f493bd3bdb`. Existing Wp3ShortLinkTest covers destination synchronization without duplicate rows; upstream added its own typed refresh regression. Full integration CI pending.

- W7-I1 (partial): reward source reader gives confirmed signals precedence and requires exact affiliate/conversion identity. Correction sweep now joins live award keys to SHA-256 conversion digests using PostgreSQL, matches affiliate identity, deduplicates per key before limiting, and avoids loading every live award key in PHP. Single-key lookup uses the same identity condition. Added fraud precedence and mismatch regression. Upstream pin updated; CI pending.

- W6-I6 (partial): lifecycle restore verifies a shared account/affiliate database connection, locks the account and existing affiliate, wraps restore in one transaction, and rejects mismatched child owner tuples or unrelated link/attribution references. Historic persistence adapter now checks save results. Adapter cutover to canonical owning actions remains open. W6-I3: outbound click increment now delegates to existing TrackingLinkAdministration. Synchronized Commerce outcome/fraud veto candidate. Runtime verification pending.

- W6-I6: reuse the already locked affiliate for child snapshot validation rather than reloading it for every child. The account-restore fixture explicitly persists the expected child owner tuples, matching the production invariant. No production backfill or compatibility path introduced.

- W6-I6 partial: account cleanup now locks and revalidates the exact owned marked profile before financial classification, delegates zero-money conversion deletion, activity credential revocation and tracking disarm to owning Commerce actions, and removes duplicate host disarm/revocation methods. Guest disarm retains existing expiry policy and processes IDs in sorted order. Remaining raw deletion and snapshot persistence are still open. Pin updated to 189deea93d366f00f5b9694d9a5bc52d82b5cab6; CI pending.

- W6-I6/W7-I2 partial: all remaining account-cleanup package model deletes now delegate to DeleteAttributions, TrackingLinkAdministration and AffiliateRemoval. Retained conversion attribution/touchpoint links also protect their linked redirect rows, preventing orphaned financial source references. Fully disposable profiles use existing package removal guards; retained financial profiles are disarmed without deleting settlement rows. Removed pure tracked-link detachment adapter and binding, and nine obsolete service-level write exemptions. The package removal path can refuse deletion where existing guards detect additional history; runtime account lifecycle tests must validate the change. Pin updated to 349562463efd2a527b8750e022a880b38cbc2f4c. Canonical snapshot restore and broader mechanical enforcement still open.

- W6-I6 partial: removed the host raw snapshot persistence adapter, its shared contract and provider binding. Restoration now invokes typed Commerce Identity/Attribution/Conversions history actions; host retains account authorization, marker and snapshot shape policy and a single shared account transaction. Commerce now owns disabled/expired restoration, foreign collision and reference checks, and nonfinancial-only conversion replay. Paid timestamp is included in financial preservation even if a row's status is inconsistent. Pin updated to 5349d3fa1ee1edb57fff3cdcd7a1f41f62d7cb14. Snapshot capture reads and complete regressions remain open; no test execution claimed.

- W7-I1 partial: wired the typed post-commit Commerce fraud event to the existing reward recheck job. Host validates exact SHA-256 key, canonical share outcome, frozen receipt, attribution and affiliate reference before explicit system enumeration; the job rereads current facts/correction evidence so an out-of-order dismissed signal is not treated as confirmed. Existing fulfilled-award recovery remains with the recovery-aware scheduled sweep, not a second ledger writer. Regression verifies mismatched receipt/dismissed review refusal and confirmed review dispatch. Candidate pin 00e88077778a5305cc8df573be6282a391520089; CI pending.

- W6-I5 partial: member summary, daily link performance, link outcome breakdown and distinct link browsers now use grouped PostgreSQL counts/UNION rather than hydrating every touchpoint, conversion and attribution. Existing per-owner and claimed-profile builders, current-valid status filters and reporting bounds are unchanged. Daily series still zero-fills in host, and existing API test now checks exact visit/outcome totals. Provider breakdown, link listing, admin aggregation and generic package query contract cutover remain open; no executed benchmark or test claim.

- W6-I6 partial: snapshot capture delegates child history reads to Commerce's owning Attribution and Conversions queries; host retains exact marked member policy. Snapshot now selects the marked row in PostgreSQL, locks account then profile on the shared connection, and avoids hydrating unrelated commercial profiles. Regression extends UserRestoreTest to assert exact valid snapshot rows and exclude malformed foreign-owned attribution, touchpoint and conversion rows even with affiliate owner scoping disabled; existing restore coverage remains. Removed narrative comments in changed lifecycle action. Pin 138291c157679c7d130462bd5291c51137ab0822; CI pending. No runtime verification or final acceptance claim.

- Pin updated to Commerce 0354ac189b6531ac3d951130ad50d7fe16330d21 after the upstream PHPStan and style remediation. Exact-head CI required; no acceptance claimed.

- W6-I5 partial: provider breakdown for user and link now combines the existing authorized report builders into a PostgreSQL UNION ALL with conditional counts and per-provider distinct browser aggregation. No fact-model hydration; one aggregate statement, existing host labels/outcome and measurement policy retained. Supported-provider ties retain existing priority; unknown-provider ties are deterministic alphabetical rather than implicit database row order. API regression checks exact provider totals. No executed benchmark or CI claim. Prerequisites #100/#19 and #102/#21 still unmerged.

- W6-I5 partial: link-list and single-link summary use grouped counts and latest timestamps instead of hydrating outbound, visit and conversion facts. Outcome filtering retains the grouped type keys; measurement suppression remains intact. No unverified runtime or query-budget claim. Link pagination and broader admin/cohort extraction remain open.

- W6-I4 partial: removed SQLite cohort date arithmetic and claimant UUID compatibility branch; PostgreSQL interval and UUID-to-text comparison are now unconditional. All cohort signup denominators and numerators exclude users created after the report's as-of instant, including the current partial week. Host cohort definition remains host-owned. Regression and runtime verification pending.

- Corrected upstream history reader name collision: snapshot now uses ReadOwnedConversionHistory; canonical pre-existing conversion protection reader restored upstream. Pin synchronized to 812397c76f8f05245efbb9a878174c08b43b8986; CI required.

- W6-I4/I5 partial: member reporting identity selection now delegates exact owned and active claimed-global ID reads to Commerce ReadAffiliateIdentitiesByMetadata, passing only host metadata and the authorized user; removed redundant host claim projection and primary profile hydration. Unsaved users yield an empty scope. Retained cohort-wide guestClaims until a separately authorized system query is implemented. Pin 4320dc101f53b59d6a5cf1006b2f76044da81cc2; exact-head CI pending.

- W6-I4 partial: cohort claim inclusion now consumes Commerce's explicit-global metadata-selected active claim ID subquery, replacing repeated host claim-state and profile predicates. Host retains correlated claimant-to-user UUID match and cohort policy. Added future-signup exclusion regression. Pin 89d2df41d4632fc846496f364ce92da1e76220d3; runtime and remaining primary/fraud fact ownership enforcement pending.

- W6-I5 partial: admin provider breakdown now runs one PostgreSQL aggregate over the existing marked profile set, rather than three channel discovery queries plus four counts and a browser union per channel. Retains exclusion of empty/null providers, invalid outcomes, and rows without activity. Unknown provider ties now deterministic alphabetical; supported provider priority preserved. Pending query-count and parity verification. Pin updated to Commerce 83b51cf992abce5ccaebef587084d88d5e8eabb9 (fixture/Pint fix).

- W6-I5 partial: removed arbitrary 500-recent-link ranking cap; database joins and grouped metrics now rank all eligible links before applying the requested result limit. Top-sharer/top-link distinct visitor counts batched by dimension rather than per displayed row; link ranking ties deterministic by recency then ID. Existing integration test extends parity and asserts three browser-union queries (global metric plus two grouped dimensions). Full runtime/large-fixture proof pending.

- Synchronized latest refactor e65a354e22ed867ded334a328116d03ddcace753 with a two-parent merge. #21 merged; retained its request-local link detail report/authorization reuse and PostgreSQL hard cut while preserving branch grouped analytics, API parity assertions and snapshot adapter removal. Pin 310290dbcb4da61e3c5d9ce12c63871823881b4b. #19 remains open. Exact merged-candidate CI pending.

- W6-I5: ShareMetricReader now uses owning Commerce activity/conversion metrics for every generic aggregate and fact freshness; host retains reporting window/labels/outcome policy/unattributed receipts/empty day filling. Member scope executes under persisted user context and global scope explicitly, with per-fact owner tuple enforcement and active claims. Admin grouped visitor counts delegate to the same owning query; removed duplicated browser SQL. Pin 8635e02e19b41d1b764ac1e06d44a0e2b9d4913a. Runtime and negative owner regression pending; admin provider/ranking aggregates still host-side.
