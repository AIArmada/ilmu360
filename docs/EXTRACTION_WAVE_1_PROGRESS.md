# Membership extraction consumer checkpoint

Candidate upstream: Commerce PR 89, `4a7a04fafdbfbebade4f2a5ba4347aa83b1ff491`.
Target: Ilmu360 refactor.

- Replaced invitation writers with package actions and configured audited invitation model.
- Registered host email channel, using encrypted queued private delivery.
- Removed duplicate submit guards, mapped typed conflicts to existing application outcomes.
- Delegated owner bootstrap and transfer; explicit permission remains host-owned.
- Removed unrestricted bulk member-detach seam; package subject deletion handles roles and pivots.
- Tightened feature manifest, updated direct integration tests.
- Map invalid acceptance using the typed InvalidInvitationException, not exception-message matching.
- Pin the candidate containing the separate-connection PostgreSQL membership races and ownership rollback regressions. Runtime verification remains pending.

- Explicit PHPStan fixture proves local invitation and foreign application writes are prohibited. Approval and rejection wrappers no longer have write authorization.
- Retain the existing narrowly authorized evidence-discard and account snapshot/restore seams; these are host lifecycle operations, not ordinary application or invitation writers.
- Account restore retains the previous owner role only if no replacement owner or changed live membership exists. Conflicts abort the restore transaction before scoped role replay; ordinary account deletion behavior is unchanged.
- Recovery is revoke/reissue; the upstream regression exercises a committed invitation with failed delivery and a fresh replacement token.

- Added regression coverage for rejecting stale invitations when the recipient already holds membership; existing role remains unchanged.

Pending: full CI on candidate, exact caller inventory, concurrency test execution, candidate migration rebuild verification. Do not merge before green upstream and consumer checks.
