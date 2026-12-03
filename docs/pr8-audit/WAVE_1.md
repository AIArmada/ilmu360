# Wave 1 audit checkpoint

Reviewed revision `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`, verified against the draft PR. Target `refactor` at `576cd87ad27a7dfa0586fe964b3e1c6f52c8ca8e`. The complete Git diff between the original source snapshot and this revision contains only tracker additions. All 5,072 baseline paths exist, and previous recorded review blobs match the current source. The baseline remains immutable. The historical 370 changed source paths and 68 remediation entries are retained.

## Coverage

| Inventory | Reviewed | In progress | Pending | Excluded | Total |
|---|---:|---:|---:|---:|---:|
| SOURCE | 271 | 122 | 1929 | 0 | 2322 |
| RUNTIME_OR_CONFIG | 14 | 10 | 535 | 0 | 559 |
| TEST | 2 | 0 | 670 | 0 | 672 |
| ASSET | 0 | 0 | 18 | 409 | 427 |
| CONTEXT | 0 | 0 | 1026 | 66 | 1092 |
| All tracked paths | 287 | 132 | 4178 | 475 | 5072 |

44 confirmed specifications are held in the implementation queue, including 1 critical, 10 high, 30 medium and 3 low. This checkpoint added 26 specifications after checking them against the 68 historical remediations. The 45 direct Commerce contracts contain 13 in progress and 32 pending. Review covers application consumption of those contracts at the pinned Commerce checkout `268721f7c90d090b9ff9e68dc6164db7d4d0b7c1`.

The repository-wide screen read 3,552 source, runtime/config and test files across all 28 features. It indexed candidate write outcomes, UUID queries, authorization and owner controls, raw surfaces, query cardinality, caching, transactions, media operations, time/money and schema. Candidates still need source-level context. PHP-Parser parsed 3,132 non-Blade source/test/tool PHP files without errors. The architecture boundary checker covered all 28 manifests. Static checks do not advance file review status by themselves.

475 exclusions cover 409 signature-checked images/fonts or checked passive SVG and 66 historical Markdown files with no tracked runtime or test reference. Remaining SVG, scripts, runtime docs and test-referenced publications stay in scope.

## Feature coverage

| Feature | Reviewed | In progress | Pending | Excluded | Total |
|---|---:|---:|---:|---:|---:|
| Ai | 0 | 1 | 34 | 0 | 35 |
| Communications | 7 | 1 | 77 | 0 | 85 |
| Community | 9 | 8 | 0 | 0 | 17 |
| Contributions | 0 | 0 | 91 | 0 | 91 |
| Discovery | 0 | 5 | 33 | 0 | 38 |
| DonationChannels | 0 | 0 | 62 | 0 | 62 |
| Engagement | 0 | 0 | 45 | 0 | 45 |
| Events | 7 | 12 | 405 | 0 | 424 |
| Feedback | 0 | 0 | 36 | 0 | 36 |
| GitHubIssues | 11 | 9 | 0 | 0 | 20 |
| Identity | 93 | 9 | 7 | 0 | 109 |
| Inspirations | 13 | 12 | 0 | 0 | 25 |
| Institutions | 0 | 0 | 119 | 0 | 119 |
| Mcp | 15 | 9 | 0 | 0 | 24 |
| Membership | 22 | 1 | 64 | 0 | 87 |
| Moderation | 4 | 4 | 0 | 0 | 8 |
| Organizations | 20 | 0 | 5 | 0 | 25 |
| Persons | 0 | 0 | 117 | 0 | 117 |
| Places | 0 | 0 | 75 | 0 | 75 |
| Prayer | 5 | 2 | 44 | 0 | 51 |
| References | 0 | 0 | 80 | 0 | 80 |
| Referrals | 8 | 5 | 0 | 0 | 13 |
| Registration | 12 | 4 | 60 | 0 | 76 |
| Reports | 0 | 0 | 59 | 0 | 59 |
| Rewards | 0 | 0 | 52 | 0 | 52 |
| SavedSearches | 16 | 15 | 0 | 0 | 31 |
| ShareTracking | 0 | 2 | 141 | 0 | 143 |
| SlugRedirects | 14 | 19 | 0 | 0 | 33 |

## Cross-boundary checks completed in this checkpoint

- Identity password and Google flows, Fortify and Sanctum parity, reset broker, verify email effects and account settings contracts.
- MCP audience token issue/revoke versus HTTP credentials, Passport principal resolution, OAuth registration and diagnostic log gating.
- Registration checkout metadata, delete cascades, free and paid receipt ownership, pass access, CSV filtering and user registration history.
- Membership invitation acceptance and Commerce recipient checks, review state, private evidence handling and applicant list shapes across browser, API and MCP.
- Organization application contracts and addressing, production/local seeding, media observer timing, and public prayer preview cache cardinality within one request.
- Event ownership capture, detach and restore under configured owner scope, and Communications preference/destination persistence under the account lock.

## Open investigations

These candidates require more evidence before they become implementation tickets.

| Area | Evidence still needed |
|---|---|
| Identity restoration and Filament roles | Trace snapshot and account-state lock order across contributors. Verify resource policy, scoped grants and editor authorization on direct actions. |
| HTTP and Livewire contact updates | Confirm whether omitted fields or changes concurrent with two requests can be overwritten by stale profile state. |
| Checkout | Verify exact cart persistence and lock behavior across rollback, provider processing and retries under the pinned driver. Inspect remaining refunds and paid fulfillment. |
| Event publication and visibility | Continue A02-001 through browse, direct lookup, site cards, check-in and cached redirects. Complete event mutation schedules and scoped admissions. |
| Membership evidence | Review app-wide evidence surfaces and configured deployment storage, including review URLs and backups. Avoid reading deployed private records without scope. |
| OAuth and MCP transport | Validate batch rejection with the pinned MCP build and compare per-tool validation and throttle class coverage. |
| Public prayer preview | Trace date range and provider budget across cached/uncached requests, long-term keys, and scheduled refresh. |
| SVG and tracked documentation | Inspect 18 flagged assets and the file-serving paths. Trace published documentation and extension scripts separately from archived Markdown. |
| Deployment exposure | Source review confirms unsafe demo seeding. Whether it ran on a deployed database, which accounts it affected, and whether credentials were rotated are open. |

## Resume order

1. Resolve the Identity and Membership cross-boundary reviews listed above and check the affected real-driver regressions where the build is available.
2. Work through Events mutations, publication, registration/refunds, engagement, rewards and referrals in related action/query/entry-point groups. Start with the PENDING and IN_PROGRESS inventory rows.
3. Review directory features, Discovery, Communications, Feedback, Reports, Contributions, ShareTracking, AI, infrastructure, all Blade/JS/CLI/config/migrations, runtime documentation and their test fixtures. Use the inventory to account for every group, including groups already screened.
4. Reconcile source blobs, historical remediations and all held specifications. Schedule batches by shared file ownership for Wave 2 and retain explicit verification dependencies.

Wave 1 remains open. The recorded blockers in [VERIFICATION.md](VERIFICATION.md) affect runtime evidence. Static source review can continue. Wave 2 and Wave 3 require owner authorization.
