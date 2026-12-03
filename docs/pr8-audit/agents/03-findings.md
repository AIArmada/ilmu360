# Agent 03 — Identity and Membership

Scope: [file inventory](03.tsv). Baseline: `c108b2a16fa0342436f33f07f52d48fc3e8596f1`.

Status: not yet signed off. Previous implemented fixes are in [REMEDIATIONS.md](../REMEDIATIONS.md); use [CHANGED_PATHS.tsv](../CHANGED_PATHS.tsv) and [COMMITS.tsv](../COMMITS.tsv) to trace evidence. No new finding is claimed here at initialization.

## Findings

| ID | Severity | Path / symbol | Root cause / evidence | Status | Fix commit | Regression / verification |
|---|---|---|---|---|---|---|

## Cross-agent requests

| Request | Owning agent | Paths / contract | Status |
|---|---|---|---|

## Checkpoints

Record actual reviewed coverage, commits, commands/results, blockers and remaining scope here. Keep file-level status in the TSV; do not mark all files reviewed based on a partial pass.

### A03-001 — Enforce the password second factor before mobile token issuance

**High · Authentication · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Identity/Routes/api.php` routes password login to `AuthController::login` and `AuthenticateApiUserAction::handle`. `app/Features/Identity/Persistence/EloquentAccountAccess.php:42` checks the password and immediately calls `createToken`. `app/Providers/FortifyServiceProvider.php:90` includes the configured second-factor check in the browser password pipeline. A confirmed second factor does not protect bearer-token issuance via the API, including tokens used on authenticated account mutations.
- Implementation. Check Fortify feature enablement and the authenticated user's confirmed second-factor state at the password-to-token boundary. Fail closed with a stable challenge-required response when a configured factor is outstanding. Keep password validation and throttling first. Reuse the supported second-factor verifier if extending the mobile contract to complete a challenge. Issue the token and record successful-login telemetry only after authentication is complete.
- Regression. Extend `tests/Feature/Api/AuthApiTest.php` to assert no token or success signal when a confirmed factor remains outstanding. Preserve ordinary password login, invalid-credential behavior and the existing browser challenge. Coordinate the shared credential scope work in A12-002. Source-confirmed. Runtime verification is blocked as recorded in the verification ledger.

### A03-002 — Bound verification-email resend requests

**Medium · External side effects · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. The authenticated POST in `app/Features/Identity/Routes/api.php:37` has no verification-specific throttle. `AuthController::resendVerificationEmail` checks that the account has an unverified address then delegates to `EloquentAccountAccess::sendEmailVerification` and `app/Models/User.php:307`, which creates a notification on each call. The equivalent Fortify resend route has a verification throttle. The API can enqueue repeated mail to an unverified address without that limit.
- Implementation. Apply one shared per-account resend policy to the API and Fortify self-service resend entry points. Account UUID is the budget identity across tokens and transports. Apply the policy before dispatch, reuse the configured cache-backed limiter, and retain the verified/no-email response behavior and legitimate initial verification on registration or address change.
- Regression. Exercise a real authenticated bearer token and Fortify session for the same account and assert the combined budget, no notification after exhaustion, limits isolated across accounts, and normal receipt after expiry. Source-confirmed. Runtime verification pending.

### A03-003 — Normalize limiter inputs before string operations

**Medium · Request validation · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Providers/AppServiceProvider.php:204` casts raw request inputs into login, registration and password limiter keys. `app/Providers/FortifyServiceProvider.php:109` calls `Str::lower` directly on the raw username. Route middleware runs before the controller or FormRequest validation. Non-scalar inputs cause PHP conversion warnings or type errors before invalid input can be rejected normally.
- Implementation. Normalize only bounded string inputs in the limiter callbacks. Map absent or malformed values to a stable IP/route-specific bucket and let existing validators reject them. Preserve the current normalized identities and rate limits for ordinary values.
- Regression. Cover non-string login, email and phone fields on the applicable browser and JSON authentication routes. Assert normal validation failures, no application error or side effect, and unchanged throttling for valid strings. Source-confirmed. Runtime verification pending.

### A03-004 — Bind mobile Google credentials to the configured client

