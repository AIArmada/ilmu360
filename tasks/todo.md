# Typesense public discovery

Based on refactor at 67fe365df and the Wave 5 plan in PR #30.

## Implementation and review

- [x] Define versioned collections and public document revisions for events, institutions, persons, references and venues. Exclude private schedules, involvements, facilities and ineligible related records.
- [x] Capture direct, indirect and bulk writes in the PostgreSQL transaction. Deduplicate pending work and recompute current documents in batches. Fence worker completion, retry failures and support replay.
- [x] Build a new collection, replay pending changes, verify counts and swap the alias. Serialize publication and rollback per surface. Keep rollback unavailable to readers until a fresh rebuild.
- [x] Route only supported requests through cached readiness and the shared circuit breaker. Validate candidates against PostgreSQL, preserve legitimate empty results and restart on PostgreSQL when an exact result cannot be verified within the candidate budget.
- [x] Check the search-only credential, alias readiness and live import on all five surfaces with isolated PostgreSQL 19, Redis and Typesense 30.2. Verify that the search key cannot write.
- [x] Review SQL counts, timeout fallback, stale deletion, revocation and same-session publication. Add coverage for gated request options and batch serialization.
- [ ] Reconcile the full suite and GitHub Quality on the final revision.

## Operational limits

External SQL writers need the discovery capture session setting. Rebuild after enabling capture and before allowing remote reads. Keep production disabled pending representative capacity and compounded outage tests. Broad queries above the candidate budget restart on PostgreSQL to preserve exact totals.

---

# Discard commerce pin, track commerce main HEAD

Decision (prior session): delete `.github/commerce-revision`; CI resolves
`AIArmada/commerce` `main` HEAD via `git ls-remote` and uses that SHA for
checkout and cache keys. Cost accepted: same ilmu360 commit can pass/fail as
commerce main moves; commerce package-metadata changes surface as
`composer update --lock` diffs requiring a lock refresh in ilmu360.

## Plan

- [x] `scripts/verify-commerce-source.sh`: require clean standalone commerce
      checkout on `main` at `COMMERCE_REVISION` env (CI-resolved) or
      `ls-remote origin refs/heads/main` (local/deploy). Preserve failure
      messages used by tests.
- [x] `.github/scripts/test-commerce-deployment.sh`: fixture with bare
      `main` origin; mismatch/invalid via env; dirty/missing cases unchanged.
- [x] `.github/actions/setup-php-composer/action.yml`: resolve main SHA
      once (step output + `GITHUB_ENV`), cache keys `commerce-source-v2-<sha>`,
      vendor/composer keys include SHA, fetch SHA and `checkout -B main`,
      verify via script.
- [x] `.github/workflows/quality.yml`: drop `commerce_revision` filter/output
      and all pin path filters; changes-job probes use resolved SHA keys;
      rector/phpstan keys drop pin hash; commerce-contracts job resolves and
      verifies main; extraction inventory takes explicit base+current with
      legacy-pin fallback for pre-deletion bases; profile/route-contract cmp
      pin lines and commerce_revision gates removed; lock-proof switch removed.
- [x] `.github/workflows/discovery-benchmarks.yml`: pin equality replaced by
      verify script; baseline diff list drops pin; step renamed; resolve-main
      step added so the pre-setup benchmark contract test has the SHA via env.
- [x] Scripts: `benchmark-extraction-lifecycle.py` (drop pin check,
      historical pair constants stay), `inventory-discovery-writers.py`
      (drop pin check), `summarize-discovery-benchmark.py` (expectation from
      `COMMERCE_REVISION` env, else sibling commerce HEAD),
      `test-benchmark-public-discovery.py` (resolved revision),
      `verify-discovery-benchmark.py` (error wording).
- [x] `scripts/deploy.sh`: message wording only.
- [x] Delete `.github/commerce-revision`; update prescriptive docs
      (mobile API ref, signals adoption gate). Historical ledgers untouched.
- [x] Verify: shell syntax + deployment test, benchmark test suite (79 tests,
      both sibling-fallback and env paths), inventory script against local
      commerce, YAML parse (no actionlint locally), grep pin refs in CI/code,
      site still 200, `composer update --lock` still no diff.

## Results

Implemented on `refactor` (uncommitted). Commerce now tracks `main` HEAD
resolved per CI job via `git ls-remote`; local deploy fails closed unless the
sibling commerce checkout is clean, on `main`, and at current `main` HEAD.
Known accepted cost: reproducibility is per-run, not per-ilmu360-commit;
commerce package-metadata changes surface as lock-proof diffs requiring a
lock refresh. First CI run after merge will be cold for commerce-source v2
and vendor caches keyed by the resolved SHA.
