# Native Signals client adoption — proposed implementation

Status: implementation in progress; native source and release verification outstanding. Includes prerequisite [Ilmu360 #31](https://github.com/AIArmada/ilmu360/pull/31). Upstream: [Commerce #127](https://github.com/AIArmada/commerce/pull/127), workstreams S1–S5. The backend pins an immutable Commerce PR candidate for integration CI only; it is not a released SDK or production approval.

## Boundary and release order

Ilmu360 owns authentication, consent preferences and purpose decisions, business event definitions, screen/navigation integration and product-specific insights. Commerce owns SDK distribution, transport, encrypted storage, receipt processing, consent enforcement, identity association, canonical catalog and general analytics/reporting.

Merge upstream implementation only after its exact-head gates and package-consumption checks pass. The base is temporarily refactor so the existing Quality workflow runs; #31 remains a mandatory merge prerequisite. Pin all Commerce packages to the actual verified upstream revision, regenerate the Composer lock using the native dependency workflow, verify .github/commerce-revision and installed source parity. Do not manually fabricate dist references or install from mutable branches. No compatibility, legacy, backfill, leftovers, alternate collector or transition migration.

## Downstream workstreams

### D1 — Install the canonical SDK (requires S1)

The maintained native application is [AIArmada/majlisilmu-app](https://github.com/AIArmada/majlisilmu-app), inspected at master commit `e4669ef94cb36659d4ad3fb7e502c20bcba3dc94`. It uses Expo 55 / React Native 0.83; the candidate SDK currently declares Expo 58. Resolve and verify a native runtime and immutable SDK artifact before installation; do not bypass peer constraints or manually fabricate a lockfile. Install the immutable upstream SDK artifact with lockfile and integrity verification; remove custom transport, queue, batching and retry code rather than wrap it. Use the host consent endpoint and canonical batch endpoint returned by the consent response. Configure native encrypted storage/SQLCipher and secure credential handling. The host owns product-specific screen IDs and event calls.

Acceptance: clean install, typecheck, real iOS/Android builds, offline/restart/retry, stable idempotency, durable receipts, no secret persistence, and no obsolete collector references in source, docs or routes.

### D2 — Adopt native consent lifecycle (requires S2)

Replace the host revision read-through-request-attribute adapter with the public Commerce grant descriptor or revision API. Replace logout's unconditional withdrawal with the native existing-grant/no-create operation. Remove obsolete adapter code and use the existing host authentication transaction boundary, keeping token revocation and grant withdrawal ordered under a per-bearer lock. Guest consent remains explicitly authorized and isolated from bearer sessions. SDK transition must stop local delivery, revoke server grant, clear buffer, rotate anonymous/session identifiers and require explicit new consent before collection. No account linkage implied by authentication. Handle logout without client headers, expired sessions and all account-token revocation paths (including bulk/admin/password reset) according to host policy; do not allow a cached authenticated request to regrant after token deletion.

Acceptance: unconsented bearer logout creates no Signals consent row; valid logout revokes only that session; other device remains authorized; cross-bearer/guest handle rejected; real concurrent logout/renewal and ingestion/withdrawal tests; stale token/revision denied; offline switch remains disabled; no new unconsented collection.

### D3 — Explicit multi-device identity (requires S3)

Do not enable automatic identity linking. Add a separate explicit identity-linkage choice and server-authenticated authority only after Commerce supports independent device grants; use the native IdentityLinkAdministration contract for account reference proof. No client-supplied external account ID trusted. Preserve guest anonymity and property/owner boundaries. Verify withdrawal of a single device does not expose historical or other-account activity.

Acceptance: two devices for same user, distinct users on one device, token expiry, account switch, denial/withdrawal, separate analytics-only grant, stale receipt, exports and reporting. The explicit authenticated opt-in uses the Commerce candidate; deployment remains blocked until independent identity/race and native client verification pass.

### D4 — Adopt native catalog extension (requires S4)

Replace the local SignalSchemaRegistry/config merge adapter with the public upstream registration API. Keep the 36 product definitions feature-owned and typed; no duplicate list or parallel validation. Resolve any event-specific property sensitivity by reviewing actual producers. Declare only intended client-visible interaction events in the browser/native catalog; server-confirmed outcomes remain trusted-source only. Keep any genuinely host-specific search redaction at the host boundary. Generate typed client contracts from the canonical definitions, not manually copied enums. Use Commerce property resolution contracts where the host currently queries Signals models for generic property lookup.

Acceptance: all existing product producers pass typed/source validation; undeclared sensitive fields rejected; conflicting definition fails boot; config-cache/queue parity; native and browser catalog tests; no old registry/collector leftovers.

### D5 — Native lifecycle and Filament decision support (requires S5)

Use the SDK's available screen, launch, install, deepLink, network, foreground/background and error APIs, including optional safe automated lifecycle hooks. Retain Ilmu360 navigation and explicit product instrumentation; do not duplicate network/transport. Use Commerce native Filament Signals for platform breakdowns, explorer, dashboards, exports and data health. Keep only product-specific insights that Commerce cannot generically represent; propose reusable enhancements upstream rather than build duplicate reporting.

Acceptance: actual consented mobile events pass the durable inbox into sessions/projections and native Filament reports; platform, version, screens, funnel and data-health filters work; user withdrawal invalidates affected exports; no stale or duplicated events. Verify real native devices, not just HTTP simulation.

## Gates

- [ ] #31 completed and merged with exact-head static, Rector, Pint and runtime CI.
- [ ] Commerce #127 implemented and exact source/version verified.
- [ ] D1–D5 completed or explicitly blocked by an external dependency; no unimplemented item marked done.
- [ ] No migration/backfill/compatibility additions in host; any unavoidable upstream schema change obeys owning base migrations.
- [ ] Independent adversarial review of consent and identity races; full exact-head CI, actual native build/device evidence, source parity and Filament runtime verification.

## Implementation checkpoint

- Commerce integration candidate: `70201395315b42732d1e6fe7086b404409f8edd5`. This pin is for exact-source backend verification; no registry package has been published or installed in the actual mobile app.
- Native consent grant and revision use the Commerce API; single and bulk token revocations share the host token lock and transaction with owner-scoped subject withdrawal, including inactive properties. Explicit denial uses the same native withdrawal boundary and remains available when the configured property is inactive; grants and renewals still require the active property and a property-bound handle. No-create withdrawal is covered by regression tests.
- Identity choice defaults to analytics-only. An explicit authenticated opt-in derives the account reference from the host user and links only its grant-local anonymous identity. Independent devices retain independent grants. Permission transitions require fresh client identifiers.
- Feature-owned declarations register directly with the native catalog; the old local registry and contributor contract are removed. Product-specific property redaction remains application-owned.
- #31 prerequisite backend Quality run 49104788172 passed all 12 runtime shards and static/format checks. #37 includes those changes while its base is refactor for CI. Do not merge #37 before the prerequisite or against an unreleased Commerce revision.
- Actual native source has been located; release approval, compatible native dependency resolution, native build access, SDK installation, native-device proof, and full exact-head CI are outstanding. Do not infer device certification from a fixture or HTTP test.
