# Verification ledger

Source snapshot: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`. These results refer to that source snapshot only, before addition of this tracking folder. They do not certify later code changes.

| Workflow | State | Result | Evidence |
|---|---|---|---|
| fix-code-style | completed | success | [Run 47070749992](https://github.com/AIArmada/ilmu360/actions/runs/47070749992) |
| Quality | in_progress | Pending | [Run 47070749891](https://github.com/AIArmada/ilmu360/actions/runs/47070749891) |

## Quality jobs (run 47070749891)

| Job | State | Result | Evidence |
|---|---|---|---|
| Detect changes | completed | success | [Job 144129435431](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144129435431) |
| Warm Composer dependency cache | completed | success | [Job 144129584877](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144129584877) |
| Commerce namespace contracts | completed | success | [Job 144129585007](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144129585007) |
| Validate workflow configuration | completed | skipped | [Job 144129587028](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144129587028) |
| PHPStan | completed | success | [Job 144129783869](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144129783869) |
| Rector (check) | completed | success | [Job 144129783947](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144129783947) |
| Pint (check) | completed | success | [Job 144129783963](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144129783963) |
| Commerce targeted integration contracts | in_progress | Pending | [Job 144130263681](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144130263681) |
| Browser smoke (Chromium) | completed | skipped | [Job 144130265953](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144130265953) |
| Pest (PHP 8.5) - Shard ${{ matrix.shard }}/18 | completed | skipped | [Job 144130266192](https://github.com/AIArmada/ilmu360/actions/runs/47070749891/job/144130266192) |

## Final verification gates

| Gate | Status | Evidence |
|---|---|---|
| Complete applicable file coverage | PENDING FINAL HEAD | |
| All confirmed findings resolved | PENDING FINAL HEAD | |
| Commerce package contract audit | PENDING FINAL HEAD | |
| Architecture / owned-write checks | PENDING FINAL HEAD | |
| PHPStan level 8 | PENDING FINAL HEAD | |
| Rector | PENDING FINAL HEAD | |
| Pint | PENDING FINAL HEAD | |
| Composer dependency audit | PENDING FINAL HEAD | |
| Frontend dependency audit and build | PENDING FINAL HEAD | |
| Targeted Commerce integration | PENDING FINAL HEAD | |
| PostgreSQL / real-driver tests | PENDING FINAL HEAD | |
| Full Pest suite (all required shards) | PENDING FINAL HEAD | |
| Browser smoke | PENDING FINAL HEAD | |
| Final diff and security review | PENDING FINAL HEAD | |

Skipped tests are not passes. Record final head and exact runs/commands; investigate failures without suppressing them.

## Wave 1 local evidence at the matched PR head

| Check | Result | Evidence |
|---|---|---|
| PR and source baseline | Pass | GitHub confirmed draft PR #8 at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`. Local source matches. Direct Git fetch is blocked by read-only Git metadata and DNS. |
| Dune AST boundaries | Pass | `composer arch:check` completed its AST stage with 0 violations across 28 features. The following owned-write stage could not complete. |
| Owned writes and PHPStan | Blocked | Parallel mode cannot open a loopback socket. Both serial `--debug` invocations reach Larastan bootstrap and fail on missing `Spatie\\Sluggable\\HasSlugWithUuids`. Local Sluggable is 4.0.6 and the lock specifies 6.0.1. |
| PHP syntax screening | Pass | PHP-Parser parsed 3,132 non-Blade PHP files from app, bootstrap, config, database, routes, tests and tools with 0 parse failures. |
| Rector | Pass for installed tooling | `vendor/bin/rector process --dry-run --debug --no-progress-bar` returned no changes and no errors. Installed dependency drift remains. |
| Composer manifest | Pass | `composer validate --no-check-publish --no-interaction`. |
| Composer dependency advisories | Blocked | `composer audit --locked` could not resolve the repository host. |
| Locked dependency installation attempt | Blocked | Isolated offline install from the pinned sources could not obtain required package archives absent from the local cache. Workspace dependencies were preserved. |
| Authentication / registration baseline tests | Blocked | One corrected filtered parallel Pest invocation targeting AuthApiTest, AuthSecurityHardeningTest and RegistrationDeletingCascadeTest failed on the same application bootstrap dependency. The browser plugin also reported loopback socket denial. |
| HTTP route inspection | Blocked | `php artisan route:list --path=auth --no-interaction --json` hits the same bootstrap error. Route, vendor and middleware source contracts were inspected directly. |
| Audit patch | Pass | `git diff --check` and inventory SHA/link validation. All audited changes are under `docs/pr8-audit/`. |

Source-confirmed findings and pending behavioral regressions are documented in the implementation queue. These checks do not complete the independent Wave 3 verification.
