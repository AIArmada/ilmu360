# Agent 13 — Remaining application infrastructure

Scope: [file inventory](13.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: not yet signed off. Previous implemented fixes are in [REMEDIATIONS.md](../REMEDIATIONS.md); use [CHANGED_PATHS.tsv](../CHANGED_PATHS.tsv) and [COMMITS.tsv](../COMMITS.tsv) to trace evidence. Historical fixes remain separate from lead-auditor findings.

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
