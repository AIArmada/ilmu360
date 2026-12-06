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
