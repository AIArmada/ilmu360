# Agent 07 — Places, Organizations and DonationChannels

Scope: [file inventory](07.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: Wave 1 findings recorded; independent reconciliation is scope-limited. Wave 1.5 full PostgreSQL baseline passed at `81707b4` (Quality 47158736365); final rollback regression pending fresh CI. Additional SQLite verification waived by owner. Wave 2 remains locked. See the verification ledger and ticket-specific blockers.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### A07-001 — Serialize canonical organization status without casting its enum

**Medium · Member directory correctness · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Organizations/Extensions/OrganizationMemberSubjectReader.php::forIds` casts `getAttribute('status')` to string. The pinned Commerce Organization model casts that attribute to `OrganizationStatus`, an enum. The registered reader is selected by `app/Features/Membership/Queries/MemberDirectorySummary.php::subjects` for organization memberships. PHP cannot cast the enum directly to string. The same feature's `OrganizationAccessService::summary` correctly reads the enum value.
- Implementation. Read the current Commerce status backing value directly and maintain the typed scalar result. Preserve member-scoped identifiers and the supported sort options.
- Regression. Exercise the application membership directory with persisted active and non-active organization memberships. Assert the status backing strings, sort order and account scope. Use the existing organization seams suite. Runtime verification pending.

### A07-002 — Reject vetoed organization address mutations atomically

**Medium · Address integrity · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Organizations/Actions/SaveOrganizationAddressAction.php::save` discards both delete results in the clear path and discards the address save in the edit path. It can demote existing primary attachments and proceed after an unpersisted new address or a failed attachment creation. A veto can leave missing address links, clear role-based areas while their old region is still stored, or report that an unsaved mutation succeeded.
- Implementation. Verify each address and attachment mutation before the next dependent operation. Throw on a veto to roll back the existing organization-row-locked transaction. Apply area sync only after a persisted change and retain canonical country/state/city validation and donation-channel checks. Check the Addressing attachment ownership contract before deleting an underlying address.
- Regression. Exercise vetoed clear, edited address save and attachment create with prior address/role assignments intact. Assert successful create/edit/clear behavior and foreign organization isolation. Coordinate the address ownership check with Organization profile readers and the historical geography validation fix. Runtime verification pending.

### A07-003 — Check Eloquent persistence outcomes across DonationChannels and Places writers

**Medium · Persistence integrity · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/DonationChannels/Actions/SaveDonationChannelAction.php::saveLocked`, `SaveDonationBankAction.php::handle`, `DeleteDonationBankAction.php::deleteLocked`, `SyncInstitutionDonationChannelsAction.php`, `TransitionDonationBankStatusAction.php`, `TransitionDonationChannelStatusAction.php`, and `app/Features/Places/Actions/Venues/ChangeVenueStatusAction.php` discard Eloquent `save()` / `delete()` return values. In `SaveDonationChannelAction`, a vetoed `$donationChannel->save()` still proceeds to status transition and QR media upload/clear.
- Implementation. Require `true` from every `save()` and `delete()` call across these actions, throwing a `RuntimeException` inside the transaction so status transitions, media changes, and caller responses roll back cleanly on veto.
- Regression. Add model-veto regression tests for `SaveDonationChannelAction` (verifying no QR media or status side effects on save veto), `DeleteDonationBankAction`, `TransitionDonationChannelStatusAction`, and `ChangeVenueStatusAction`. Source-confirmed. Runtime verification pending.

### A07-004 — Lock organizationId and validate UUIDs before PostgreSQL queries in Organization Workspace

**Medium · Livewire state integrity and SQL safety · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Organizations/EntryPoints/Livewire/Pages/Workspace.php` declares `public string $organizationId = ''` without `#[Locked]`, and `selectedOrganization()` / `memberOrFail()` pass `$this->organizationId` and `$memberId` directly to PostgreSQL `whereKey(...)` without `Str::isUuid(...)`. Malformed non-UUID strings in tampered Livewire payloads trigger PostgreSQL 22P02 errors instead of 404.
- Implementation. Add `#[Locked]` to `$organizationId` and guard `selectedOrganization()` and `memberOrFail()` with `Str::isUuid(...)` before querying PostgreSQL, aborting 404 on invalid UUIDs.
- Regression. Cover malformed non-UUID `$memberId` and tampered `$organizationId` in `Workspace` Livewire actions, asserting 404/rejection without SQL errors. Source-confirmed. Runtime verification pending.
