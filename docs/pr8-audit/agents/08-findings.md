# Agent 08 — References, Inspirations and Prayer

Scope: [file inventory](08.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: Wave 1 findings recorded; independent reconciliation is scope-limited. Wave 1.5 full PostgreSQL baseline passed at `81707b4` (Quality 47158736365); final rollback regression pending fresh CI. Additional SQLite verification waived by owner. Wave 2 remains locked. See the verification ledger and ticket-specific blockers.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### A08-001 — Reject vetoed inspiration mutations before reporting success

Severity: Medium. State: READY (held for Wave 2).
Evidence: `SaveInspirationAction::handle` ignores the boolean result of `save()` and immediately invokes media clearing/replacement. A vetoed edit can therefore change media despite the record save being rejected, and a vetoed create can return an unpersisted model. `DeleteInspirationAction::handle` ignores the result of `delete()`, while the Filament edit header callback unconditionally returns true. `ToggleInspirationStatusAction::handleMany` ignores the result of `update()`. Existing tests exercise successful mutations and authorization but not model event vetoes.
Implementation: check actual mutation outcomes and raise a controlled exception on false before any dependent action or success notification. Preserve authorization, batching, deduplication and locking. Do not interpret a missing row as a successful toggle without evaluating existing semantics. Reuse the app's established veto-failure conventions; avoid adding legacy paths. Review database/media transaction handling separately as part of A08-002.
Regression: extend `tests/Feature/InspirationTest.php` with saving/updating/deleting event vetoes, assert persisted values and original media remain unchanged, a failed create does not report success, and normal create/edit/toggle/delete still works.

### A08-002 — Make inspiration record and media mutation failure-safe

Severity: Medium. State: READY (held for Wave 2).
Evidence: `SaveInspirationAction::handle` saves the record, may clear the current main media, then attempts file replacement. These operations have no action-level transaction/compensation. A failed replacement after record save or explicit clear can leave changed record data or lost original media. `EloquentMediaCollectionSync` has rollback cleanup for new files, but deleting old files can be irreversible; a database transaction alone is insufficient. Filament and generic API call the action through different paths.
Implementation: validate all input before persistence, ensure the canonical action owns consistent transaction and media replacement semantics for both entry points; stage or add and verify the replacement before irreversibly deleting existing media. Coordinate with Platform media owner to use existing rollback cleanup and safe deletion mechanisms. Preserve single-file semantics, explicit clear, no-op omission and file validation. Do not introduce a parallel media API. If the current shared helper cannot guarantee rollback of old file deletion, document the precise limitation and coordinate one canonical correction.
Regression: simulate exceptions during storage/replacement and cleanup; assert no partially committed record or irreversibly lost original media on failed mutation and no orphaned newly uploaded files; verify normal replacement and clear across action/API/Filament coverage.

### A08-003 — Bound public inspiration locale cache cardinality

Severity: Medium (availability/performance). State: READY (held for Wave 2).
Evidence: `RandomInspirationController::normalizedLocale` accepts any nonempty string, and `DatabaseInspirationReader::random` incorporates that raw value into the discovery cache key and database query. `ManagedDiscoveryCache::remember` also creates a per-key fill lock. Unsupported locale requests can force arbitrarily many cache entries/DB misses, while the writer only allows configured locales. Config currently declares seven supported locales.
Implementation: validate/normalize the requested locale against the canonical supported-locale configuration before building a cache key or executing the query, including direct reader calls. Explicit invalid locale should produce a controlled validation response or no result consistent with the public API contract; never silently serve content in a different requested locale. Keep default application locale behavior, active rehydration constraints and bounded cache keys. Align the writer and reader with the same supported locale source where appropriate.
Regression: exercise all supported locales, omitted locale, malformed and oversized inputs and many distinct unsupported values; assert unsupported locales create no per-value cache fill/query and return a controlled response without exposing other locales. Verify valid locale random selection and inactive exclusion.

### Checkpoint — Inspirations

Inspected all 25 feature source/manifest files, config/app.php supported locales, shared discovery cache, media collection sync and existing InspirationTest coverage. Thirteen local files marked REVIEWED; twelve remain IN_PROGRESS for mutation, visibility, shared media/renderer and admin resource boundary verification. Three findings documented. No production changes or tests executed.

### A08-004 — Reuse the prayer-day cache lookup within one preview

**Medium · Read performance · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Prayer/Actions/BuildPrayerPreviewAction.php::handle` calls `ResolvePrayerAnchorAction::handle` for each prayer label, including labels sharing a reference. The zoned resolver calls `PrayerTimesCache::getMonthly` on each anchor, and `getMonthPayload` reconstructs immutable DTOs and timestamps for every date in the month on each call. The coordinate path also repeats daily cache lookups. Existing live-provider memos do not cover these fresh-cache reads. Work grows with the number of labels even on a fresh hit.
- Implementation. Resolve the relevant fresh/stale day rows once for the preview invocation and use them for all requested references. Add a grouped resolution path or a per-invocation memo passed through the existing resolver. Keep provider order, per-anchor missing values, stale semantics, canonical month settings, configured timezone conversions, refresh locking and hardcoded/Tarawih behavior. Avoid a cross-request static memo.
- Regression. Extend `tests/Unit/Prayer/BuildPrayerPreviewActionTest.php` with a cache-read budget on warm zoned/monthly and coordinate/daily previews. Verify clocks, metadata, stale/fallback behavior, and no cross-request reuse under worker execution. Runtime verification pending.

### A08-005 — Check Eloquent persistence outcomes in References mutation actions

**Medium · Persistence integrity · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/References/Actions/ChangeReferenceStatusAction.php::handle`, `ApplyReferenceContributionAction.php::handle`, and `DeleteReferenceAction.php::handle` discard the boolean return values of `$reference->forceFill($attributes)->save()`, `$reference->save()`, and `$reference->delete()`. A vetoed model event leaves the reference unchanged while callers proceed as if the status transition, contribution update, or deletion succeeded.
- Implementation. Assert `save()` and `delete()` return `true` in all three actions, throwing a `RuntimeException` on veto to roll back enclosing transactions cleanly.
- Regression. Add model-veto tests for `ChangeReferenceStatusAction`, `ApplyReferenceContributionAction`, and `DeleteReferenceAction`. Source-confirmed. Runtime verification pending.

### Wave 1.5 source reconciliation

Re-reviewed 14 reopened inventory entries at `7a76c5576e9688bcb4a67e1ffd1fbec4cdd270e8` with exact baseline blob matches. Updated TSV records specific evidence. Runtime verification pending; no Wave 2 ticket claimed.
