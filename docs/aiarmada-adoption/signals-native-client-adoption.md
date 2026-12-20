# Native Signals client adoption — proposed implementation

Status: Commerce #127 merged after exact-head backend and native SDK verification; final downstream verification in progress. Ilmu360 is the sole application in scope; no maintained Expo/iOS/Android source is present in this checkout. Includes prerequisite [Ilmu360 #31](https://github.com/AIArmada/ilmu360/pull/31). Upstream: [Commerce #127](https://github.com/AIArmada/commerce/pull/127), workstreams S1–S5. The backend pins the actual merged immutable Commerce source. Native fixture artifacts are verified; no SDK registry publication or deployment approval is asserted.

## Boundary and release order

Ilmu360 owns authentication, consent preferences and purpose decisions, business event definitions, screen/navigation integration and product-specific insights. Commerce owns SDK distribution, transport, encrypted storage, receipt processing, consent enforcement, identity association, canonical catalog and general analytics/reporting.

Merge upstream implementation only after its exact-head gates and package-consumption checks pass. The base is temporarily refactor so the existing Quality workflow runs; #31 remains a mandatory merge prerequisite. Resolve all Commerce packages from the current commerce `main` HEAD verified by `scripts/verify-commerce-source.sh`, regenerate the Composer lock using the native dependency workflow when package metadata changed, and verify installed source parity against that resolved revision. Do not manually fabricate dist references. No compatibility, legacy, backfill, leftovers, alternate collector or transition migration.

## Downstream workstreams

### D1 — Install the canonical SDK (requires S1)

No native Expo/iOS/Android application is present in the Ilmu360 repository at the inspected head. Do not integrate or depend on the retired MajlisIlmu repository. The Commerce SDK is verified in its own native consumer fixture, and Ilmu360 owns the consent and business-event backend. Actual installation, navigation instrumentation and application-specific device acceptance become applicable when maintained Ilmu360 native source exists. Do not create an unrelated application or claim its runtime has been verified.

Acceptance now: Commerce SDK package/fixture tests and Ilmu360 canonical endpoint integration, with no obsolete collector references. Application-specific install and device checks are not applicable until Ilmu360 native source exists.

### D2 — Adopt native consent lifecycle (requires S2)

Replace the host revision read-through-request-attribute adapter with the public Commerce grant descriptor or revision API. Replace logout's unconditional withdrawal with the native existing-grant/no-create operation. Remove obsolete adapter code and use the existing host authentication transaction boundary, keeping token revocation and grant withdrawal ordered under a per-bearer lock. Guest consent remains explicitly authorized and isolated from bearer sessions. SDK transition must stop local delivery, revoke server grant, clear buffer, rotate anonymous/session identifiers and require explicit new consent before collection. No account linkage implied by authentication. Handle logout without client headers, expired sessions and all account-token revocation paths (including bulk/admin/password reset) according to host policy; do not allow a cached authenticated request to regrant after token deletion.

Acceptance: unconsented bearer logout creates no Signals consent row; valid logout revokes only that session; other device remains authorized; cross-bearer/guest handle rejected; real concurrent logout/renewal and ingestion/withdrawal tests; stale token/revision denied; offline switch remains disabled; no new unconsented collection.

### D3 — Explicit multi-device identity (requires S3)

Do not enable automatic identity linking. Add a separate explicit identity-linkage choice and server-authenticated authority only after Commerce supports independent device grants; use the native IdentityLinkAdministration contract for account reference proof. No client-supplied external account ID trusted. Preserve guest anonymity and property/owner boundaries. Verify withdrawal of a single device does not expose historical or other-account activity.

Acceptance: two devices for same user, distinct users on one device, token expiry, account switch, denial/withdrawal, separate analytics-only grant, stale receipt, exports and reporting. The explicit authenticated opt-in uses the merged Commerce implementation. Upstream identity/race and native simulator verification passed; deployment remains subject to final downstream verification.

### D4 — Adopt native catalog extension (requires S4)

Replace the local SignalSchemaRegistry/config merge adapter with the public upstream registration API. Keep the 36 product definitions feature-owned and typed; no duplicate list or parallel validation. Resolve any event-specific property sensitivity by reviewing actual producers. Declare only intended client-visible interaction events in the browser/native catalog; server-confirmed outcomes remain trusted-source only. Minimize discovery at the producer: only known filter names, interaction type, surface and result count are emitted; never persist raw search text, filter values, coordinates or saved-search IDs. Generate typed client contracts from the canonical definitions, not manually copied enums. Use Commerce property resolution contracts where the host currently queries Signals models for generic property lookup.

Acceptance: all existing product producers pass typed/source validation; undeclared sensitive fields rejected; conflicting definition fails boot; config-cache/queue parity; native and browser catalog tests; no old registry/collector leftovers.

