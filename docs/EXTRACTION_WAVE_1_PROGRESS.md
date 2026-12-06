# Membership extraction consumer checkpoint

Candidate upstream: Commerce PR 89, `1bbea9962902174b6892d208bcb5f634c2ca2449`.
Target: Ilmu360 refactor.

- Replaced invitation writers with package actions and configured audited invitation model.
- Registered host email channel, using encrypted queued private delivery.
- Removed duplicate submit guards, mapped typed conflicts to existing application outcomes.
- Delegated owner bootstrap and transfer; explicit permission remains host-owned.
- Removed unrestricted bulk member-detach seam; package subject deletion handles roles and pivots.
- Tightened feature manifest, updated direct integration tests.
- Map invalid acceptance using the typed InvalidInvitationException, not exception-message matching.
- Pin the candidate containing the separate-connection PostgreSQL membership races and ownership rollback regressions. Runtime verification remains pending.

- Explicit PHPStan fixture proves local invitation and foreign application writes are prohibited. Approval and rejection wrappers no longer have write authorization.
- Retain the existing narrowly authorized evidence-discard and account snapshot/restore seams; these are host lifecycle operations, not ordinary application or invitation writers.
- Account restore retains the previous owner role only if no replacement owner or changed live membership exists. Conflicts abort the restore transaction before scoped role replay; ordinary account deletion behavior is unchanged.
- Recovery is revoke/reissue; the upstream regression exercises a committed invitation with failed delivery and a fresh replacement token.

- Added regression coverage for rejecting stale invitations when the recipient already holds membership; existing role remains unchanged.

- Configure the host application subclass for package writes to preserve audit and pending-count cache hooks; add submission/review regression coverage.

- Configure the package application model as the audited host model, preserving application lifecycle hooks.

- Enforce single owner at the PostgreSQL boundary for each host membership pivot; direct duplicate inserts tested. Schema captures the configured owner role at migration time, so that mapping must remain stable for the schema lifetime.

- Retain the Pint/Rector bot correction and pin the upstream deletion regression update. The previous bot-authored revision triggered action_required without jobs; a user-authored candidate update is needed for full CI.

- Remove the redundant host application reload now that the configured package writer returns the host model. Check applicant attribution under a row lock in the same cancellation transaction. Extend restoration atomicity across membership pivots and application attribution with a uniqueness-conflict rollback regression.
- Prior consumer candidate `74d24ccf` passed PHPStan, Pint, Rector and Commerce namespace checks; exact new candidate runtime verification remains pending.

- Retain and review detached-applicant history without attempting a notification to a null recipient. Added a host regression through the application review boundary after actual account deletion.
- Sibling lockfiles at audited revisions confirm the four applications do not install membership/organizations or their Filament adapters, including transitively. Exact caller inventory for later waves is still outstanding.

- Exact-ref consumer caller audit found two missed public UI paths: invitation preview now uses the canonical verified-identity snapshot and mapped role resolver; super-admin initial ownership delegates to bootstrapOwner under the existing subject lock and gate. UI acceptance and initial-owner regression coverage added.
- Commerce candidate `21ef3466` passed the dedicated PostgreSQL concurrency job (5 membership tests, 36 assertions), PHPStan, Pint, Rector and Dune. Prior consumer candidate `cda4ffa9` passed PHPStan, Pint, Rector, namespace, targeted integration and Chromium smoke; the consumer UI correction requires fresh validation.

- Retain the style bot's Rector correction on invitation preview; bot-authored revision `c692a86b` had `action_required` without jobs. Normalize pending-recipient lookups through the same registered channel as invitation creation; invalid recipients and unregistered channels fail closed. Extend the existing invitation boundary regression for case, whitespace and invalid inputs.

Pending: full CI on candidate, exact caller inventory, concurrency test execution, candidate migration rebuild verification. Do not merge before green upstream and consumer checks.

## Wave 2 — implementation in progress

- Delegate venue facility and event language replacement to package actions. Keep morph resolution and event audit diff/owner context in Ilmu360.
- Delegate passive landing navigation timestamp updates to the owner-scoped package API, preserving the existing transaction and lock ordering.
- Remove the local write declarations and passive attribution architecture exception; venue facilities and event languages are package-owned resources.
- Candidate includes dedicated scope-row concurrency tests. Reference lifecycle and later waves remain open; fresh end-to-end CI required.