**High · Federated authentication · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Identity/Actions/AuthenticateSocialiteApiUserAction.php:51` accepts any input that Socialite's `GoogleProvider::getUserByToken` accepts. Socialite 5.33's ID-token path validates the configured audience. Its opaque access-token path relies on Google UserInfo without checking which OAuth client received the token. The application treats both as proof for local account linking and unrestricted Sanctum issuance. See [Google's backend identity requirements](https://developers.google.com/identity/gsi/web/guides/verify-google-id-token).
- Implementation. Make the mobile authentication credential a verified Google ID token for Ilmu360's configured client. Reuse the installed provider's signature, issuer, expiry and audience verification and enforce the ID-token path at the entry boundary. Align the route's schema, examples and native client contract. Reject invalid credentials before resolution, attribution writes or token issuance. Retain the server-side OAuth authorization-code flow.
- Regression. Cover valid first-party credentials, wrong audience, invalid issuer, expired/invalid claims, opaque tokens, and absence of account changes or bearer issuance on rejection. Exercise the real provider validation path with an offline signed fixture and mocked discovery keys. Do not use live provider credentials. Runtime verification pending. Coordinate the shared resolver changes in A03-005.

### A03-005 — Require authoritative email proof for automatic Google account linking

**High · Account linking · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Identity/Actions/ResolveSocialiteUserAction.php:53` resolves an unlinked provider subject to an existing account by email when `providerEmailIsVerified` sees `email_verified` or `verified_email`. The same test controls marking the local address verified. Google distinguishes Gmail or verified Workspace addresses from third-party addresses for which an old verification does not prove present ownership. A stale external-address assertion can attach a provider identity to the wrong local account. See [Google's backend identity requirements](https://developers.google.com/identity/sign-in/web/backend-auth).
- Implementation. Preserve login by an exact, existing provider-subject link. For unlinked identities, trust Google as mailbox authority only for the documented authoritative cases. Require an authenticated link or fresh Ilmu360 mailbox proof for any other matching email before associating or marking it verified. Keep name/avatar handling and one-per-provider uniqueness. Use raw verified Google claims and keep captured signup attribution atomic with creation. Return a controlled conflict when linking cannot be safely completed.
- Regression. Extend `tests/Feature/AuthActionsTest.php` to cover third-party verified email with no hosted-domain authority, Gmail, verified Workspace, exact existing links, an already-linked different provider subject and first-time signup without authoritative email. Verify both browser and API follow the same resolver and no state changes on rejected linking. Runtime verification pending. A03-004 touches the API credential boundary.

### A03-006 — Reject vetoed account persistence before reporting success

**Medium · Account mutation integrity · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Identity/Persistence/EloquentAccountSettingsStore.php::updateProfile, updateAdministrative, createAdministrative, delete` and `app/Features/Identity/Actions/LinkSocialAccountAction.php::handle` discard Eloquent mutation results. `app/Features/Identity/Persistence/EloquentAccountAccess.php::persistResetPasswordForUser, resetPassword` also discard save results. A veto can leave account settings or a provider identity unpersisted while the caller proceeds. Laravel's password broker consumes a valid reset token after its callback returns, even if the callback's save was vetoed. Account deletion can report success while the account remains.
- Implementation. Require successful state changes at those mutation boundaries before returning and propagate controlled errors. Keep the existing profile/preference and account-deletion transactions atomic. For the API reset, persist password and remember-token rotation together, then emit reset events and successful telemetry after successful persistence. Preserve Fortify's remember-token handling in its existing web completion action and ensure a vetoed password save throws before the broker consumes the token. Preserve the provider linking row lock and deny success on a veto.
- Regression. Add focused model-veto scenarios for authenticated settings, admin create/update, deletion, password reset and social linking. Assert rollback, unchanged persisted state, no success side effects and retryable reset token on veto. Keep successful reset and lifecycle tests. Coordinate with A03-001 and A03-005 where they share writers. Runtime verification pending.

### A03-007 — Bound profile phone and prayer-institution inputs

**Medium · Validation and resource limits · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Identity/EntryPoints/Http/AccountSettingsController.php:68` accepts arbitrary-length phone strings and two unbounded UUID arrays. The users schema stores phone in a bounded string column, and `assertPrayerInstitutionSelectionsAllowed` hands all new IDs to a catalog lookup before the batched writes. This can turn invalid profile input into a PostgreSQL write error or unbounded validation and query work.
- Implementation. Align phone length validation with the canonical Identity phone contract used at registration and by the active settings transports. Apply explicit list shape and cardinality limits to both selection sets before per-element validation and lookup. Reuse one documented bound across transports and align `AccountSettingsFormContractContributor` with it. Preserve omitted versus explicit empty selections and allowed retained selections.
- Regression. Check overlength phone, oversized and non-list selections, boundary values, preserved settings after rejection, and clearing/omission semantics. Run API account-settings and Livewire settings coverage. Runtime verification pending.

### A03-008 — Remove unused Identity authentication request implementations

**Low · Maintainability · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Identity/EntryPoints/Http/Requests/LoginRequest.php` and `RegisterRequest.php` have no references in the application, routes, views or tests. Actual API validation is in `AuthController` and `RegisterNewAccountAction`; actual web login runs the Fortify pipeline. The unused login and registration rules duplicate the active policies and omit current behavior.
- Implementation. Remove both unused request classes. Keep the existing routes, API validation, and Fortify configuration. Confirm no runtime binding or string-based reference in the PR tree.
- Regression. Existing login, signup and route contract tests should continue to pass. No behavior regression test is needed for deleting a file with no runtime callers. Runtime verification pending.

### Wave 1 checkout of Identity boundaries

Password/Fortify and OAuth, token management, account contact and preference writes, notification listeners, signup attribution and account restoration contributors were inspected on the pinned PR source. A03-001 through A03-008 are held specifications. Identity Filament resource authorization requires tracing the app overrides through filament-authz policies and role mutation hooks. Dashboard planner pagination and account snapshot concurrency remain open for cross-feature review.

### A03-009 — Paginate applicant history across the active member surfaces

**Medium · Read performance · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `MembershipApplicationsService::forApplicant` uses `get()` with reviewer/media on all of an applicant's rows. It is called by `app/Features/Membership/EntryPoints/Http/MembershipApplicationController.php::index`, `app/Features/Membership/EntryPoints/Livewire/Pages/MembershipApplications/Index.php::myApplications`, and `app/Features/Contributions/EntryPoints/Livewire/Pages/Index.php`. The service already exposes bounded `forApplicantPage`, used by the Member MCP tool. Active HTTP and browser paths can hydrate and serialize an entire history on one request or re-render.
- Implementation. Use the bounded applicant-scoped query in each active listing. Keep stable `created_at, id` order and per-row payloads, return pagination metadata in HTTP and render independent page controls in the two browser views. Apply any contribution-tab filters in SQL before paging. Retire the unbounded contract once its callers are migrated.
- Regression. Verify first and successive pages, same-timestamp ordering, bounded media/relationship work, other-account exclusion, and cancellation from a later page. Cover HTTP and both browser call sites and retain MCP pagination. Coordinate the contributions view change with scope 11. Runtime verification pending.

### A03-010 — Require a verified recipient and current policy on invitation acceptance

**High · Membership authorization · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Membership/EntryPoints/Livewire/Pages/ShowInvitation.php::recipientIsVerified` passes the stored email without checking the application's verification flag. Pinned Commerce `EmailInvitationRecipientVerifier::verify` compares normalized strings. `MembershipInvitationsService::accept` delegates by record ID, and `AcceptSubjectMemberInvitation::handle` calls the Commerce entry point without passing its optional token argument. The app flow relies on the initial page lookup for the possession check and treats an unverified profile string as verified recipient identity. The app-only owner-role rejection also occurs before the package acquires its locks.
- Implementation. Carry the originally validated invitation capability through a locked server-authoritative acceptance flow and pass it through to canonical Commerce acceptance. Enforce the verified mailbox policy on the current authenticated actor before email acceptance, and enforce the non-owner rule on the fresh locked invitation. Preserve supported non-email verifiers, existing status/expiry checks, and retry safety. Avoid storing a raw invitation token as mutable component state or logging it.
- Regression. Cover a valid live invitation for a verified recipient; unverified matching contact; wrong recipient; missing, stale or mismatched capability; concurrent revocation; and owner-role rejection. Confirm no member pivot or scoped role is granted on rejection. Use in-memory fixture tokens only. Requires coordinated Membership adapter and app entry-point changes. Runtime verification pending.

### A03-011 — Serve membership evidence through an authorized private path

**High · Evidence confidentiality · READY, held for Wave 2.** Reviewed at `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`.

- Evidence and consequence. `app/Features/Membership/Models/MembershipApplication.php::registerMediaCollections` uses the generic media disk. The default disk in `config/media-library.php` is public. `MembershipValueMapper::applicationDetail` emits direct converted or original URLs, and `MembershipApplicationDetail::applicantPayload` publishes them in the applicant-facing response. The configured public disk serves those files without checking the applicant or reviewer. The media payload can contain private proofs submitted for membership review.
- Implementation. Use the existing private evidence storage configuration for both originals and conversions. Route previews/downloads through an authenticated handler scoped to the application, evidence collection and owning media record. Use the existing feedback evidence controller as the access-pattern reference and reuse the membership applicant and review policies. Align applicant API/MCP links and Filament thumbnails with this handler. Preserve authorized preview and download, correct MIME and no-store headers for private content. Existing hosted evidence exposure requires separate operational review.
- Regression. File and conversion stored on the private disk, applicant can access own evidence, authorized reviewer can review, unrelated/anonymous users and mismatched evidence IDs are denied, API and MCP return authorized URLs, and no original or conversion is exposed via the public disk. Coordinate A03-009 pagination and scope 13 media utilities. Deployment disk settings and runtime verification remain unverified.