### D5 — Native lifecycle and Filament decision support (requires S5)

Use the SDK's available screen, launch, install, deepLink, network, foreground/background and error APIs, including optional safe automated lifecycle hooks. Retain Ilmu360 navigation and explicit product instrumentation; do not duplicate network/transport. Use Commerce native Filament Signals for platform breakdowns, explorer, dashboards, exports and data health. Keep only product-specific insights that Commerce cannot generically represent; propose reusable enhancements upstream rather than build duplicate reporting.

Acceptance: actual consented mobile events pass the durable inbox into sessions/projections and native Filament reports; platform, version, screens, funnel and data-health filters work; user withdrawal invalidates affected exports; no stale or duplicated events. Verify the Commerce native fixture separately; do not present backend HTTP simulation as an Ilmu360 native-device result.

## Gates

- [x] #31 completed and merged (`1cb869d3d4e65d4b5d0792def86ce3b70020785d`); [Quality 49107706055](https://github.com/AIArmada/ilmu360/actions/runs/49107706055) passed at `a77e79c6`, including all 12 shards and reconciliation.
- [ ] Commerce #127 implemented and exact source/version verified.
- [ ] D1–D5 backend and generic SDK obligations verified; future application-specific native integration marked not applicable until Ilmu360 native source exists.
- [ ] No migration/backfill/compatibility additions in host; any unavoidable upstream schema change obeys owning base migrations.
- [ ] Independent adversarial review of consent and identity races; full exact-head CI, Commerce native fixture evidence, source parity and Filament runtime verification. Ilmu360-specific native application checks are deferred until its source exists.

## Implementation checkpoint

- Commerce merged revision: `f2859f025b9e19bf7e388f5249caab116c7f58a1` (squash of verified `64299555e124246da3eb11634afd5b4af41f1c43`, identical Git tree). [Backend CI](https://github.com/AIArmada/commerce/actions/runs/49119780512) and [Android/iPhone/iPad native runtime](https://github.com/AIArmada/commerce/actions/runs/49119780484) passed. This pin requires full downstream Quality and Composer lock regeneration proof; no registry publication or Ilmu360 native client installation is asserted.
- Native consent grant and revision use the Commerce API; single and bulk token revocations share the host token lock and transaction with owner-scoped subject withdrawal, including inactive properties. Explicit denial uses the same native withdrawal boundary and remains available when the configured property is inactive; grants and renewals still require the active property and a property-bound handle. No-create withdrawal is covered by regression tests. Both password-reset persistence paths revoke every existing Sanctum bearer and withdraw its mobile grant in the same account-locked transaction; new tokens require fresh authentication.
- Identity choice defaults to analytics-only. An explicit authenticated opt-in derives the account reference from the host user and links only its grant-local anonymous identity. Independent devices retain independent grants. Permission transitions require fresh client identifiers.
- Feature-owned declarations register directly with the native catalog; the old local registry and contributor contract are removed. Product-specific property redaction remains application-owned.
- Analytics schemas and producers exclude private notification IDs/action URLs and moderator account IDs. Operational moderation and inbox records are unchanged. Trusted host events retain route templates rather than raw URLs/referrers or concrete private resource IDs in paths. Discovery emits aggregate filter names only, including zero-value filter presence, without transmitting precise location or private query content.
- #31 merged into refactor after full exact-head Quality. #37 inherits that prerequisite and must not merge against an unreleased Commerce revision.
- D5: remove duplicate host client breakdowns and recent-event display; retain only the discovery/moderation scorecard, with permission-gated native dashboard, explorer, mobile screen and data-health links. Discovery sample is restricted to relevant event names; moderation uses positive elapsed minutes. Integration tests exercise actual host consent, durable processing, native admin reporting, generated export invalidation and scorecard semantics.
- The retired MajlisIlmu app is expressly out of scope. The inspected Ilmu360 tree is Laravel/Vite only; actual native-client adoption is not an active gate. Commerce SDK fixture verification and Ilmu360 exact-head backend CI remain mandatory.

- Native client activity and version presets replace the removed generic host breakdowns. Trusted product events use the canonical `client_origin`, `client_platform`, `client_family`, `client_transport`, `app_version` and `app_build` dimensions. Unsupported origin hints are ignored and version/build markers are bounded. Client name is an optional header-only bounded ASCII label; query-supplied names and invalid labels are not recorded. Blank consent-handle headers are equivalent to omission; non-empty invalid handles fail closed. Identity-linkage denial returns 403 and rolls back consent changes. The moderation scorecard samples at most its configured limit (hard-capped at 5,000) of nonnegative submission-to-publication durations for events published in the requested reporting window. Tests exercise native explorer and live activity in place of the obsolete cached host event list.
