# Agent 14 — Frontend, database and deployment

Scope: [file inventory](14.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: Wave 1 findings recorded; independent reconciliation is scope-limited. Wave 1.5 full PostgreSQL baseline passed at `81707b4` (Quality 47158736365); final rollback regression pending fresh CI. Additional SQLite verification waived by owner. Wave 2 remains locked. See the verification ledger and ticket-specific blockers.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### A14-001 — Remove privileged demo credentials from deployment seeders

**Critical · Deployment and authentication · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `database/seeders/DatabaseSeeder.php::run` calls `ProductionSeeder` in production. `database/seeders/ProductionSeeder.php::run` also calls `UserSeeder`. The non-production default branch independently calls `UserSeeder` through `seedAuthAndTaxonomy`. The user seeder uses fixed demo credentials, sets privileged roles, marks email addresses verified and overwrites passwords on re-run. `app/Features/Identity/EntryPoints/ApiDocumentation/IdentityRequestExampleContributor.php::examples` also uses one of the seeded admin fixtures. Risk is conditional on running demo seeds in a reachable nonlocal environment, or invoking the individual seeder directly. No deployed account or live credential was tested.
- Implementation. Remove `UserSeeder` from the production-safe seeder. Use an explicit local/testing-only allowlist for demo seeding and guard the privileged demo seeder itself. Keep reference/authorization data in the production-safe paths in staging and production. Ensure reruns outside local/testing do not create privileged demo accounts or modify existing credentials. Replace the OpenAPI login fixture with an unrelated reserved-domain example. Keep explicit authorized administrator provisioning out of the demo path.
- Regression. Test local/testing fixtures and reruns, staging/production default runner and direct demo seeder, and preservation of pre-existing privileged accounts across production-safe seeding. Use isolated test databases. If demo seeds ran in a reachable deployed environment, review its accounts and access logs through the deployment owner's authorized process. This source finding establishes exposure conditions. Deployment history and credentials remain unverified.

### A14-002 — Scope NoCurrentOwnerException JSON rendering to API requests and sanitize LockTimeoutException messages

**Medium · Error handling and information disclosure · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `bootstrap/app.php` (lines 72–97) renders `NoCurrentOwnerException` unconditionally as a `JsonResponse` even for browser HTML requests (unlike `LockTimeoutException` and `ContributionRequestNotPendingException` immediately below it), and echoes raw `$exception->getMessage()` in the JSON error body for both `NoCurrentOwnerException` and `LockTimeoutException`, risking internal lock-key or context detail leakage to API clients.
- Implementation. Restrict the JSON renderer for `NoCurrentOwnerException` to `ApiResponseFactory::isApiRequest($request) || $request->expectsJson()` (returning `null` for browser requests so the standard HTML 403 handler runs), and return fixed user-safe messages for `NoCurrentOwnerException` and `LockTimeoutException` instead of echoing raw `$exception->getMessage()`.
- Regression. Assert HTML 403 response on browser requests and sanitized JSON 403/503 responses on API requests when `NoCurrentOwnerException` or `LockTimeoutException` is thrown. Source-confirmed. Runtime verification pending.
