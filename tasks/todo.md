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
