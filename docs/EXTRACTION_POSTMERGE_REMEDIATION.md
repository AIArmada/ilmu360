# Extraction post-merge remediation — Ilmu360 progress ledger

## Starting checkpoint (2026-12-07)
- Base: refactor @ 72c06dba1874ced8698cca1f6722014097eda92e
- Original upstream: https://github.com/AIArmada/commerce/pull/89, final head afe61b18600e9ed6e350a25a1e6aedc46a7c6b53, merge 5568573d17ebe448375b62770b9b34b671de7f5d; CI 47628760980 green.
- Original downstream: #10, final head 1e8cca6dd3ed95f2a91efb522c301f8c7a0e838c, merge 939d96323254c72961541c637a7983127ede2dd2; Quality 47628797286 green.
- Current base .github/commerce-revision: afe61b18600e9ed6e350a25a1e6aedc46a7c6b53. Preserve until a verified upstream candidate is available; no speculative pin.
- Paired upstream working branch: https://github.com/AIArmada/commerce/tree/fix/extraction-postmerge-remediation
- Coordination: #14/#96 paired canonical domains; #17/#98 PostgreSQL hard cut. In particular #14 touches EloquentScopedMembershipRoleStore and ownership enforcement; reconcile before finalizing F01. Do not duplicate those PRs.
- Initial status: draft handover only. Subsequent implementation checkpoints are below. Prior CI is historical.

## Work ledger
| ID | Work | Status | Commit / test evidence |
| --- | --- | --- | --- |
| I01/F01 | Validate and lock every subject before restoration; reject or explicitly reconcile conflicts atomically; no stale pivots | Implemented; CI pending | All-role subject locks, fail-closed conflicts, regression tests |
| I02/F01 | Scoped authz restoration must match live memberships/subjects and authorization; bidirectional PostgreSQL races and rollback | Implemented; CI pending | Scoped policy and stale mapped-role regression |
| I03/F02 | Adopt typed Commerce batch preference initialization and save; preserve host policy, query budgets | Implemented; CI pending | Typed batch integration and cold/warm/full-catalog SELECT budgets; actual counts pending |
| I04/F04 | Integrate bounded full inbox snapshot storage and restore; no credential replay, truncation or legacy format adapters | Implemented; CI pending | Durable ordered chunks, completeness validation, consumed marker, orphan pruning |
| I05/F05 | Adapt application/Filament presentation consumers as required, no duplicate domain logic | Pending | |
| I06/F06 | Host query budgets, isolation, deletion/restore and end-to-end regression tests | Pending | |
| I07 | Exact Commerce pin, migration-policy/architecture verification, full 18-shard Quality and caller inventory | Pending | |

## Resume protocol
Read the PR description, AGENTS.md and active guidelines, current branch diff and this ledger. Verify counterpart and target heads. Reconcile overlapping work without undoing merged changes or changing unrelated packages. Record each item, source, commit SHA, actual tests/CI and measured budgets here. Keep draft until both exact heads pass and the upstream dependency is synchronized. Never merge or deploy without explicit authorization. Do not introduce legacy, backward compatibility, aliases, backfills, unsupported database paths or temporary diagnostic leftovers. Retain this intentional handover record.

