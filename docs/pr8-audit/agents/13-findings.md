# Agent 13 — Remaining application infrastructure

Scope: [file inventory](13.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: Wave 1 findings recorded; independent reconciliation is scope-limited. Wave 1.5 full PostgreSQL baseline passed at `81707b4` (Quality 47158736365); final rollback regression pending fresh CI. Additional SQLite verification waived by owner. Wave 2 remains locked. See the verification ledger and ticket-specific blockers.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

### A13-001

**Make signed media URL expiration and cache lifetime consistent** — Medium; READY for implementation. Source evidence at `188c4eceb5a7a9d6df4bbb73705820ae7f7a0517`.

`app/Platform/Media/MediaUrlGenerator.php` — `getUrl / resolveUrl`

Evidence: getUrl() clamps configured lifetime to at least one minute but resolveUrl() signs using the raw configured value. For a zero or negative configured lifetime the signed URL may already be expired or signing may fail. For a one-minute lifetime, the current max(1, lifetime-1) cache TTL equals the signed URL's lifetime, leaving no safety margin. Cache key also lacks lifetime, so a runtime lifetime reduction can continue returning a URL signed under the prior policy.

Implementation: derive one validated positive lifetime for both signing and caching. Ensure the cache expires strictly before the signed URL (e.g. seconds-based TTL with a deliberate safety margin; bypass caching if no safe TTL exists). Include normalized lifetime in the signed URL cache key to invalidate reuse after policy changes. Preserve private S3 temporary URL preference, non-S3 behavior, conversion/disk separation, existing missing-file handling and legitimate fallback behavior. Do not change global storage visibility policy.

Tests: add focused media URL generator coverage using fake storage/signer and controlled clock. Verify nonpositive lifetime has a consistent safe policy, one-minute lifetime is not served from cache through its expiry, and a change from longer to shorter lifetime does not reuse the prior cache entry. Verify ordinary five-minute cache reuse and public disk behavior remain intact. No real S3 request required.

Implementation agent: record commit, commands/results and blockers here. Independent lead-auditor approval is pending.

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### A13-002 — Preserve operation-specific media audit and filesystem rollback integrity

**Medium · Audit and filesystem integrity · READY, held for Wave 2.** Reconciled in Round 4 against locked Laravel v13.44.1 and Spatie Media Library 11.23.15.

- Evidence: [Laravel Dispatcher](https://github.com/laravel/framework/blob/8a8c4a84852869e13190d89f9da873cd9a70f14c/src/Illuminate/Events/Dispatcher.php#L546) excludes creating, updating, saving, deleting, restoring and forceDeleting from after-commit deferral. The original premise was incorrect. Retain ShouldHandleEventsAfterCommit. A WeakMap keyed by mutable Media instances can overwrite per-operation snapshots before deferred callbacks execute. [Spatie MediaObserver](https://github.com/spatie/laravel-medialibrary/blob/1a38ea7eeb6dc089eec575eaaf04e43f37284839/src/MediaCollections/Models/Observers/MediaObserver.php#L20) performs path/name synchronization during updating; determine which host operations reach those paths.
- Implementation: confirm concrete failing cases, freeze operation-specific audit data, preserve committed audit and deletion behavior, handle rollback without destroying original files. Coordinate with A08-002: track files created by the actual operation or establish a common locking contract; do not infer ownership from unlocked collection differences. No speculative replacement observer architecture.
- Regression: repeated updates of one model in a transaction, moves/renames where supported, deletion audit before-state, outer rollback preserving originals and suppressing audits, concurrent cleanup isolation, exactly-once post-commit removal. Runtime verification pending.

### Media rollback cross-check

The configured `AuditedMediaObserver` defers inherited Spatie deletion until after commit. This reduces the risk of irreversible removals on transaction rollback. A08-002 still applies to the inspiration action because its record save and explicit media clear can occur outside one owning transaction. Membership evidence deletion should keep the same after-commit guarantee.