- Canonical reference status enum, transition matrix and lifecycle timestamps now come from Commerce. Remove local ChangeReferenceStatusAction and status extension override, pass actual reviewer identity to package transitions and creation, and keep only host actor attribution for direct model saves. Remaining scalar projections and regression updates are tracked before final verification.

## Wave 3 — implementation in progress

- Typed package preference upsert/ensure, locale updates, and system email synchronization replace direct application writes. Preserve manually managed email destinations; resolve persisted account through host directory.
- Package push destination lifecycle implemented; consumer delegation and account snapshot extraction still pending.

- Push lifecycle, routing and inbox retention now delegate to package writers. Remove all direct communications write permissions from the host manifest. Keep existing account lifecycle snapshot shape and exclude routing credentials.

- Landing/outbound attribution, touchpoints and public link detachment delegate to typed package APIs. Affiliate pruning invokes guarded package deletion with public redirect retention. Canonical member profile creation uses the package owner-row lock and host identity marker. Payout reversal catches the typed open-reservation conflict and records the existing deferred effect.

- Wave 4: primary organizer, event locations, escalation recording and change-announcement persistence delegate to Commerce; occurrence/space deletion and seat-map lifecycle remain.

- Candidate 5ae45419 corrects three upstream PHPStan errors and the identified Communications and Events feature boundaries. Consumer CI on a90a7a30 was action_required; the new candidate must still run full quality and runtime checks. No merge before all 18 gates are satisfied.

- Wave 4: Venue-space deletion guard and atomic facility cleanup are now package-owned. Removed the local pre-delete guard and redundant transaction. The candidate base migration adds a restrictive space reference FK, so concurrent attachments cannot create dangling locations. Existing host institution cleanup remains in its observer. PostgreSQL rebuild and runtime verification are pending.

- Wave 4: Occurrence minimum count is now enforced in the package under an event-row lock, inside the atomic model deletion transaction. The package cascade explicitly scopes whole-event deletion. Removed the duplicated host minimum-count check, retaining the host registration-tree preflight until Wave 5. Sequential regression added upstream; PostgreSQL concurrent deletion verification remains outstanding.

## Wave 5 — registration tree cutover

- Package owns registration-tree preflight and leaf-first cascading deletes, preserving configured registration and attendance models and participant-dependent deletion order. Removed host registration cascade action, API, model hook, occurrence preflight listener and deletion-scope binding; host-specific event cleanup remains. RegistrationWriter delegates to the package atomic model deletion. Existing consumer cascade regression is retained. Exact Commerce candidate pinned. Final execution and caller inventory remain outstanding.

- Checkout metadata writes delegate directly to Commerce's typed, event-scoped, protected-evidence merge. Removed the local metadata writer and manifest declaration. Existing free checkout transaction and veto regressions remain intact; exact-candidate CI is pending.

- Pinned package registration-deletion and protected-metadata regressions. Runtime results remain pending. Earlier Commerce candidate bfc4cf4d passed PHPStan and Rector but failed Dune and Pint; shared guards moved into Platform and repository auto-fix workflow requested for the latest branch.

## Wave 6 — engagement removal

- Follow, bookmark, and going-response removal now use the atomic package result rather than querying/locking the same interaction twice. Preserve the active-only follow outcome, response-type restriction, counter recalculation, and transaction around share-outcome reversal. Candidate e6417d0b95f63a28b49fd8b3ea8582b771b09bee pinned; full CI pending.

- Subject engagement deletion now delegates through the package cleanup action, passing the existing event model and explicit active/going filters. Remove the host write permissions for the deletion adapter. Event cascade regression includes bookmark collection-item removal while preserving the collection. Candidate 0fd3e1872d057f1ba3179fbe88ee2b4130bc3194 pinned; full CI pending.

- Fixed prior Quality run 47531529642 package-discovery failure: Communications' three fully delegated tables now use the existing package_owned declaration instead of invalid empty local-writer lists. Declare bookmark collection items package-owned as well. Architecture validation remains strict; fresh CI required.

- Wave 6 engagement: pin Commerce `c3b6eab38796568d20f777acb0152e84d5af4e17` with four PostgreSQL two-connection contention regressions covering atomic removal and stale response-type cancellation. Execution remains pending CI.

- Wave 6 Persons titles: delegate both assignment payload and title-ID sync to package actions. Host adapter validates form input and maps package validation errors; package owns locking, assignment identity and rollback. Remove the direct-write exception and declare title_assignments package_owned. Existing veto regression retained with package cancellation terminology; pinned 68566b4585a6b222fd679163da06c8163517a608. CI pending.

