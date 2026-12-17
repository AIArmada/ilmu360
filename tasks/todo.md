# Commerce Affiliates clean-cut integration — b6110a7

Upstream: AIArmada/commerce 39c401cf (current pin) → b6110a7ecb1e66addc16a7d5be074d78f420c247
(merged main, #144 Affiliates + #145 Affiliate Network). Old pin verified ancestor of target;
origin/main in commerce == target. Base: refactor @ 2ea3c74acee7673b8f96f9be86dcc7c958fb5c0e.

## Inventory verdicts (source-backed)

- 293 upstream files changed. All deletions/rename confined to affiliate-network,
  filament-affiliate-network and their tests. Ilmu360 requires no Network packages
  (asserted by CommercePackageConfigurationTest) and must not add them.
- Affiliates/FilamentAffiliates/CommerceSupport diffs are additive + hardening:
  program policy versions/acceptances, customer assignments (consent-gated), conversion
  lines + line pricing, budget commitments, conversion decisions, reconciliation,
  payout allocation evidence, posting identity/replay, classification evidence,
  qualification, catalog paging, model immutability guards.
- Breaking renames with ZERO Ilmu360 callsites (rg-verified): PromotableProviderInterface
  list()→manifest()+page(), CallbackPromotableProvider ctor, PromotableRegistry::all()→page(),
  CommissionCatalogReader::fallbackSubjects()→fallbackSubjectsPage(). Widened interfaces
  (CommissionRuleCalculation, CartConversionRecording, MerchantCatalog,
  ProgramMembershipReader) have no Ilmu360 implementers.
- Consumer-used APIs unchanged upstream: Identity, Fraud, Attribution core actions/queries,
  OutcomePosting/RecordAffiliateOutcome, AwardPosting/RecordAffiliateAward,
  RestoreNonfinancialConversionHistory, AffiliatesServiceProvider, events ticket
  record/reverse actions (origin event_ticket_checkout, not verified-service).
- Catalog HTTP envelope changed but affiliates.api.enabled defaults false and consumer
  never sets it; no consumer callsites.
- New Filament resources (policy versions, customer assignments, reconciliation,
  budget commitments) reuse existing affiliate.* abilities; registration gated by new
  config flags (missing in consumer config → off unless added).
- Contract gap (document, do not shim): no concrete AuthoritativeConversionSource ships
  in packages at target (Null default in Conversions provider). Reconciliation
  missing-sale detection is therefore inert host-side until a host binds an
  orders-backed source; overdue_processing sweep still runs via OwnerBatchRunner.
- Consumer schema: package migrations create the 7 new tables; consumer-owned
  signup_attributions unchanged. No consumer migration needed. No DB FKs upstream.

## Implementation

- [x] .github/commerce-revision → b6110a7ecb1e66addc16a7d5be074d78f420c247
- [x] Regenerate composer.lock via native `composer update --lock` against a disposable
      sibling Commerce worktree at target (composer.json dev-main constraints unchanged,
      no Network deps). Inspect lock diff = path references only.
- [x] config/affiliates.php: mirror full upstream commissions + customer_attribution blocks.
- [x] config/filament-affiliates.php: policy_versions/customer_assignments/reconciliation/
      budget_commitments = true (preserve deliberate falses).
- [x] Reconciliation: retain Null AuthoritativeConversionSource/ConversionClassificationReader
      (fail-closed Unknown); do NOT schedule affiliates:reconcile-conversions or bind an
      invented Orders source in this PR. Document as not-applicable capability gap.
- [x] quality.yml focused Commerce list: add AffiliatesCommercialIntegrityTest,
      CommercePackageConfigurationTest, Wp1FinanceSettlementTest,
      AffiliateRuntimeDataPurgerTest, RewardPayoutLifecycleTest (consumer-level proofs for
      ShareTracking/Registration/Events/Rewards actual paths; existing focused entries kept).
- [x] CommercePackageConfigurationTest: assert new canonical config keys/tables. The
      AFFILIATE_NETWORK_* env names are the package-owned canonical affiliates.merchant.*
      contract (upstream config lines 234-244), not downstream aliases: retain those
      canonical-key assertions and the negative affiliate-network-not-installed assertion.
      App-level scan confirms zero AFFILIATE_NETWORK_* consumption in app/config code.
- [x] New AffiliatesCommercialIntegrityTest (consumer paths, not package-test duplicates):
      fresh schema tables; ticket-checkout acceptance gating + policy stamp/terms via
      TicketAffiliateCommissionFixture path; customer-assignment consent + owner isolation;
      new Filament resource permission guards (unauthenticated).
- [ ] Commit, push, open draft PR against refactor with inventory/mapping/ledger.
- [ ] Iterate GitHub Actions (incl. --parallel Pest via CI shards/focused runner) to green.
- [ ] No-legacy scan in PR; cleanup disposable Commerce worktree (own artifact only).

Verification is GitHub Actions only (no local test/gate claims). Draft PRs skip the full
12-shard suite unless labelled run-tests; focused commerce-contract-tests + rector/pint/
phpstan/commerce-contracts run on draft.
