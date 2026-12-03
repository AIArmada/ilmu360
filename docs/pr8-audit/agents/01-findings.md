# Agent 01 — Events mutations and domain

Scope: [file inventory](01.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: Wave 1 findings recorded; independent reconciliation is scope-limited. Wave 1.5 full PostgreSQL baseline passed at `81707b4` (Quality 47158736365); final rollback regression pending fresh CI. Additional SQLite verification waived by owner. Wave 2 remains locked. See the verification ledger and ticket-specific blockers.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### A01-001 — Restore event ownership through the correct account lifecycle scope

**High · Owner isolation and restoration · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Events/Actions/Account/CaptureEventAccountOwnershipAction.php::handle` selects the departing account's event-owner tuple under ambient owner scope. `bootstrap/app.php` applies explicit global context to web requests, and the canonical global scope restricts queries to both owner columns null when enabled. The same tuple can then be detached by `DetachEventAccountOwnershipAction`, which explicitly enters the user's owner context, without having been captured. `RestoreEventAccountOwnershipAction::handle` enters user scope while requiring both owner columns null. With global inclusion disabled, the restore query cannot see the ownerless rows even when the snapshot contains their IDs.
- Implementation. Use the configured event owner columns and an explicit account-specific owner context for capture and detachment. Restore through the canonical global-only query with exact captured IDs, both owner columns null and a row lock before reassignment. Preserve the initiating account lock, strict morph identity, deterministic order, no takeover of reassigned rows and existing event-submission retention semantics.
- Regression. Extend the account lifecycle tests with owner scoping enabled and include-global disabled. Exercise authenticated account deletion in global request context, restore from the snapshot, and verify another owner's rows and events assigned during the deleted interval are untouched. Preserve unscoped behavior. Runtime verification pending.

### A01-002 — Check Eloquent persistence outcomes across Events authoring, moderation, series, and escalation writers

**Medium · Persistence integrity · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. Multiple Events mutation actions discard the boolean return value of Eloquent `save()`, `update()`, and `delete()`: `app/Features/Events/Actions/Submission/ReviewOccurrenceSubmissionAction.php::approve, reject`; `app/Features/Events/Actions/Series/DeleteSeriesAction.php::handle` (deletes `event_series_items` and `event_series_rules` before calling unchecked `$series->delete()` and unconditionally returning `true`); `app/Features/Events/Actions/Series/SaveSeriesAction.php::handle` (runs outside `DB::transaction`, discards `$series->save()`, then runs `syncLanguages` and `syncMedia`); `app/Features/Events/Actions/Authoring/PersistEventAuthoringAction.php::handle`; `app/Features/Events/Persistence/EventStatusWriter.php::apply`; and `ApplyChangeAnnouncementMutationsAction`, `ApplyEventContributionAction`, `SyncEventOrganizerAction`, `SyncEventTermDomainMappingAction`, `SyncEventScheduleAction`, and `RecordPendingEventEscalationAction`. A vetoed model event leaves partial or stale state while callers proceed as if the write succeeded.
- Implementation. Assert every `save()`, `update()`, and `delete()` returns `true` (throwing a `RuntimeException` inside the owning transaction to force rollback on veto). Wrap `SaveSeriesAction::handle` in `DB::transaction()` with rollback-safe media cleanup (coordinate with A13-002). In `DeleteSeriesAction::handle`, roll back the transaction and return `false` (or throw) when `$series->delete()` returns `false`.
- Regression. Add model-veto tests for `DeleteSeriesAction` (asserting child items/rules remain intact on rollback), `SaveSeriesAction`, `EventStatusWriter`, `PersistEventAuthoringAction`, and `ReviewOccurrenceSubmissionAction`. Source-confirmed. Runtime verification pending.

### A01-003 — Chunk recipient hydration, enforce morph scope, and bound saved-search fan-out in EventNotificationService

**Medium · Read performance and morph isolation · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Events/Notifications/EventNotificationService.php` passes unbounded account ID arrays directly to `User::query()->whereKey(...)->get()` in `trackedUsers()`, `registeredUsers()`, `dispatchFollowedEntityNotifications()`, and `usersWithSubjectPermission()`, risking PostgreSQL bind limits and excessive memory hydration on popular events. `trackedUsers()` also loads all `savedBy()->with('bookmarker')->get()` and `goingBy()->with('responder')->get()` unbounded. `submissionRecipients()` queries `User::query()->find($submission->submitter_id)` without checking `submitter_type === (new User)->getMorphClass()` or `Str::isUuid(...)`. `notifySavedSearchMatches()` runs a full `EventSearchReader::search()` or `searchNearby()` and individual `User::find()` per candidate saved search on every publication.
- Implementation. Chunk all `whereKey(...)` user lookups in batches of 500 and stream bookmark/going responders by ID. Guard `submissionRecipients()` with morph-type equality and `Str::isUuid()`. Batch user hydration in `notifySavedSearchMatches()` and offload or bound per-search fan-out so publication does not run unbounded synchronous search queries.
- Regression. Cover >500 tracked users/followers, non-User or malformed `submitter_id` in `submissionRecipients()`, and bounded query count in `notifySavedSearchMatches()`. Source-confirmed. Runtime verification pending.

### A01-004 — Defer change-announcement notifications until outer commit and validate replacement chain UUIDs

**Medium · Transaction integrity and SQL safety · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Events/Actions/Changes/PublishEventChangeAnnouncementAction.php::publish` calls `$this->notifier->notify($announcementId)` immediately after its inner `DB::transaction()` returns rather than via `DB::afterCommit(...)` (unlike `SyncEventSearchIndexAction` on line 127). If `publish()` is invoked inside an outer transaction that subsequently rolls back, notifications are dispatched for a non-existent announcement. Additionally, `replacementChainContains()` passes `$nextId` to `whereKey($nextId)` without `Str::isUuid($nextId)`.
- Implementation. Schedule `$this->notifier->notify($announcementId)` via `DB::afterCommit(...)` inside the transaction, and guard `$nextId` with `Str::isUuid($nextId)` in `replacementChainContains()`.
- Regression. Invoke `PublishEventChangeAnnouncementAction::publish()` inside an outer transaction that throws and rolls back, asserting zero notifications are dispatched; verify normal commit still dispatches. Source-confirmed. Runtime verification pending.