- Wave 6 Persons names: delegate batch replacement, single-name patch/create and deletion to package actions. Retain the host's first-primary policy and explicitly pass its Malay fallback; declare person_names package_owned and remove local person/name mutation authorizations. Regression protects host policy and patch behavior. Correct prior Quality run 47532572012 architecture violations by restoring scalar EventEngagementDeletion API and resolving the model within the engagement adapter. Pinned df3ad572d7f7572a4f4acece7339c767a1d72afe. Fresh CI required.

- Wave 6 Persons affiliations: delegate replacement, attach, patch, update-for-institution and both deletion selectors to Commerce; host institution lookup implements typed selection validator, host first/default primary selection and custom audit diff retained. Declare affiliations and affiliation_roles package_owned. Regression proves preserved record/role identity and dependent cleanup. Exact candidate ed9df2e67a64cb34d2376d4e81b5e590a95ae412 pinned, including the preceding PHPStan title lock correction. CI and query-count verification pending.

- Address all nine diagnostics from Quality run 47533802991: use package typed preference upsert for profile timezone sync, canonical ReferenceStatus at contribution cancellation/event approval and membership projection, normalize nullable verifier identifier, return explicit engagement removal outcomes, delegate registration deletion through the package lifecycle rather than adding a host write exception, and reject duplicate institution rows even when the first position is null. Pinned exact Commerce candidate 7703a76722f0ca40c399dedff733b99cef7b9c63. Fresh CI required.

- Wave 6 references: person deletion delegates to the package contributor-deletion guard; preserves localized validation while the package coordinates target locks with attachment. Exact Commerce candidate `341a31a1607e7b705b8be6ed727364b1a57a76cf`; CI pending.

- Exact Commerce candidate `ba82b425297e85c04264fc161992439dfc1fbc5c` adds PostgreSQL two-connection coverage for contributor attachment/deletion contention; execution pending.

- Wave 6 referrals: remove host duplicate landing state machine and stale contact checks; delegate to the canonical locked package acceptance/landing API, preserving public scalar outcomes and locale-specific UI. Declare referral tables package-owned. Exact candidate `d60a370d7d6c83cd7df1ddbc7440c0ea0132bf89` pinned; runtime validation pending.

- Wave 6 Addressing: Directory and Organization primary-address persistence/clear now delegate to the package atomic writer; host region validation, hidden-field retention, assignment selection and donation-country policy remain. Shared-address edits are rejected, clearing only detaches the selected primary and preserves remaining links. Removed three direct-write architecture exceptions. Exact Commerce candidate `6f9c1ff96ef463cd058e7c9e2ee5078f49c7dbe5` pinned; runtime validation pending.

- Implement the host verified-contact reader and bind it explicitly. Both referral acceptance and landing now use the same package state machine; email/phone verification columns are read exclusively by the Ilmu360 integration, not Commerce. Pin corrected Commerce candidate `d317dd3ce79ebb1b1227f9bb6784a46bf657d488`.

- Pin Commerce `75f94f761be769d8ebb246e44cd0cfc53dbe5f90` with the shared seat-map reservation guard for attachment, layout changes and explicit deletion. Full exact-candidate CI pending; remaining Wave 4 ticket dependency, transfer and model cascade constraints, and Wave 5 admission/attendance extraction remain open.

- Wave 5: staff attendance recording and clearing delegate to the package typed action and status enum; Ilmu360 retains authorization, translated UI state and participation attribution reversal in the enclosing transaction. Pass resolution shared with staff check-in and event locked before participant/registration. Remove duplicate attendance-log writer and host pass helper; retain narrow account-link lifecycle writer. Pinned Commerce `246acf22fcfa951967e8450a60ccdf98d360768e`. Exact-candidate CI and caller/lock-order verification pending.

- Wave 5: admission authoring now delegates canonical event/occurrence policy, seat-map, section, seat and ticket-option writes to Commerce. Retain the form-specific major-unit price normalization only. Remove stale seat-map and admission write declarations; package owns the four seating-related resources. Staff check-in now uses the scalar injected pass lookup contract. Pin exact Commerce candidate `3c6deb20941f58864fc88e8342afd66b8509afd9`. Regression execution and full CI pending.

- Pin Commerce `ca3c5afd567d5d672ae7f613ccc6c8fd6fcb667b` with ticket-reference protection for seating lifecycle, restrictive base FK and atomic descendant deletion. Migration rebuild and exact-candidate CI pending.

