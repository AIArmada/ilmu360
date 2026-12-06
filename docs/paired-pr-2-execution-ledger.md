# Paired PR 2 execution ledger

Temporary tracking for the complete implementation contract in this branch's pull request description. Remove before final merge.

- Baseline: initial head 3886c8ca670d97b30bf997dd3c0dee51e7971ab6; creation base 32aa266a135bbb142e5c92c5ca0d0751fb0e008b. #17 merged at af85e91a12513eb6ff457714af1aeba9055876c5; #18 open at 3cd1002ca892f10bddfaaea7813a44f73e41dae0. Final synchronization pending.
- W4-I2 partial: AppQuietHoursResolver now delegates immutable time-window evaluation to Commerce Data/QuietHoursWindow. Retains host recipient lookup and missing preference handling; rejects non-Eloquent morph classes before attempting queries. Replaced the duplicated local clock calculation; boundary and persisted-preference API regression added in tests/Feature/NotificationQuietHoursTest.php. Host Pest execution pending.
- Candidate pin: dbc8e363775cb14fe92aeda5f74c48f09c8ddd9b (Commerce #100 quiet-hours implementation), replacing initial pin 6b3fa6c8449ddd85777cf25f608c59c39006f6ec. Must synchronize latest bases and #99/#18 before final acceptance.
- W4-I1 and remaining W4-I2: delivery service orchestration, typed exact-owner preference reads, precedence, query counts and integration verification pending. #18 touches preference writes and provider; avoid duplicated changes.
- Wave 5: all remaining implementation and verification pending.
- Exact-head verification and dependency synchronization: pending. Do not mark any wave complete.

- W4-I2 second batch: adopt typed exact-key preference reads for channel/base/family and quiet hours; family rule includes scope_type, normalized recipient morph, and exact owner. Consolidate recipient resolution across consent/preference/quiet-hours; no cached decisions or alternate read fallback. Honor explicit quiet-hours timezone first. Added persisted preference regression with class and morph references, disabled family, channel veto and updates. Pin 94942e1998f91672f85bd805ae413d6bbc55c5f3; test execution pending. #18 open at 9ae74133e2b597e4b10344513555189571e2e0f1.

- W5-I5 first batch: EnsureEventTaxonomyTermAction keeps the host vocabulary and empty-slug behavior, delegates shared taxonomy/term persistence to Commerce; removed its host writer registrations and obsolete writer declarations for SyncEventClassificationsAction (already delegates). Existing term-domain mapping remains a host writer pending deeper extraction. Candidate pin 5643e507eb1ed3ecf13a8946012ff1f9bc2dba6d. CI pending.

- W5-I5 second batch: event/occurrence/session prayer time expression writes now use the Commerce exact-scope writer; host supplies prayer provenance and timing vocabulary, no direct expression persistence. Standalone schedule uses the event connection for atomic schedule/expression changes. Removed host time-expression writer registrations and marked package ownership; source-based tests already exercise host prayer submission flows; new Commerce scope/provenance/veto tests committed. Candidate pin 7506d74743777cbd8fa8ad110f28e8dc23e96bbc. All exact-head verification pending.

- W4-I1: host managed notification delivery now delegates adoption/redrive, snapshot, cancellation and external resolution to Commerce ManagedNotificationLifecycle. Local account resolution, message construction, staff/system authorization and host audit key remain here. Existing host DTOs remain distinct API boundary mappings for consumers. Commerce pin 4e3421664d7c5f9ea21174cf7f042feca2e98888. Tests and exact-head CI pending.

- W5-I2: staff participant check-in now authorizes locally, delegates exact-scope identity, absence correction and check-in to Commerce RecordParticipantCheckInAction, records ShareTracking attribution only for created results in the same event transaction. Self check-in uses actual event connection and root lock, consumes typed attendance result without redundant model reread. Pin 95757f725628c049486e833885ded3bc915c4b0f. Targeted regressions and CI pending.

- CI remediation: applied actual Rector/PHPStan/Pint findings from run 47690771761; no suppression or workflow changes. Full rerun required.

- W5-I5: event projection hook, occurrence and session submission details delegate links/audiences/profile persistence to canonical Commerce scoped content writer. Host maps field/vocabulary and binds trusted saved-event owner context. New-event/session and schedule review submission creation delegates to canonical governance action. Removed retired writer declarations. Pin cff420ffea9e9dc06a75283847465b3127029dee. Locations/references and remaining Events writers plus full verification still open.

- W5-I5: submission location writes use existing Commerce locations action with scoped typed selections; institution resolution remains host policy. SubmissionRelationSync now maps validated reference IDs to canonical exact-scope reference writer, preserves event-level media-only empty-input no-op. Removed retired registrations; event-level audited association sync and deletion remain to assess. Pin 6633ffa7c1b6d133fbfa2fa6379e23a5cc1e80d5. Tests pending.

- W5-I1: paid checkout now uses Commerce generic typed cart preparation and Checkout-owned intent freezing; host retains locked public registration eligibility, account resolution, localized billing and affiliate/share attribution capture. Strict full-intent fingerprint replaces event/ticket-only replay; unfinished live carts are protected from a new submit. Removed duplicate checkout guard, normalization and direct session persistence methods. Pin b7fd39c89fc4821301b736826f0bada5a7a2df6a. Integration tests and full verification pending.

- W5-I3: host commission adapters delegate to optional Events actions. Deferred reversal still writes the existing exact registration/conversion/order effect receipt; existing feature tests remain. Pin updated to 04c68e94723e2bdaa582d12bc3e9404455ba8167. Verification pending.

- W5-I4/I6: strict canonical pricing default adopted; documented domain combinations and full operational/editorial transition comparison in docs/event-commerce-lifecycle-boundary.md. Retain genuinely distinct host moderation workflow and effects; no state aliases or fallback. Pin 8ef854cc9ccfd4635605fcf93dffad9de04c3488. Verification pending.

- Base sync: three-way recursive tree comparison of creation base 32aa266a135bbb142e5c92c5ca0d0751fb0e008b, target af85e91a12513eb6ff457714af1aeba9055876c5, and branch fe02e8a9a270cd3e08d99936cd71bd7322b26286 found 53 target changes and zero overlapping divergent changes. Adopted all target changes with actual merge parents. Paired Commerce pin d3c4cac8318ea1ea87e48d0d7c14b7c37f37a192. #18 remains unmerged; final dependency synchronization still pending.
