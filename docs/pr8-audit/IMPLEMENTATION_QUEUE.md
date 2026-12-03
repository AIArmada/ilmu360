# Implementation queue

**HOLD — Wave 1 audit in progress.** READY tickets are specifications only. No agent may claim or implement until comprehensive audit completion and Wave 2 release.

Latest reviewed source revision: `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`. Only confirmed findings approved by the lead auditor become READY. Existing remediation history remains in REMEDIATIONS.md. Source-level review evidence is not a claim that tests ran.

| ID | Agent | Severity | Finding | State | Specification |
|---|---|---|---|---|---|
| A09-001 | 09 | Medium | Reject vetoed saved-search creation before attribution | READY | [Specification](agents/09-findings.md#a09-001) |
| A10-001 | 10 | Medium | Remove obsolete currency configuration branch from USD budget | READY | [Specification](agents/10-findings.md#a10-001) |
| A13-001 | 13 | Medium | Make signed media URL expiration and cache lifetime consistent | READY | [Specification](agents/13-findings.md#a13-001) |
| A09-002 | 09 | Medium | Reject vetoed administrative slug redirect creation | READY | [Specification](agents/09-findings.md#a09-002) |
| A05-001 | 05 | Medium | Prevent future decision timestamps bypassing community release delay | READY | [Specification](agents/05-findings.md#a05-001) |
| A10-002 | 10 | Medium | Reject malformed successful GitHub issue creation responses | READY | [Specification](agents/10-findings.md#a10-002) |
| A10-003 | 10 | High | Enforce shared issue submission budget across HTTP and MCP | READY | [Specification](agents/10-findings.md#a10-003) |
| A09-003 | 09 | Medium | Route web saved-search deletion through attribution reversal | READY | [Specification](agents/09-findings.md#a09-003) |
| A09-004 | 09 | Medium | Validate web saved-search prefill and preserve canonical filter keys | READY | [Specification](agents/09-findings.md#a09-004) |
| A09-005 | 09 | Low | Render saved-search filter labels using the saved search context | READY | [Specification](agents/09-findings.md#a09-005) |
| A09-006 | 09 | Medium | Eliminate redundant event-card hydration during saved-search execution | READY | [Specification](agents/09-findings.md#a09-006) |
| A02-001 | 02 | High | Revalidate current public event state during cached and final card hydration | READY | [Specification](agents/02-findings.md#a02-001) |
| A04-001 | 04 | Medium | Validate referral revocation identifiers before SQL | READY | [Specification](agents/04-findings.md#a04-001--validate-referral-revocation-ids-before-sql) |
| A04-002 | 04 | Medium | Bound member referral history retrieval | READY | [Specification](agents/04-findings.md#a04-002--bound-member-referral-history-retrieval) |
| A08-001 | 08 | Medium | Reject vetoed inspiration mutations before reporting success | READY | [Specification](agents/08-findings.md#a08-001--reject-vetoed-inspiration-mutations-before-reporting-success) |
| A08-002 | 08 | Medium | Make inspiration record and media mutation failure-safe | READY | [Specification](agents/08-findings.md#a08-002--make-inspiration-record-and-media-mutation-failure-safe) |
| A08-003 | 08 | Medium | Bound public inspiration locale cache cardinality | READY | [Specification](agents/08-findings.md#a08-003--bound-public-inspiration-locale-cache-cardinality) |
| A12-001 | 12 | Low | Reject ambiguous MCP documentation preflight session identities | READY | [Specification](agents/12-findings.md#a12-001--reject-ambiguous-mcp-documentation-preflight-session-identities) |
| A03-001 | 03 | High | Enforce the password second factor before mobile token issuance | READY | [Specification](agents/03-findings.md#a03-001--enforce-the-password-second-factor-before-mobile-token-issuance) |
| A03-002 | 03 | Medium | Bound verification-email resend requests | READY | [Specification](agents/03-findings.md#a03-002--bound-verification-email-resend-requests) |
| A03-003 | 03 | Medium | Normalize limiter inputs before string operations | READY | [Specification](agents/03-findings.md#a03-003--normalize-limiter-inputs-before-string-operations) |
| A03-004 | 03 | High | Bind mobile Google credentials to the configured client | READY | [Specification](agents/03-findings.md#a03-004--bind-mobile-google-credentials-to-the-configured-client) |
| A03-005 | 03 | High | Require authoritative email proof for automatic Google account linking | READY | [Specification](agents/03-findings.md#a03-005--require-authoritative-email-proof-for-automatic-google-account-linking) |
| A12-002 | 12 | High | Enforce the MCP-only bearer token boundary on HTTP API routes | READY | [Specification](agents/12-findings.md#a12-002--enforce-the-mcp-only-bearer-token-boundary-on-http-api-routes) |
| A04-003 | 04 | Medium | Roll back registration deletion when a dependent delete is vetoed | READY | [Specification](agents/04-findings.md#a04-003--roll-back-registration-deletion-when-a-dependent-delete-is-vetoed) |
| A04-004 | 04 | Medium | Require persisted checkout metadata before returning success | READY | [Specification](agents/04-findings.md#a04-004--require-persisted-checkout-metadata-before-returning-success) |
| A03-006 | 03 | Medium | Reject vetoed account persistence before reporting success | READY | [Specification](agents/03-findings.md#a03-006--reject-vetoed-account-persistence-before-reporting-success) |
| A03-007 | 03 | Medium | Bound profile phone and prayer-institution inputs | READY | [Specification](agents/03-findings.md#a03-007--bound-profile-phone-and-prayer-institution-inputs) |
| A03-008 | 03 | Low | Remove unused Identity authentication request implementations | READY | [Specification](agents/03-findings.md#a03-008--remove-unused-identity-authentication-request-implementations) |
| A03-009 | 03 | Medium | Paginate applicant history across the active member surfaces | READY | [Specification](agents/03-findings.md#a03-009--paginate-applicant-history-across-the-active-member-surfaces) |
| A03-010 | 03 | High | Require a verified recipient and current policy on invitation acceptance | READY | [Specification](agents/03-findings.md#a03-010--require-a-verified-recipient-and-current-policy-on-invitation-acceptance) |
| A13-002 | 13 | Medium | Capture media audit snapshots before the mutation | READY | [Specification](agents/13-findings.md#a13-002--capture-media-audit-snapshots-before-the-mutation) |
| A14-001 | 14 | Critical | Remove privileged demo credentials from deployment seeders | READY | [Specification](agents/14-findings.md#a14-001--remove-privileged-demo-credentials-from-deployment-seeders) |
| A03-011 | 03 | High | Serve membership evidence through an authorized private path | READY | [Specification](agents/03-findings.md#a03-011--serve-membership-evidence-through-an-authorized-private-path) |
| A12-003 | 12 | High | Check the Passport MCP scope before converting the principal | READY | [Specification](agents/12-findings.md#a12-003--check-the-passport-mcp-scope-before-converting-the-principal) |
| A12-004 | 12 | Medium | Apply a write budget to OAuth client registration | READY | [Specification](agents/12-findings.md#a12-004--apply-a-write-budget-to-oauth-client-registration) |
| A07-001 | 07 | Medium | Serialize canonical organization status without casting its enum | READY | [Specification](agents/07-findings.md#a07-001--serialize-canonical-organization-status-without-casting-its-enum) |
| A07-002 | 07 | Medium | Reject vetoed organization address mutations atomically | READY | [Specification](agents/07-findings.md#a07-002--reject-vetoed-organization-address-mutations-atomically) |
| A08-004 | 08 | Medium | Reuse the prayer-day cache lookup within one preview | READY | [Specification](agents/08-findings.md#a08-004--reuse-the-prayer-day-cache-lookup-within-one-preview) |
| A04-005 | 04 | Medium | Match the actual participation agreement in CSV filters | READY | [Specification](agents/04-findings.md#a04-005--match-the-actual-participation-agreement-in-csv-filters) |
| A04-006 | 04 | Medium | Keep participant search terms out of the export audit URL | READY | [Specification](agents/04-findings.md#a04-006--keep-participant-search-terms-out-of-the-export-audit-url) |
| A04-007 | 04 | Medium | Page user registration history directly in SQL | READY | [Specification](agents/04-findings.md#a04-007--page-user-registration-history-directly-in-sql) |
| A01-001 | 01 | High | Restore event ownership through the correct account lifecycle scope | READY | [Specification](agents/01-findings.md#a01-001--restore-event-ownership-through-the-correct-account-lifecycle-scope) |
| A10-004 | 10 | Medium | Require persisted notification preferences before cleanup and success | READY | [Specification](agents/10-findings.md#a10-004--require-persisted-notification-preferences-before-cleanup-and-success) |

## Held implementation batches

One batch owns each shared file or test suite. These are planned groupings for the existing specifications. Wave 1 can still add findings or refine dependencies.

| Batch | Tickets | Shared ownership and sequencing |
|---|---|---|
| Authentication and credentials | A03-001–008, A12-001–004 | Identity, Fortify, Sanctum, Passport and MCP auth middleware. Own shared auth routes/providers, account settings transport and auth/MCP scope fixtures. Coordinate the account-settings notification call with delivery preferences. |
| Membership workflows | A03-009–011 | Membership invites, applicant pagination and evidence routes. Own affected Membership tests and contributions membership tab. Consume the private evidence configuration and authorized download contract. |
| Deployment fixtures | A14-001 | Production and demo seeders, seed tests and OpenAPI examples. Deployment exposure verification requires authorized environment access. |
| Checkout and registration | A04-003–007 | Checkout writers, registration deletion/history and CSV export. One owner for registration tests and the export audit call. |
| Events and public discovery | A01-001, A02-001 | Event restoration and visibility queries, with Registration lifecycle integration. |
| Saved search and redirects | A09-001–006 | Shared saved-search execution and redirect contracts. Consume A02-001's current public-card hydration contract. |
| Referral and community | A04-001–002, A05-001 | Referral revocation and bounded history, and verified community release timing. |
| Organizations and addressing | A07-001–002 | Organization member projection and canonical Addressing transaction paths. |
| Platform media and inspiration | A08-001–003, A13-001–002 | Shared media cache/timing first, then inspiration storage, locale scope and regressions. Coordinate the media helper with Membership. |
| Prayer preview | A08-004 | Grouped resolution, cache read budget and UI/API/MCP output parity. |
| Billing, GitHub reporting and notification preferences | A10-001–004 | AI USD budget, GitHub report handling and Communications updates. Coordinate the shared provider for issue-rate limits with authentication. |

## Workflow

READY → CLAIMED → IMPLEMENTED → REVIEWED → VERIFIED. BLOCKED or CHANGES_REQUESTED may occur at any stage. Only the lead auditor sets REVIEWED; final verification requires actual CI/test evidence at the integrated revision. Implementation agents report the exact commit, touched paths, commands, pass/fail results and deviations. The coordinator integrates without overwriting concurrent work. Keep scope limited to the ticket. No speculative refactors or backward compatibility.

## Audit checkpoint

Wave 1 remains open. File-level inventories and dated section checkpoints are the coverage record. All tickets are source-level specifications held for Wave 2. Existing tests attempted in Wave 1 and their limitations are recorded in VERIFICATION.md.

## Implementation agent prompt

After Wave 2 release, read this queue and the linked ticket specifications. Implement only the assigned READY ticket IDs in an isolated branch/worktree from the latest PR #8 head. Respect existing architecture and canonical APIs; no backward compatibility, legacy, workarounds, leftovers or backfill. Add specified regression tests and run targeted checks where possible. Report commit SHA, verification evidence and blockers; do not mark your own changes independently reviewed or merge PR #8. If a requested fix conflicts with newer code, return it to the lead auditor.
