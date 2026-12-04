# Agent 04 — Registration, Rewards and Referrals

Scope: [file inventory](04.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: Wave 1 findings recorded; independent reconciliation is scope-limited. Wave 1.5 full PostgreSQL baseline passed at `81707b4` (Quality 47158736365); final rollback regression pending fresh CI. Additional SQLite verification waived by owner. Wave 2 remains locked. See the verification ledger and ticket-specific blockers.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### A04-001 — Validate referral revocation IDs before SQL

Severity: Medium. State: READY (held for Wave 2).
Evidence: `app/Features/Referrals/EntryPoints/Livewire/Pages/ReferralMemberIndex.php::revokeInvite` accepts an arbitrary client-controlled string, then supplies it directly to `whereKey` on the referral UUID key. Other host entry points explicitly validate UUIDs; malformed strings can cause a PostgreSQL invalid UUID error instead of a controlled rejection. Ownership predicates are present and must remain.
Implementation: reject malformed identifiers before any referral lookup, using the established host UUID/404 convention. Preserve current user, referrer morph/type and ID predicates and the pending-status/package revoke contract. Do not weaken the package race checks.
Regression: extend `tests/Feature/Referrals/Host/ReferralMemberSurfaceTest.php` with malformed ID, valid nonexistent ID, another referrer's ID and valid owned pending ID; assert controlled errors, no state mutation or SQL lookup for malformed input, and normal successful revoke.

### A04-002 — Bound member referral history retrieval

Severity: Medium (performance). State: READY (held for Wave 2).
Evidence: `ReferralMemberIndex::myInvites` loads every historical invitation with program relation via `get()`, and `resources/views/livewire/pages/dashboard/referral-member-index.blade.php` renders each, including decrypted contact display. Program caps are optional and history spans programs, so render/query/memory costs grow with historical rows. Existing stable ordering is created_at DESC, id DESC.
Implementation: implement bounded Livewire pagination with a dedicated page name and stable deterministic ordering, keep exact referrer ownership filter, eager-load only required program data, render pagination controls and ensure refresh after create/revoke preserves valid page state. Do not truncate history silently. Select page size according to the app's existing dashboard conventions. Assess compound index based on actual package schema before proposing an index; do not modify Commerce as part of this ticket.
Regression: seed more rows than a page across programs and referrers, verify page boundaries and ordering including equal timestamps, no foreign invitations, bounded row retrieval/queries, and normal create/revoke functionality.

### Checkpoint — Referrals

All 13 feature source/manifest files inspected at the current source baseline. Eight local interface, orchestration, job and registration/schema files marked REVIEWED; five action and entry-point files remain IN_PROGRESS pending package contract, reward source and owner-context checks. Also inspected the member view, route references and both host member/landing tests. Two source-level findings documented; no production changes or tests executed.

### A04-003 — Roll back registration deletion when a dependent delete is vetoed

**Medium · Transaction integrity · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Registration/Actions/DeleteEventRegistrationsAction.php:68` returns child delete results from two `eachById` callbacks. Laravel's `BuildsQueries::eachById` stops the iteration on false, and the outer cleanup ignores that result. Participant and residual check-in deletes also ignore vetoes. The parent delete can continue. The pinned Commerce `DeleteRegistrationDependents` also ignores individual delete returns, so the package's subsequent cleanup does not guarantee the remaining child is removed.
- Implementation. Require success for every selected participant, answer, attendance and residual check-in deletion. Throw from the callback on a veto so the outer transaction rolls back. Preserve the existing per-model hooks, batched primary-key iteration, descendant-first ordering, model resolution and event/participant scope.
- Regression. Extend `tests/Feature/RegistrationDeletingCascadeTest.php` with a veto after an earlier successful dependent deletion. Assert the root, participant, answer and attendance rows are restored and unrelated data is untouched. Retain the large-batch and cross-event regressions. Coordinate with the earlier keyset iteration remediation. Runtime verification pending.

### A04-004 — Require persisted checkout metadata before returning success

**Medium · Checkout correctness · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Registration/Actions/PrepareAdmissionCheckoutAction.php:305` returns the prepared session even when the save that records billing, gateway, actor, agreement and share provenance is vetoed. `app/Features/Registration/Actions/RecordFreeCheckoutMetadataAction.php::recordCheckoutMetadata` similarly ignores per-registration save failure inside its own transaction. This permits false success, incomplete agreement evidence and incomplete retry/attribution metadata.
- Implementation. Throw on a false metadata save within each existing transaction. In the `Checkout::submit` direct-free branch, `RegisterFreeAdmissionAction::registerFree` commits before the separate metadata call. Move the required agreement write into the same admission transaction through an owning Action, while keeping non-checkout registration paths and replay semantics intact. Preserve named cart isolation, owner context, existing payment authorization, nested participant metadata and idempotency.
- Regression. Extend `tests/Feature/EventCheckoutTest.php` with controlled save vetoes on paid session metadata and on a later registration in a free batch. Verify no success response and no committed partial checkout/agreement data. Retain successful metadata, idempotency and attribution tests. Coordinate the cart/cache transaction check noted in the Wave 1 checkpoint. Runtime verification pending.

### A04-005 — Match the actual participation agreement in CSV filters

**Medium · Registration export correctness · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Registration/EntryPoints/Http/RegistrationExportController.php::applyFilters` looks for a quoted `accepted_at` substring anywhere in participant metadata. Checkout writes the authoritative participant value at `event_checkout.agreement.accepted_at`. The current filter can classify unrelated or null acceptance keys as proof of a completed agreement.
- Implementation. Filter the canonical JSON field with a non-null, nonempty acceptance timestamp predicate. Use the same predicate for `accepted` and its negation on the relationship for `missing`. Preserve event authorization, per-participant matching, keyset export and all unrelated filters.
- Regression. Extend `tests/Feature/Api/RegistrationExportTest.php` with a valid agreement, unrelated acceptance metadata, and explicit null and missing agreement fields. Verify both filter results on SQLite and PostgreSQL. Runtime verification pending.

### A04-006 — Keep participant search terms out of the export audit URL

**Medium · Privacy · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `RegistrationExportController::applyFilters` accepts participant search terms, including identifiers that are hashed for protected identity matching. The same controller passes `Request::fullUrl()` to `app/Features/Registration/Actions/RecordRegistrationExportAuditAction.php::handle`, and `EloquentAuditRecorder::record` persists it verbatim. Searching for contact or identity data can therefore persist the raw input in the audit record.
- Implementation. Record the export route and event identity without raw query values. If export filter metadata is needed for accountability, persist only approved categorical values and boolean presence flags for sensitive fields. Preserve actor, event, timestamp, export count, request correlation and avoidance of logging raw terms elsewhere on this path.
- Regression. Use synthetic protected search input, assert the export still filters correctly and the resulting audit record contains no raw term or query string. Preserve the authorized export audit fields and existing rejection tests. Runtime verification pending.

### A04-007 — Page user registration history directly in SQL

**Medium · Read performance · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Registration/EntryPoints/Http/UserRegistrationController.php::index` obtains every registration ID via `AccountEventFacts::registrationIds` and `DatabaseRegistrationLookup::registrationIdsForAccount`, then uses the complete array in `whereKey` before paginating. Request work and SQL bind cardinality grow with the entire account history. Sorting also lacks a primary-key tie-breaker for equal creation timestamps.
- Implementation. Perform owner ID and morph predicates on the paginated registration query in the owning feature. Preserve active-status filtering and restricted event, institution and venue reads. Order rows by creation date and ID, and retain the current API envelope and page bounds. Keep full-ID contract callers only where the full set is valid and required.
- Regression. Extend `tests/Feature/Api/UserRegistrationsTest.php` with multiple pages, same-time records, another owner and morph, and enough history to detect an unbounded ID prefetch. Assert output shape and deterministic pagination. Runtime verification pending.

### A04-008 — Reauthorize organizer refunds on submit, validate UUIDs, and redact internal exceptions

**High · Authorization and error handling · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Registration/EntryPoints/Livewire/Pages/Dashboard/Events/Refunds.php::submit` only checks `can('manageAdmissions', $event)` in `mount()`, not inside `submit()`, allowing a revoked or stale-session Livewire request to invoke `$refunds->process(..., organizerOverride: true)` without re-authorizing. Neither `selectRegistration()` nor `submit()` validates `Str::isUuid(...)` before passing `$registrationId` to PostgreSQL `whereKey(...)`. Additionally, `submit()` does not guard against `$this->processing` re-entry and surfaces raw `$exception->getMessage()` in `catch (Throwable)`, potentially leaking internal SQL or payment-provider details.
- Implementation. Add `if ($this->processing) { return; }`, re-verify `$actor->can('manageAdmissions', $event)` and `refundsEnabled()` inside `submit()`, validate `uuid` on `selectedRegistrationId` and guard `selectRegistration()` with `Str::isUuid()`, and show a generic user-safe error message on unexpected `Throwable` (keeping controlled domain messages only for explicit `InvalidArgumentException`).
- Regression. Cover revoked `manageAdmissions` between mount and submit (403, no refund), malformed non-UUID registration IDs, and unexpected exception sanitization. Source-confirmed. Runtime verification pending.

### A04-009 — Validate UUIDs and eliminate N+1 ticket queries in OfflineAdmissions

**Medium · Validation and read performance · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Registration/EntryPoints/Livewire/Pages/Dashboard/Events/OfflineAdmissions.php::ticketForEvent` and `confirmPendingAdmission` query PostgreSQL UUID keys (`TicketType::find($ticketId)` and `Order::findOrFail($this->confirmingOrderId)`) without `Str::isUuid(...)` checks; `$confirmingOrderId` is an unlocked public Livewire property. `IssueOfflineAdmissionAction::issue` and `resolveParticipantUser` similarly omit `Str::isUuid` guards on `$eventId`, `$ticketTypeId`, `$actorId`, and `participant_id`. In `OfflineAdmissions::ticketOptions()`, looping over `$event->occurrences()->get()` and `$event->sessions()->get()` issues an N+1 `ticketTypes()->with('ticketable')->get()` query per occurrence and session.
- Implementation. Guard `ticketForEvent`, `confirmPendingAdmission`, `IssueOfflineAdmissionAction::issue`, and `resolveParticipantUser` with `Str::isUuid(...)` and mark `$confirmingOrderId` appropriately or re-validate order ownership. Eager-load `ticketTypes.ticketable` on occurrences and sessions (or batch-load via `TicketType::query()`) in `ticketOptions()`.
- Regression. Cover malformed UUIDs on `updatedTicketId`, `confirmPendingAdmission`, and `IssueOfflineAdmissionAction::issue`, plus a query-count regression for `ticketOptions()` with multiple occurrences and sessions. Source-confirmed. Runtime verification pending.

### A04-010 — Validate Livewire URL/action UUIDs and bound bulk attendance updates in Participants

**Medium · Input validation and resource limits · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Registration/EntryPoints/Livewire/Pages/Dashboard/Events/Participants.php` exposes `#[Url]` properties `$occurrenceId` and `$sessionId` and passes them directly to PostgreSQL `whereKey(...)` in `occurrenceBelongsToEvent()`, `selectedOccurrenceId()`, `selectedSessionId()`, and `normalizeScopeSelection()` without `Str::isUuid(...)`. `participantForAction()` also queries `whereKey($participantId)` without `Str::isUuid(...)`. Furthermore, `markSelectedAttendance()` accepts an unbounded `$selectedParticipantIds` array and runs per-participant queries and mutations inside one transaction.
- Implementation. Guard all UUID lookups (`$occurrenceId`, `$sessionId`, `$participantId`) with `Str::isUuid(...)` before querying PostgreSQL. Deduplicate and cap `$selectedParticipantIds` (e.g. max 100 per bulk action) with validation feedback.
- Regression. Visit `Participants` with malformed `?scope=occurrence&occurrence=invalid` and `?scope=session&session=invalid`, invoke actions with malformed participant IDs, and verify bulk-selection bounds. Source-confirmed. Runtime verification pending.

### A04-011 — Validate ticket/registration UUIDs and recheck event registration availability on Checkout submit

**Medium · Validation and booking integrity · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Registration/EntryPoints/Livewire/Pages/Checkout.php::mount`, `resolveTicketForSubmit`, and `registrationScope` call `TicketType::query()->find(...)` without checking `Str::isUuid(...)`, causing PostgreSQL 22P02 errors on malformed `?ticket=` parameters. In `submit()`, `$event->isRegistrationAvailable()` is not re-checked on the fresh event state, allowing submissions after registration closes or an event is cancelled/unpublished between mount and submit. Additionally, `RegisterFreeAdmissionAction::hasActiveForUser`, `registerFree`, and `DatabaseRegistrationLookup::hasEarlierRegistrationActivity` / `hasEarlierCheckInActivity` omit `Str::isUuid(...)` checks before PostgreSQL UUID predicates.
- Implementation. Guard ticket ID lookups in `Checkout` and UUID parameters in `RegisterFreeAdmissionAction` and `DatabaseRegistrationLookup` with `Str::isUuid(...)`. Reload and verify `$event->isRegistrationAvailable()` inside `Checkout::submit()` before creating free registrations or checkout sessions.
- Regression. Cover malformed `?ticket=not-a-uuid` (404), closing/cancelling an event between mount and submit (rejected without creating registrations/orders), and malformed UUIDs on `RegisterFreeAdmissionAction` and `DatabaseRegistrationLookup`. Source-confirmed. Runtime verification pending.