## Implementation checkpoint
Synchronized refactor 32aa266a135bbb142e5c92c5ca0d0751fb0e008b (merged #14). Adopted candidate Commerce f15ef2aa0e07e019686616919846a1a2ade89422. I01 uses fail-closed atomic restoration rather than discarding stale rows; same-role replay retains live data. I02 scoped authorization policy, independent race tests, I04–I07 remain pending. No local Composer/Pest/static runtime available; exact-head Quality required.

I04: host persists each at-most-100-row batch in account_inbox_snapshot_chunks with a small manifest in deleted_models JSONB. Restoration validates manifest owner, row count, positions, consumes stream within account transaction, deletes chunks and marks consumed for idempotence. Daily orphan cleanup checks exact deleted_models reference, with a one-day grace for standalone captures; no archive is purged while referenced. New schema folded into owning deleted-model base migration; no legacy format or backfill. Full restore, failure, retention and replay tests added. Candidate pin fe46b7d29255ac66e5f3cafb9b7b6afc896cc786. CI required.

I02: scoped membership restoration now uses the upstream typed policy under authorization locks, checks the live subject and rejects stale membership-mapped role assignments without treating independent custom roles as membership roles. Added stale role regression. Durable inbox consumption now verifies each row's recipient and owner and monotonic unique IDs before allowing the manifest to be consumed. CI pending.

I03/I06: added host catalog-sized cold, warm, and full-save preference SELECT budgets (4/4/8) and verified preservation of disabled choices in assertions. These are unexecuted test assertions, not measured results. Remaining quantitative, race, caller and schema checks are still open. Upstream candidate: 707f756e204e6580eb249b13062564dc51e25ae2.

I04/I07: added full deleted-account transaction rollback regression for corrupted inbox recipient, required the new manifest key (no silent legacy snapshot handling), and synchronized the exact upstream race-test candidate 432ba2b0f19a47de12ff699dfb226a671bdfe11c. Full Quality remains required. I05 consumer adaptation and I06/I07 outstanding measurements, schema validation and verification remain unchecked.

### Follow-up CI remediation
- Applied concrete Rector/Pint and architecture PHPStan findings. Preserve specific invalid-role error; foreign-account membership snapshots now explicitly fail closed instead of silently ignoring foreign rows, with the existing no-write regression strengthened.
- Inspected 36 exact-ref Events administration/Filament PHP files; no affected occurrence/registration presentation consumers found. The host EventStatus presentation is independent. Browser smoke and namespace contracts passed on b69f5a00; new exact-head verification is required.
- Pin Commerce 4f408ffe72ad25b2b4046e2b99a8dbd3b8ab8a55 for the next paired run.

### Exact-head follow-up and quantitative regression coverage
- Upstream candidate `13b661af72c2278c96b8850f9cf7ff0536dde450` fixes concrete Commerce PHPStan and Pint failures from run 47684439143. The prior upstream PostgreSQL integration job passed (including isolated headless Events: 5 tests, 30 assertions; membership concurrency: 7 tests, 51 assertions; recipient routing: 12 tests, 289 assertions). These results are historical for the superseded candidate only. Ilmu360 run 47684488520 passed Pint, Rector, PHPStan, Chromium, namespace contracts and targeted integration before this re-pin; full exact-head Quality remains open.
- I04/I06: added a full deleted-account capture/detach/restore scaling regression with 205 versus 605 64-KiB inbox bodies, measuring peak PHP memory above the starting allocation and counting relevant SELECTs without retaining query bindings. Assert bounded memory growth and chunk-scale rather than row-scale reads; emit actual metrics to test output. Added actual preference read count output to the existing cold/warm/full-save regression. Neither test has been executed on this new head; thresholds and measurements require CI confirmation. Before/after baseline measurements, other hot-path budgets, host deletion/ownership race tests and catalog checks are still open.
- #17/#98 remain open. Do not claim their broad migration checks are part of this candidate or duplicate their scanners. Preserve the exact candidate pin and both draft states.

### Additional F01 source review — standalone restore

- The public membership restore action previously locked subjects but did not verify the account existed when called independently of the outer identity restore transaction. With application-owned referential integrity this could recreate orphan member pivots or applicant attribution.
- The action now validates the account UUID, checks the canonical account connection and locks the persisted account before restoring any rows. Added a regression exercising a genuinely deleted account and asserting both pivot and attribution remain absent. Exact-head execution pending.
- Organization membership is package-owned and is not included in the four host-owned pivot snapshots. Do not add direct host writes to that package table; confirm the canonical organization lifecycle / account-deletion policy separately before certifying all membership coverage.

## Independent re-audit refinements (2026-12-07)
- Rechecked candidate `08d0930202436156430e09eecadb0d88187d261e`: F01 validates account identity, subject UUID, allowed keys and role for all pivot rows, locks all subjects in sorted batches, and rejects missing subjects or changed roles/owners atomically. Retain the existing fail-closed policy for both owner and non-owner subjects (rather than introduce silent partial restoration); membership-scoped role restoration checks live membership intent, preserving separate custom grants. Query and concurrency acceptance remain open.
- F02/F04 already have canonical typed batch adoption and durable bounded inbox chunks with a manifest; do not duplicate the implementation. F05 remains upstream presentation separation, with earlier exact-ref host caller review. F06 still requires measured results, including membership restoration query budget and races.
- Additional routing N+1 (R01/C05/F06) is addressed upstream in Commerce `5f5f79bb11d31b5cd6ca7d3f7bd55579109fc91e` with a bounded existing-ID lookup and cold/replay query regression. Existing host routing lifecycle calls the canonical API unchanged. Re-pin to this actual candidate; no legacy or compatibility path. Exact-head CI and all existing acceptance gates remain open.

### F01 host race regression

- Added a real PostgreSQL 19 regression using the existing isolated worker fixture and full host migrations. Distinct backend PIDs, an actual row-lock timeout (SQLSTATE 55P03), real account deletion/restoration and canonical institution deletion are exercised in both commit orders. The post-commit assertions require no orphan pivot and an atomic account rollback if the subject was deleted first. The test is in the existing real-driver group; it does not skip or simulate PostgreSQL. Exact-head execution pending; other subject types and ownership transfer/restore coverage remain open.

- Extended the same isolated PostgreSQL fixture to race the canonical Commerce ownership transfer against a real captured host membership/scoped authorization replay in both directions. Final invariant: exactly one owner, prior owner becomes admin, stale viewer restoration cannot overwrite the transfer. Added 20/101-row and replay SELECT measurements for the standalone membership writer (<=4/6/6 SELECT regression budgets). These are source-derived test thresholds, not observed metrics; exact-head Quality must execute them. No changes to package ownership or host role semantics.

## Merged PostgreSQL 19 base synchronization
- #17 merged at `af85e91a12513eb6ff457714af1aeba9055876c5`; its 53 changed paths are disjoint from the 21 paired-remediation changes. Synchronized via two-parent commit, retaining the entire merged base (including Quality) and the remediation tree. #98 merged at e5a86e2f45dbc4ef1b131e0181e2eb3dd3932e15; Commerce reconciled at `9eb5eaa7263f161de9eb305b414dc9f8b9b21264`. Pin the exact reconciled upstream head. Canonical migration policy inherited from merged work; verify on fresh schema and exact-head CI, not merely by source inspection.
- Proactively aligned new SELECT-count regressions with the repository multibyte trim convention. No assertions weakened.

- Extended the existing extraction-schema-check.sql fresh-schema gate (not a second scanner) to enumerate all foreign key constraints and plain JSON columns in the current application schema. Exclude only actual extension-member relations via pg_depend, not package or application tables. It retains the business partial-index and PostgreSQL 19 assertions, and checks the durable inbox chunk primary key and JSONB payload. CI must demonstrate the full migrated catalog passes.
- Expanded complete account restore vs subject deletion contention to all four host membership types, both lock orders, using the same real PostgreSQL fixture. Existing ownership-transfer race retained. No runtime result claimed.

### Composed hot-path regression coverage
- Affiliation audit formerly selected institution IDs, then loaded the same ordered affiliation rows. Load once under the existing person lock, derive institution IDs from that collection, and preserve audit ordering and content. The 8-row retained replacement test requires exactly two ordered audit reads (before/after) and zero separate institution-ID plucks; the historical code performs two additional reads by inspection. Runtime counts are emitted, not claimed measured yet.
- Added title retained-selection (8 assignments, <=3 SELECTs, metadata unchanged), name replacement (2 then 8), and event location replacement (2 then 8) actual SQL measurement fixtures, with final relation integrity and conservative scaling checks. Per-row reference locks and lifecycle callbacks are deliberately retained. These are candidate regression measurements, not a substitute for historical before/after execution; exact-head CI still required. No duplicated writer or compatibility path.

- Re-pinned to Commerce `26e223c58d0de9c2583c770824951c8077cb862d` after routing-test-only Pint corrections. Previous upstream `9eb5eaa7` passed PHPStan, Rector and dedicated PG integration (headless Events 5/30; membership 7/51; routing 13/296); fresh exact-head CI required. Organization memberships are package-owned and outside the four host pivot types; account deletion can strand the owner/member pivot. Do not introduce a host raw writer or invent ownership-transfer policy; this requires a canonical package-owned lifecycle decision and regression verification before broad account-lifecycle certification.

- Superseded Ilmu360 Quality 47687787651 passed Rector, PHPStan, Chromium, namespace and workflow checks; Pint reported one style issue in the affiliation audit chain. Restored standard multiline chain indentation; no behavior changes. Cancelled shards do not count as passes.

### Exact-pin verification follow-up
- Quality [47688397601 / namespace contracts](https://github.com/AIArmada/ilmu360/actions/runs/47688397601/job/146205387533) passed at `9ae74133e2b597e4b10344513555189571e2e0f1` with Commerce `26e223c58d0de9c2583c770824951c8077cb862d`. Observed inventory: 22,292 tracked paths, 6,618 matching lines, zero retired-symbol matches across all six repos. Sibling revisions e7da4c57602bccd5057c3ed154593248d0e80608 / dd9d45f60ad24a27f335172855cba723ff0a530f / 589b267d3e4635af787830731930c592581958c8 / c434c899b310935a4010e2415ac64fbccc54d0b1. Artifact 16004356541. This is source inventory only, not sibling runtime certification.
- Upstream run 47688090320 passed PHPStan and migration detection but failed Pint in the existing integer-owner anonymous test model. Pin actual upstream `b5b8016427d4562e6f342cd0394f3c0461156f20`, which replaces only that test double with a named final model and records evidence, without altering runtime code or weakening assertions. Full exact-head Quality and upstream CI must be repeated. Historical before/after runtime metrics and organization membership lifecycle policy remain unresolved; do not mark gates closed.

### Organization membership lifecycle and mandatory race verification
- The upstream organization aggregate requires exactly one owner and explicitly forbids owner removal. The host account deletion pipeline omitted package-owned organization pivots. Adopt Commerce `916dab42e19194aa9fc9f55030372203231d4377` and register a feature-owned lifecycle contributor, before other detach operations, invoking the canonical package guard within the account transaction. The guard requires explicit ownership transfer followed by removal of remaining memberships; no implicit transfer, raw host writer, legacy snapshot or restoration of removed organization grants. This conservative policy intentionally also blocks deletion of non-owner accounts until canonical removal; product may later authorize a different explicit lifecycle policy.
- Added full account deletion/rollback/retry/restore regression for owner and ordinary member, retaining immutable organization provenance, and two real PostgreSQL contention orders (add vs account deletion). Updated the snapshot key and ordering assertions for the new contributor. The existing targeted integration workflow now explicitly executes the real-driver membership lifecycle suite with --fail-on-skipped; full 18 shards are retained. Runtime verification pending.
