# Implementation queue

**Wave 2 released by owner after exact-head baseline verification.** READY tickets may be implemented; IMPLEMENTED means code and regression changes committed, pending CI and independent Wave 3 verification.

Latest reviewed source revision: `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`. Only confirmed findings approved by the lead auditor become READY. Existing remediation history remains in REMEDIATIONS.md. Source-level review evidence is not a claim that tests ran.

| ID | Agent | Severity | Finding | State | Specification |
|---|---|---|---|---|---|
| A09-001 | 09 | Medium | Reject vetoed saved-search creation before attribution | IMPLEMENTED | [Specification](agents/09-findings.md#a09-001) |
| A10-001 | 10 | Medium | Remove obsolete currency configuration branch from USD budget | IMPLEMENTED | [Specification](agents/10-findings.md#a10-001) |
| A13-001 | 13 | Medium | Make signed media URL expiration and cache lifetime consistent | IMPLEMENTED | [Specification](agents/13-findings.md#a13-001) |
| A09-002 | 09 | Medium | Reject vetoed administrative slug redirect creation | IMPLEMENTED | [Specification](agents/09-findings.md#a09-002) |
| A05-001 | 05 | Medium | Prevent future decision timestamps bypassing community release delay | IMPLEMENTED | [Specification](agents/05-findings.md#a05-001) |
| A10-002 | 10 | Medium | Reject malformed successful GitHub issue creation responses | IMPLEMENTED | [Specification](agents/10-findings.md#a10-002) |
| A10-003 | 10 | High | Enforce shared issue submission budget across HTTP and MCP | IMPLEMENTED | [Specification](agents/10-findings.md#a10-003) |
| A09-003 | 09 | Medium | Route web saved-search deletion through attribution reversal | IMPLEMENTED | [Specification](agents/09-findings.md#a09-003) |
| A09-004 | 09 | Medium | Validate web saved-search prefill and preserve canonical filter keys | IMPLEMENTED | [Specification](agents/09-findings.md#a09-004) |
| A09-005 | 09 | Low | Render saved-search filter labels using the saved search context | IMPLEMENTED | [Specification](agents/09-findings.md#a09-005) |
| A09-006 | 09 | Medium | Eliminate redundant event-card hydration during saved-search execution | IMPLEMENTED | [Specification](agents/09-findings.md#a09-006) |
| A02-001 | 02 | High | Revalidate current public event state during cached and final card hydration | IMPLEMENTED | [Specification](agents/02-findings.md#a02-001) |
| A04-001 | 04 | Medium | Validate referral revocation identifiers before SQL | IMPLEMENTED | [Specification](agents/04-findings.md#a04-001--validate-referral-revocation-ids-before-sql) |
| A04-002 | 04 | Medium | Bound member referral history retrieval | IMPLEMENTED | [Specification](agents/04-findings.md#a04-002--bound-member-referral-history-retrieval) |
| A08-001 | 08 | Medium | Reject vetoed inspiration mutations before reporting success | IMPLEMENTED | [Specification](agents/08-findings.md#a08-001--reject-vetoed-inspiration-mutations-before-reporting-success) |
| A08-002 | 08 | Medium | Make inspiration record and media mutation failure-safe | IMPLEMENTED | [Specification](agents/08-findings.md#a08-002--make-inspiration-record-and-media-mutation-failure-safe) |
| A08-003 | 08 | Medium | Bound public inspiration locale cache cardinality | IMPLEMENTED | [Specification](agents/08-findings.md#a08-003--bound-public-inspiration-locale-cache-cardinality) |
| A12-001 | 12 | Low | Reject ambiguous MCP documentation preflight session identities | IMPLEMENTED | [Specification](agents/12-findings.md#a12-001--reject-ambiguous-mcp-documentation-preflight-session-identities) |
| A03-001 | 03 | High | Enforce the password second factor before mobile token issuance | IMPLEMENTED | [Specification](agents/03-findings.md#a03-001--enforce-the-password-second-factor-before-mobile-token-issuance) |
| A03-002 | 03 | Medium | Bound verification-email resend requests | IMPLEMENTED | [Specification](agents/03-findings.md#a03-002--bound-verification-email-resend-requests) |
| A03-003 | 03 | Medium | Normalize limiter inputs before string operations | IMPLEMENTED | [Specification](agents/03-findings.md#a03-003--normalize-limiter-inputs-before-string-operations) |
| A03-004 | 03 | High | Bind mobile Google credentials to the configured client | IMPLEMENTED | [Specification](agents/03-findings.md#a03-004--bind-mobile-google-credentials-to-the-configured-client) |
| A03-005 | 03 | High | Require authoritative email proof for automatic Google account linking | IMPLEMENTED | [Specification](agents/03-findings.md#a03-005--require-authoritative-email-proof-for-automatic-google-account-linking) |
| A12-002 | 12 | High | Enforce the MCP-only bearer token boundary on HTTP API routes | IMPLEMENTED | [Specification](agents/12-findings.md#a12-002--enforce-the-mcp-only-bearer-token-boundary-on-http-api-routes) |
| A04-003 | 04 | Medium | Roll back registration deletion when a dependent delete is vetoed | IMPLEMENTED | [Specification](agents/04-findings.md#a04-003--roll-back-registration-deletion-when-a-dependent-delete-is-vetoed) |
| A04-004 | 04 | Medium | Require persisted checkout metadata before returning success | IMPLEMENTED | [Specification](agents/04-findings.md#a04-004--require-persisted-checkout-metadata-before-returning-success) |
| A03-006 | 03 | Medium | Reject vetoed account persistence before reporting success | IMPLEMENTED | [Specification](agents/03-findings.md#a03-006--reject-vetoed-account-persistence-before-reporting-success) |
| A03-007 | 03 | Medium | Bound profile phone and prayer-institution inputs | IMPLEMENTED | [Specification](agents/03-findings.md#a03-007--bound-profile-phone-and-prayer-institution-inputs) |
| A03-008 | 03 | Low | Remove unused Identity authentication request implementations | IMPLEMENTED | [Specification](agents/03-findings.md#a03-008--remove-unused-identity-authentication-request-implementations) |
| A03-009 | 03 | Medium | Paginate applicant history across the active member surfaces | IMPLEMENTED | [Specification](agents/03-findings.md#a03-009--paginate-applicant-history-across-the-active-member-surfaces) |
| A03-010 | 03 | High | Require a verified recipient and current policy on invitation acceptance | IMPLEMENTED | [Specification](agents/03-findings.md#a03-010--require-a-verified-recipient-and-current-policy-on-invitation-acceptance) |
| A13-002 | 13 | Medium | Preserve operation-specific media audit and filesystem rollback integrity | IMPLEMENTED | [Specification](agents/13-findings.md#a13-002--preserve-operation-specific-media-audit-and-filesystem-rollback-integrity) |
| A14-001 | 14 | Critical | Remove privileged demo credentials from deployment seeders | IMPLEMENTED | [Specification](agents/14-findings.md#a14-001--remove-privileged-demo-credentials-from-deployment-seeders) |
| A03-011 | 03 | High | Serve membership evidence through an authorized private path | IMPLEMENTED | [Specification](agents/03-findings.md#a03-011--serve-membership-evidence-through-an-authorized-private-path) |
| A12-003 | 12 | High | Check the Passport MCP scope before converting the principal | IMPLEMENTED | [Specification](agents/12-findings.md#a12-003--check-the-passport-mcp-scope-before-converting-the-principal) |
| A12-004 | 12 | Medium | Apply a write budget to OAuth client registration | IMPLEMENTED | [Specification](agents/12-findings.md#a12-004--apply-a-write-budget-to-oauth-client-registration) |
| A07-001 | 07 | Medium | Serialize canonical organization status without casting its enum | IMPLEMENTED | [Specification](agents/07-findings.md#a07-001--serialize-canonical-organization-status-without-casting-its-enum) |
| A07-002 | 07 | Medium | Reject vetoed organization address mutations atomically | IMPLEMENTED | [Specification](agents/07-findings.md#a07-002--reject-vetoed-organization-address-mutations-atomically) |
| A08-004 | 08 | Medium | Reuse the prayer-day cache lookup within one preview | IMPLEMENTED | [Specification](agents/08-findings.md#a08-004--reuse-the-prayer-day-cache-lookup-within-one-preview) |
| A04-005 | 04 | Medium | Match the actual participation agreement in CSV filters | IMPLEMENTED | [Specification](agents/04-findings.md#a04-005--match-the-actual-participation-agreement-in-csv-filters) |
| A04-006 | 04 | Medium | Keep participant search terms out of the export audit URL | IMPLEMENTED | [Specification](agents/04-findings.md#a04-006--keep-participant-search-terms-out-of-the-export-audit-url) |
| A04-007 | 04 | Medium | Page user registration history directly in SQL | IMPLEMENTED | [Specification](agents/04-findings.md#a04-007--page-user-registration-history-directly-in-sql) |
| A01-001 | 01 | High | Restore event ownership through the correct account lifecycle scope | IMPLEMENTED | [Specification](agents/01-findings.md#a01-001--restore-event-ownership-through-the-correct-account-lifecycle-scope) |
| A10-004 | 10 | Medium | Require persisted notification preferences before cleanup and success | IMPLEMENTED | [Specification](agents/10-findings.md#a10-004--require-persisted-notification-preferences-before-cleanup-and-success) |
| A01-002 | 01 | Medium | Check Eloquent persistence outcomes across Events authoring, moderation, series, and escalation writers | IMPLEMENTED | [Specification](agents/01-findings.md#a01-002--check-eloquent-persistence-outcomes-across-events-authoring-moderation-series-and-escalation-writers) |
| A01-003 | 01 | Medium | Chunk recipient hydration, enforce morph scope, and bound saved-search fan-out in EventNotificationService | IMPLEMENTED | [Specification](agents/01-findings.md#a01-003--chunk-recipient-hydration-enforce-morph-scope-and-bound-saved-search-fan-out-in-eventnotificationservice) |
| A01-004 | 01 | Medium | Defer change-announcement notifications until outer commit and validate replacement chain UUIDs | IMPLEMENTED | [Specification](agents/01-findings.md#a01-004--defer-change-announcement-notifications-until-outer-commit-and-validate-replacement-chain-uuids) |
| A02-002 | 02 | Medium | Enforce holder morph type on public Event pass lookup and avoid redundant full-graph reload on Livewire hydrate | IMPLEMENTED | [Specification](agents/02-findings.md#a02-002--enforce-holder-morph-type-on-public-event-pass-lookup-and-avoid-redundant-full-graph-reload-on-livewire-hydrate) |
| A02-003 | 02 | Medium | Require moderator role in occurrence review action authorization and align ModerationQueue owner scope | IMPLEMENTED | [Specification](agents/02-findings.md#a02-003--require-moderator-role-in-occurrence-review-action-authorization-and-align-moderationqueue-owner-scope) |
| A03-012 | 03 | Critical | Require update and super-admin target authorization for admin API token mutations | IMPLEMENTED | [Specification](agents/03-findings.md#a03-012--require-update-and-super-admin-target-authorization-for-admin-api-token-mutations) |
| A03-013 | 03 | Medium | Capture account deletion lifecycle snapshot inside null owner context and reset on veto | IMPLEMENTED | [Specification](agents/03-findings.md#a03-013--capture-account-deletion-lifecycle-snapshot-inside-null-owner-context-and-reset-on-veto) |
| A03-014 | 03 | Medium | Validate UUIDs before PostgreSQL queries in signup attribution services | IMPLEMENTED | [Specification](agents/03-findings.md#a03-014--validate-uuids-before-postgresql-queries-in-signup-attribution-services) |
| A03-015 | 03 | Medium | Fix protected scoped role mutation no-op success and multi-subject targeting in EditUser | IMPLEMENTED | [Specification](agents/03-findings.md#a03-015--fix-protected-scoped-role-mutation-no-op-success-and-multi-subject-targeting-in-edituser) |
| A03-016 | 03 | Medium | Eliminate N+1 reward prompt lookups and unbounded in-memory pagination in UserDashboard | IMPLEMENTED | [Specification](agents/03-findings.md#a03-016--eliminate-n1-reward-prompt-lookups-and-unbounded-in-memory-pagination-in-userdashboard) |
| A03-017 | 03 | Medium | Bound phone input and handle profile phone persistence safely on membership application submission | IMPLEMENTED | [Specification](agents/03-findings.md#a03-017--bound-phone-input-and-handle-profile-phone-persistence-safely-on-membership-application-submission) |
| A03-018 | 03 | Low | Validate UUIDs and bound member sync audit payloads in AppMembershipHook | IMPLEMENTED | [Specification](agents/03-findings.md#a03-018--validate-uuids-and-bound-member-sync-audit-payloads-in-appmembershiphook) |
| A04-008 | 04 | High | Reauthorize organizer refunds on submit, validate UUIDs, and redact internal exceptions | IMPLEMENTED | [Specification](agents/04-findings.md#a04-008--reauthorize-organizer-refunds-on-submit-validate-uuids-and-redact-internal-exceptions) |
| A04-009 | 04 | Medium | Validate UUIDs and eliminate N+1 ticket queries in OfflineAdmissions | IMPLEMENTED | [Specification](agents/04-findings.md#a04-009--validate-uuids-and-eliminate-n1-ticket-queries-in-offlineadmissions) |
| A04-010 | 04 | Medium | Validate Livewire URL/action UUIDs and bound bulk attendance updates in Participants | IMPLEMENTED | [Specification](agents/04-findings.md#a04-010--validate-livewire-urlaction-uuids-and-bound-bulk-attendance-updates-in-participants) |
| A04-011 | 04 | Medium | Validate ticket/registration UUIDs and recheck event registration availability on Checkout submit | IMPLEMENTED | [Specification](agents/04-findings.md#a04-011--validate-ticketregistration-uuids-and-recheck-event-registration-availability-on-checkout-submit) |
| A05-002 | 05 | Medium | Check Eloquent persistence outcomes across ShareTracking and Engagement writers | IMPLEMENTED | [Specification](agents/05-findings.md#a05-002--check-eloquent-persistence-outcomes-across-sharetracking-and-engagement-writers) |
| A06-001 | 06 | Medium | Check Eloquent persistence outcomes in Institutions and Persons mutation actions | IMPLEMENTED | [Specification](agents/06-findings.md#a06-001--check-eloquent-persistence-outcomes-in-institutions-and-persons-mutation-actions) |
| A07-003 | 07 | Medium | Check Eloquent persistence outcomes across DonationChannels and Places writers | IMPLEMENTED | [Specification](agents/07-findings.md#a07-003--check-eloquent-persistence-outcomes-across-donationchannels-and-places-writers) |
| A07-004 | 07 | Medium | Lock organizationId and validate UUIDs before PostgreSQL queries in Organization Workspace | IMPLEMENTED | [Specification](agents/07-findings.md#a07-004--lock-organizationid-and-validate-uuids-before-postgresql-queries-in-organization-workspace) |
| A08-005 | 08 | Medium | Check Eloquent persistence outcomes in References mutation actions | IMPLEMENTED | [Specification](agents/08-findings.md#a08-005--check-eloquent-persistence-outcomes-in-references-mutation-actions) |
| A10-005 | 10 | Medium | Enforce timeout, redirect blocking, and connection error handling in PushChannel | IMPLEMENTED | [Specification](agents/10-findings.md#a10-005--enforce-timeout-redirect-blocking-and-connection-error-handling-in-pushchannel) |
| A11-001 | 11 | Medium | Check report persistence outcomes and validate UUIDs in ReportLifecycle | IMPLEMENTED | [Specification](agents/11-findings.md#a11-001--check-report-persistence-outcomes-and-validate-uuids-in-reportlifecycle) |
| A14-002 | 14 | Medium | Scope NoCurrentOwnerException JSON rendering to API requests and sanitize LockTimeoutException messages | IMPLEMENTED | [Specification](agents/14-findings.md#a14-002--scope-nocurrentownerexception-json-rendering-to-api-requests-and-sanitize-locktimeoutexception-messages) |

## Held implementation batches

One batch owns each shared file or test suite. These are planned non-overlapping groupings for all 68 Wave 1 specifications (2 critical, 11 high, 51 medium, 4 low), held until Wave 2 authorization.

| Batch | Tickets | Shared ownership and sequencing |
|---|---|---|
| Authentication, Identity & Filament Authz | A03-001–008, A03-012–016, A12-001–004 | Identity, Fortify, Sanctum, Passport, MCP auth middleware, Filament UserResource/ViewUser/EditUser, HasUserRestoration, SignupAttributions, and UserDashboard. Own shared auth routes/providers and auth/MCP scope fixtures. |
| Membership workflows | A03-009–011, A03-017–018 | Membership invites, applicant pagination, evidence routes, Create page phone update, and AppMembershipHook. Coordinate private evidence storage with Platform media. |
| Deployment & Platform bootstrap | A14-001–002 | Production/demo seeders, OpenAPI examples, and `bootstrap/app.php` exception rendering hygiene. |
| Checkout, registration & refunds | A04-003–011 | Checkout, free registration, offline admissions, participants, refunds, registration deletion/history, and CSV export. One owner for registration tests. |
| Events domain, notifications & moderation | A01-001–004, A02-001–003 | Event restoration, authoring/series/status persistence checks, EventNotificationService, change announcements, Show pass morph/hydrate, and ModerationQueue. |
| Saved search and redirects | A09-001–006 | Shared saved-search execution and redirect contracts. Consume A02-001's current public-card hydration contract. |
| Referral, ShareTracking, Engagement & Community | A04-001–002, A05-001–002 | Referral revocation/pagination, community release timing, and ShareTracking/Engagement persistence checks. |
| Directory (Institutions, Persons, Places, Organizations, DonationChannels, References) | A06-001, A07-001–004, A08-005 | Organization member projection, Addressing, Workspace UUID/locking, and directory persistence checks. |
| Platform media and inspiration | A08-001–003, A13-001–002 | Shared media cache/timing first, then inspiration storage, locale scope, and regressions. |
| Prayer preview | A08-004 | Grouped resolution, cache read budget, and UI/API/MCP output parity. |
| AI budget, GitHub reporting, Communications & Reports | A10-001–005, A11-001 | AI USD budget, GitHub report handling, PushChannel HTTP hardening, Communications persistence, and ReportLifecycle. |

## Workflow

READY → CLAIMED → IMPLEMENTED → REVIEWED → VERIFIED. BLOCKED or CHANGES_REQUESTED may occur at any stage. Only the lead auditor sets REVIEWED; final verification requires actual CI/test evidence at the integrated revision. Implementation agents report the exact commit, touched paths, commands, pass/fail results and deviations. The coordinator integrates without overwriting concurrent work. Keep scope limited to the ticket. No speculative refactors or backward compatibility.

## Audit checkpoint

All 5,072 baseline paths have recorded dispositions (3,553 REVIEWED, 1,519 NOT_APPLICABLE; 0 PENDING, 0 IN_PROGRESS). Wave 1.5 re-reviewed 30 previously contradictory/unfinished entries with matching blobs and specific evidence. This is not exhaustive independent certification. All 68 tickets are source-level specifications held for Wave 2. Existing tests attempted in Wave 1 and their limitations are recorded in VERIFICATION.md.

## Implementation agent prompt

After Wave 2 release, read this queue and the linked ticket specifications. Implement only the assigned READY ticket IDs in an isolated branch/worktree from the latest PR #8 head. Respect existing architecture and canonical APIs; no backward compatibility, legacy, workarounds, leftovers or backfill. Add specified regression tests and run targeted checks where possible. Report commit SHA, verification evidence and blockers; do not mark your own changes independently reviewed or merge PR #8. If a requested fix conflicts with newer code, return it to the lead auditor.

## Wave 1.5 — authorized baseline reconciliation

[Owner-authorized handover](https://github.com/AIArmada/ilmu360/pull/8#issuecomment-7384079451). Existing baseline regressions only; Wave 2 stays locked. Round 1–4 decisions supersede conflicting earlier specifications:

- A03-001: interactive second factor must precede token issuance on all applicable login paths, including social login; use a bounded single-use challenge and preserve noninteractive issuance. Mobile client source contract verified at majlisilmu-app `e4669ef9`; deployed audiences and release coordination remain unverified.
- A03-004: locked Socialite v5.33.0 verifies JWT signature, issuer and configured audience, but accepts opaque UserInfo tokens too. Explicit ID-token-only mobile exchange; verify actual clients and configured audiences before implementation.
- A03-010: require invitation capability for token flow, verified recipient, and locked owner-role policy through canonical Commerce acceptance; do not duplicate the engine. Prefer extending Commerce's canonical locked acceptance boundary to enforce host-specific policy, if needed; validate all callers and lock order. No duplicate invitation engine.
- A03-012: Critical; enforce actor-target authorization at canonical administrative mutation boundary, including super-admin target protections; verify end-to-end reachability.
- A03-013: acquire account lock on model connection, snapshot once in null owner context, roll back all dependent mutations on veto/exception, clear in-memory state and test outer rollback.
- A04-003: retain keyset iteration and check every dependent delete including residual check-ins, rollback on veto.
- A10-001: remove obsolete currency config/expectations only; retain USD pricing, ledger and reservation validation.
- A02-003: global moderator scope only for explicit platform-wide policy with mutation and occurrence authorization.
- A14-002: explicit HTML and sanitized JSON 403; no implicit null renderer.
- A10-005: require successful provider response, bounded timeouts, no redirects, sanitized destination failures and retry semantics; Laravel already has default timeouts.
- A03-018: UUID guard independently justified; preserve full audit snapshots; actual audit presentation and regression tests require historical member rosters, not role deltas alone.
- A01-002/A05-002/A06-001/A07-003/A08-005/A11-001: check persistence where a veto causes false success, partial state, unintended side effects or broken invariant; no mechanical sweep.
- R1-PR-004: keep fail-closed record checks and canonical Filament resource query; correct only demonstrated resource visibility mismatches before pagination.
- R1-PR-006: normalize configured public sharing origins; verify deployment requirements, reject untrusted hosts/schemes/ports; do not rely on request host alone.
- A08-002/A13-002: operation-specific cleanup, immutable audit snapshots and rollback-safe file movement; preserve after-commit physical deletion. Pinned Laravel pre-mutation callbacks already synchronous.

Full PostgreSQL baseline passed at `81707b4` (Quality 47158736365). Final rollback regression and tracker reconciliation require fresh CI. Owner explicitly waived additional SQLite verification. Mobile/deployment and invitation contract gates apply to affected tickets only; verify production exposure for A14-001 and A03-011. Wave 2 authorized following successful Quality 47167694003 attempt 2 at 20970aacc.

R1-PR-004 specific source case: InspirationPolicy::viewAny permits list access but view denies inactive records for accounts outside super_admin/admin/moderator. User::hasApplicationAdminAccess accepts any global role assignment; EnsureAdminApiAccess and EnsureAdminMcpAccess use that broader gate. InspirationResource has no visibility query override; ResourceIntrospection uses per-record policy. The PR's page-level abort can reject otherwise valid active results when a page contains inactive records. Add a non-moderator global-role actor regression for mixed active/inactive results and accurate counts; preserve explicit actor semantics for HTTP and MCP. Scope only demonstrated resource mismatches, not a new generic authorization framework. Behavioral reproduction pending; hold implementation until authorized.

## Wave 2 batch 1

A09-001, A09-002, A10-001 and A14-001 source remediation and regression changes committed; CI pending. A14-001 operational exposure review remains outstanding; no production access or credential rotation claimed. USD accounting retained. No merge authorized.

## Wave 2 batch 2

A12-002/A12-003: HTTP API rejects persisted MCP audience credentials; both MCP entrances enforce Passport MCP scope before converting the principal. A03-012: protected target checks at the user resource and impersonation boundary, explicit Livewire token/scoped role/update authorization and bulk-delete record checks. Regression changes committed, CI and independent verification pending. Review generic API resource reachability and package role/permission relationship callbacks in Wave 3; do not treat this as final security certification.

## Wave 2 continuation — push transport and moderation

A10-005: explicit 5s connection / 10s request limits, no redirects, successful response requirement, per-destination transport isolation and sanitized failure metadata. A02-003: role and self-review checks at occurrence authorization and execution; platform-wide event queries aligned across badges, tabs and records. Regression changes committed; CI and independent review pending.

CI remediation for Quality 47178554496: accept the actual MorphPivot delete return contract while retaining veto protection, add attachment-delete veto coverage, use the base query builder and scalar payment status in the refund EXISTS predicate, and ensure the view-only token regression has a target visible under the package scope guard. No authorization policy weakened. Fresh verification required.

A03-018: guard invalid membership UUIDs while retaining complete audit rosters. A08-005: reject vetoed reference status/contribution/delete operations and make contribution relations atomic. Regression additions pending CI and independent review.

A01-001: explicit account capture and global-only restoration with configured columns and locked rows. Direct lifecycle-seam regression added; full lifecycle integration and CI pending.

A06-001: guard primary person/institution contribution writes and deletion, enclose contribution relation changes in a transaction, and reject vetoed title assignment creation/update/deletion. Regression changes pending CI.

A07-003: guard donation bank/channel saves and deletions, status transitions and venue changes within existing transactions. Veto regressions added; CI and independent review pending.

A03-006: guard account profile/admin/timezone saves, transactional deletion, social linking and password reset persistence. API reset writes password and remember token together before success telemetry/event. Direct mutation regressions added; password broker retry integration and CI pending.

A03-007: centralize the existing 20-character phone limit and cap each prayer institution selection at 100. Validate list shape and count before wildcard UUID rules and label hydration; align frontend contract. API and Livewire regression additions pending CI.

A03-017: enforce the shared phone length and capture an initially absent profile phone within the owning membership application transaction before evidence writes. Lock and recheck the account; convert uniqueness conflicts to validation and roll back the application. Regression additions pending CI.

A02-001: centralize public parent and eligible-occurrence state in PublicEventQuery and apply to final card hydration, SQL discovery, schedule hydration and Typesense rehydration. Constrain raw going-window occurrence arrays to public schedule rows. Direct stale-ID and private occurrence regression additions pending CI; cached-page metadata and integrated saved-search parity remain Wave 3 verification targets.

A09-006: extract immutable page selection from the same default-cache/SQL/Typesense/geo pipeline; saved search consumes selection and hydrates full event arrays once. Card page distances and visible bounds follow rehydrated IDs while candidate total is retained. Regression spies on EventCards; broader cache, geo and later-page parity pending CI/independent review.

- A03-013: global owner-context capture and deletion on the model connection, rollback on veto, unconditional snapshot cleanup; regression scenarios cover veto/retry, ambient ownership and enclosing rollback. CI pending.

- A03-005: exact provider-subject login retained; automatic Google email linkage/verification restricted to verified Gmail or hosted-domain claims, non-authoritative matching accounts rejected, new untrusted addresses not persisted, creation/linking transactionally protected. Web conflict handled by sign-in error funnel; updated authoritative fixtures and resolver regressions. Runtime verification pending.

- A12-001: reject conflicting, oversized or malformed explicit metadata session identities before tool dispatch; equivalent aliases resolve to one account-scoped key and no-session contexts retain existing behavior. Both audiences covered; runtime verification pending.

- A04-009/A04-010/A04-011: validate UUIDs at admission, workspace, checkout and activity boundaries; lock pending order selection, retain confirmation action ownership validation, eager-load scoped ticket types, cap/deduplicate attendance selections and reject invalid write scopes; refresh event availability before public checkout. Regression scenarios added; CI pending, ticket-query scaling still requires independent measurement.

- A04-004: the owning AdmissionCheckout action now registers free checkout and records newly created rows' batch/agreement inside one transaction, without overwriting replayed metadata. Both required metadata writes throw on save veto. Added free-batch and session preparation veto regressions; runtime and cart-cache behavior verification pending.

- A03-001: deny password and Google API bearer issuance for confirmed Fortify 2FA accounts, including rollback of provisional social linking; native challenge completion requires a separately coordinated client contract. Regression added; CI pending.

- A03-002: Fortify verification and API resend use the same named per-account limiter, with distinct signed verification-link budget; regression for combined requests, account isolation and expiry. CI pending.

- A03-008: removed both unused Identity authentication requests after the Wave 1 reference audit and review of changed paths since that baseline (no new runtime references); retain Fortify and API action validation. CI pending.

- A08-004: preview resolves unique references via a per-invocation cloned resolver and memoizes fresh/stale day and monthly reads, invalidating after provider writes; no cross-invocation memo. Warm daily cache regression added; CI pending.

- A03-010: invitation acceptance requires the original token, locks and rechecks actor/subject/invitation, enforces verified email and non-owner policy; raw capability stored in session, not public Livewire state. Action and seam regressions adapted; CI pending.

- A03-004: mobile Google exchange accepts only ID-token-shaped signed credentials through pinned Socialite JWT verifier; API request renamed to id_token without compatibility path. Offline signed token, issuer/audience/expiry and opaque-token tests added; native clients must adopt new request contract. CI pending.

- A03-011: membership evidence originals/conversions use private disk; URL generation centrally points to authenticated, applicant/reviewer-scoped streaming endpoint for web, API and MCP representations. Existing externally hosted public files require operational removal; no migration/backfill added. Regression added, CI pending.

- A01-002: guard Events persistence outcomes across all specified writers; event and series authoring/contribution/announcement own atomic transactions; series delete rolls back child deletion on veto. Added series, status and contribution regressions; occurrence and admin authoring integration cases require further verification. CI pending.

- A05-002: check ShareTracking saves/touches/revocations/deletions and roll back account cleanup (including Engagement response veto); link deletion veto regression added. CI pending.

- A08-002: transaction and record lock for inspiration writes; replacement before clear, checked collection deletes, invalid replacement rollback regression. CI pending.

- A03-015: explicit subject targeting, fresh authorization and ownership check, reject empty/unchanged role, per-subject UI and regression. CI pending.

- A03-009: replace unbounded applicant history with bounded filtered pages on HTTP and both Livewire surfaces; aggregate counts and bounded recent activity. CI pending.

- A01-003: batch user hydration in chunks of 500, stream engagement recipients, enforce submitter morph/UUID, queue saved-search publication matching after commit and batch grouped recipients. Targeted CI and >500 regression pending.

- A13-002: synchronous operation-specific audit snapshots participate in the write transaction; physical deletion/notifications remain after commit. In-place storage identity changes rejected; collection failure cleanup uses the persisted owner lock. Regression coverage added; CI pending.

- A02-002: holder lookup matches the user morph type and identifier; renderless save/going actions hydrate only authorization and engagement state, and Alpine controls react to the returned properties. Full graph loaded on actual renders. CI/browser verification pending.

- A03-016: batch effective reward version lookup; exclude enrolled programs in SQL, reuse outcome results and stream receipt checks in batches of 500. Planner bucket and agenda pages query bounded rows, with stable date and id order; dashboard summary reads bounded totals. Regression added; CI pending.

A13-002 final source review: register rollback cleanup at the actual synchronous media creation event instead of inferring new rows from collection differences. Serialize shared media sync operations under the target row lock; make staged replacements use a unique filename. Regression added for failed direct media write isolation.