- Wave 5: offline issue/confirmation and settlement now delegate to Commerce. Ilmu360 retains scalar actor resolution, host permissions, explicit global order context, and unattributed participation recording inside the creation transaction. UI consumes the canonical payment-method enum. Removed local offline payment enum and writer declarations; pinned Commerce `453e6c3dfd9cab21002131aabe81e0c66fc2efb1`. Exact CI pending.

- Follow-up: add end-to-end complimentary admission regression (zero order total, no payment row, confirmed registration, pass issuance, inventory consumption); pin Commerce 4cf673660aa454b052f2156461dfc308997963fd. CI pending.

- Removed the two stale architecture exceptions for offline order metadata and ticket seating-option writes. Pinned Commerce `6cbd87e82dd3b699d4316d7b1a82b4ed6faf094c` with explicit seat-map transfer and replay-safe event admission configuration. Fresh CI pending.

- Offline admission caller supplies a mandatory request UUID; Livewire locks it and rotates only after successful issuance. Consumer passes an HMAC of stable agreement/identity evidence (excludes fresh timestamp and ciphertext) and resolves the conditionally bound public service. Added replay and conflicting-input regression, updated exact known callers. Pin Commerce `73f3ccbebd40169019d3fe20db4284ae215e8ad4`. Exact CI pending.

- Extended offline admission replay coverage through registration completion; the same request must preserve the completed lifecycle and existing receipt. Pinned Commerce `94676f61f655371c2a6bf7e8959d9ad8844f9ff0`, including stale seat attachment protection and dedicated PostgreSQL contention coverage. CI pending.

- Wave 4: pinned Commerce `a8edee4ccec5198ced556b8b67c3d8cd42637ae5` with canonical direct/explicit map deletion protection, ticket-reference and reservation-history enforcement even when owner scoping is disabled, persisted-host locking on map save, and aligned cascade regressions. Exact candidate CI remains pending. Earlier sibling lockfile review identified asah (Events, Communications, Addressing, Seating, Ticketing and Orders) and duniamedia (Persons and Addressing) as the primary downstream caller-audit targets for Waves 2–6.

- Wave 7: Commerce `a8edee4c` passed static quality and dedicated PostgreSQL concurrency, including the new admission hold/detach race. Pin `0c007bc0c435363d7860d3e5416c59fdcca7d419`, which adds a separate Composer installation/boot gate with Orders, Cart, Checkout and Affiliates absent, plus explicit fail-on-skipped engagement and references concurrency runs. Targeted exact-ref sibling source audit identified no changed-contract caller in 30 Asah and 15 DuniaMedia files; exhaustive caller review and full CI remain outstanding.

- CI follow-up: corrected moderation reference status comparison to the package enum (including tooltip), invitation lifecycle test now fakes only queued notifications rather than replacing the already-resolved notification dispatcher, and two affiliate trust-boundary assertions use the canonical package exceptions without weakening rollback/identity assertions. Pin Commerce `3ddfae7d4c9285fe22cf915915516099d4ec20f6`. Full CI pending.

- Late shard follow-up: resolve notification dispatcher at delivery using AnonymousNotifiable rather than retaining a boot-time dispatcher; restore standard notification fake and assert canonical delivery. Migrate remaining stale ownership/status action test callers to MembershipCommands and TransitionReferenceStatus, and assert reference enum cases in admin API tests. Pin Commerce `02929fcf218856533156b5e4fd33a6e57258e6dd` with corrected split database migration order. Verification pending.

- Wave 4: pinned upstream direct seat/section history protection, removal of destructive reservation-cleanup APIs, strict direct deletion owner scope and bidirectional PostgreSQL contention coverage. Wave 5: use typed offline participant input and payment state; replace per-request transaction Closure with a host-bound scalar recorder integration retaining participation attribution. Added recorder-failure rollback and same-request retry regression. Exact Commerce candidate `0fa1b95cc1805d3383ae92e1b7fc65ae57c6d4ee`. CI pending; latest preceding style-bot head required Actions approval, this commit retriggers the consumer checks.

- Wave 0/7: executable exact-ref caller inventory now runs on Commerce pin changes or manual Quality dispatch. Scans tracked PHP/config sources in both candidate repositories and fetches each of Asah, DuniaMedia, Rizq and Promise main at an exact recorded SHA; uploads source-line matches, package-lock dependency inventory and retired contract references. Retired symbols fail the job, while all remaining matches require semantic review. Added a fresh isolated PostgreSQL 19 application migration and catalog assertion gate for the extracted pending invitation/application, single-owner and seating uniqueness constraints and the intentional restrictive venue/seat-section references. No production database is touched. These new gates require CI execution. Previous Commerce `02929fcf` passed all static checks; dedicated PostgreSQL logs also show the Engagement (12 tests, 82 assertions) and References (2 tests, 18 assertions) suites passed before the run was superseded. The isolated install was cancelled before proof.

