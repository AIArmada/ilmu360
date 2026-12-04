# Agent 05 — ShareTracking, Engagement and Community

Scope: [file inventory](05.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: Wave 1 findings recorded; independent reconciliation is scope-limited. Wave 1.5 full PostgreSQL baseline passed at `81707b4` (Quality 47158736365); final rollback regression pending fresh CI. Additional SQLite verification waived by owner. Wave 2 remains locked. See the verification ledger and ticket-specific blockers.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

### A05-001

**Prevent future decision timestamps bypassing community release delay** — Medium; specification READY, held until Wave 2. Evidence at `0b8c3c06b6390d72d0b9f8b4f5124cdf61ce94d6`.

`app/Features/Community/Actions/PublishCommunityReleaseAction.php` — `handle`; caller `app/Features/Community/EntryPoints/Console/PublishCommunityReleaseCommand.php` — `handle`.

Root cause: the publisher compares month-end + seven days exclusively with the optional caller-supplied decision timestamp. The console command accepts an arbitrary parseable --as-of, including future times. A privileged operator can thus accidentally publish current/recent incomplete aggregates before the real seven-day privacy gate, and the public reader immediately exposes the newest persisted release. Releases are immutable, so premature publication cannot be corrected through normal lifecycle. The existing regression proves the exact threshold relative to the injected time but does not prove the threshold relative to actual UTC now.

Implementation: capture real UTC now once in the publisher. Reject a supplied decision time later than real now before any evidence read/write; require both the effective decision time and actual clock to satisfy the delay. Preserve historical as-of values, actor authorization, dual thresholds, idempotent month uniqueness and immutable releases. Update CLI help/error handling to state that future --as-of is invalid. Do not remove historical deterministic publishing support or change the public payload.

Regression: freeze the real application clock before a chosen month's seven-day threshold; pass a future as-of at/after the threshold and assert rejection, zero releases and no evidence-reader call. Exercise CLI future as-of with valid staff. Freeze real time at the threshold to prove exact valid boundary with sufficient evidence (or reaches insufficient-data guard). Restore the clock. Keep existing historical fixtures deterministic with an explicit frozen clock where needed. No tests run during Wave 1.

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### Wave 1 checkpoint — Community

All 17 files in app/Features/Community inspected at `0b8c3c06b6390d72d0b9f8b4f5124cdf61ce94d6`. Read publish/immutability actions, role policy, command and HTTP paths, public reader/cache, model, Filament pages/resources, manifest and provider. Examined existing CommunityReleaseTest and CommunityReleaseDelayTest assertions. A05-001 confirmed. Cross-boundary generic admin writer permissions, evidence aggregation, release schema and role revocation/transaction interactions remain open. No runtime tests run.
### A05-002 — Check Eloquent persistence outcomes across ShareTracking and Engagement writers

**Medium · Persistence integrity · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/ShareTracking/Actions/MemberProfiles/EnsureMemberAffiliateProfileAction.php::refreshMarkedMemberSnapshot, createCanonicalAffiliateForOwner`, `CreateLandingAttributionAction.php`, `TouchPassiveNavigationAttributionAction.php`, `app/Features/ShareTracking/Services/AffiliatesShareTrackingService.php::revokeGuestCredentials, createOrReuseAffiliateLinkInTransaction, deleteUserTracking`, and `app/Features/Engagement/Actions/ManageEngagementAccountLifecycleAction.php::detach` discard Eloquent `save()` / `delete()` return values. A vetoed save in `revokeGuestCredentials()` silently leaves an active guest credential during account deletion; vetoed saves in profile/link/attribution writers report success without persisting state.
- Implementation. Assert `save()` and `delete()` return `true` across these writers, throwing a `RuntimeException` inside the owning transaction to roll back cleanly on veto.
- Regression. Add model-veto tests for `EnsureMemberAffiliateProfileAction`, `AffiliatesShareTrackingService::revokeGuestCredentials` and `deleteUserTracking`, and `ManageEngagementAccountLifecycleAction::detach`. Source-confirmed. Runtime verification pending.

### Wave 1.5 source reconciliation

Re-reviewed 2 reopened inventory entries at `7a76c5576e9688bcb4a67e1ffd1fbec4cdd270e8` with exact baseline blob matches. Updated TSV records specific evidence. Runtime verification pending; no Wave 2 ticket claimed.
