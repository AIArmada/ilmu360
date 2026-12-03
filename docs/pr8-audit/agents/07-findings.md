# Agent 07 — Places, Organizations and DonationChannels

Scope: [file inventory](07.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: not yet signed off. Previous implemented fixes are in [REMEDIATIONS.md](../REMEDIATIONS.md); use [CHANGED_PATHS.tsv](../CHANGED_PATHS.tsv) and [COMMITS.tsv](../COMMITS.tsv) to trace evidence. No new finding is claimed here at initialization.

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