### Final race and audit coverage

Commerce is pinned to `7642e5022dd4896d93658996f9c494751b91972c`, adding PostgreSQL person, communication, addressing and referral contention coverage. The caller inventory derives symbols from the exact Commerce baseline diff, in addition to the explicit changed-method inventory, and distinguishes retired app names from canonical package names. Schema assertions now use the effective configured owner role and exact partial-index key/predicate. All new acceptance checks require execution on the synchronized heads.

### Runtime verification corrections

- Quality 47550348007 passed PHPStan, Pint, Rector and Chromium smoke. Corrected stale registration API test callers and writer assertions, canonical enum/exception expectations, system-managed email test fixtures, configured seat-section FK name and the schema workflow shell quoting. Exact caller inventory, schema rebuild and full runtime checks must pass on the synchronized candidate.
- Removed the obsolete direct owner-demotion admin command and replacement-role controls, retaining read-only ownership visibility. The package rejects ordinary owner demotion; the UI must not offer or report success for that prohibited operation. Test now asserts the command is absent and existing owners remain intact.
- Pin Commerce `d809cc0502aec94be3dd677832e1aa8bd8e9ae52` with strict routing/inbox restoration coverage. No owner-protection or credential-exclusion requirement was weakened.

- Merge refactor `9f02c18aefb0dd009fa1b7c59b9e17dcdb51c0a2` (PR #11 CI optimizations). Preserve all 18 balanced shards, renderer partition, dependency/source caches, PostgreSQL tmpfs verification, and exact-ref extraction caller/schema gates. Retain the style-bot correction; merged candidate requires fresh CI.

- Pin synchronized Commerce `51b6a5ef964cfa5a3bf31adeaf6cd9621728a0d4`, which includes current main CI optimizations and preserves all extraction verification suites.

### Final audit follow-up

- Quality 47610498799 on 710b70e1 passed all 18 shards and targeted integration, including authenticated Composer audit and production-only install, with only Rector's chained-expect formatting failure. Apply exact dry-run diff. Pin Commerce d3c2e78f92935e1f252f14bcc964d860d6c7a774.
- Account restoration already executes lifecycle contributors and global Authz restoration inside the outer database transaction with explicit global owner context (HasUserRestoration); scoped roles are restored by MembershipAccountLifecycleContributor. Add local contributor transaction to preserve atomicity for standalone calls. Existing tests cover scoped-role restoration and conflicting replacement owner rollback.
- Make cross-repository inventory opt-in via extraction-audit PR label, with baseline derived from exact target branch pin; ordinary Commerce bumps retain namespace/architecture checks without cloning siblings. Restore script executable permissions. Preserve PostgreSQL 19 exact-major gate, fresh base migrations, and full audit ledgers for handover. Deployment requires a fresh schema rebuild; no destructive deployment action authorized or performed.

- Hard cut only: base migrations are authoritative; no forward reconciliation migrations, legacy data conversion, compatibility aliases, fallback role restoration, or backfills. Reject membership snapshots with missing or invalid roles atomically. Fresh PostgreSQL 19 database required before deployment; no destructive operations performed. Pin Commerce 617fb401eefe11b32af747db363705cf9b9a7150 with PHPStan list-contract correction.

- User approved database rule correction: prohibit foreign keys and referential cascades; permit business unique indexes. Schema verification now rejects foreign keys on the two affected tables, retains all owner/invitation uniqueness checks, and pins upstream 76d2250617ea5ecc52cee9dc0c2aab18f6755ba6. No forward migrations, backfill or legacy path.

- Synchronized refactor after PR #12 while preserving all 18 shards and automatic worker detection. Commerce candidate 179c8377c9b3b43952d89e352f09445e585010af includes PR #87 consolidation plus extraction-specific regressions. No FK constraints; fresh verification required.

- Exact head bc814eec passed Quality 47624846123 (28 successful, 1 skipped). Updated Commerce pin to afe61b18600e9ed6e350a25a1e6aedc46a7c6b53 after upstream architecture fixes, corrected concurrency fixture and latest main sync. Full consumer verification required on this new revision.
