# Wave 1 audit coverage and reconciliation report

Reviewed revision `b24c4fcc33ca76f957cae4dc9747b2e297020ce1`, verified against draft PR #8. Target `refactor` at `576cd87ad27a7dfa0586fe964b3e1c6f52c8ca8e`. All modifications remain strictly inside `docs/pr8-audit/` — zero production source, test, migration, or configuration files were modified during Wave 1. All 5,072 baseline paths exist and match their recorded baseline blobs. The historical 370 changed source paths and 68 remediation entries remain intact and reconciled.

## Final Wave 1 coverage

| Inventory | Reviewed | In progress | Pending | Excluded | Total |
|---|---:|---:|---:|---:|---:|
| SOURCE | 2322 | 0 | 0 | 0 | 2322 |
| RUNTIME_OR_CONFIG | 559 | 0 | 0 | 0 | 559 |
| TEST | 672 | 0 | 0 | 0 | 672 |
| ASSET | 0 | 0 | 0 | 427 | 427 |
| CONTEXT | 0 | 0 | 0 | 1092 | 1092 |
| All tracked paths | 3553 | 0 | 0 | 1519 | 5072 |

**68 confirmed specifications** are held in [IMPLEMENTATION_QUEUE.md](IMPLEMENTATION_QUEUE.md) (awaiting owner authorization for Wave 2):
- **2 Critical** (`A14-001`, `A03-012`)
- **11 High** (`A01-001`, `A02-001`, `A03-001`, `A03-004`, `A03-005`, `A03-010`, `A03-011`, `A04-008`, `A10-003`, `A12-002`, `A12-003`)
- **51 Medium**
- **4 Low** (`A03-008`, `A03-018`, `A09-005`, `A12-001`)

All categories were inventoried. Prior source-review dispositions are retained; 30 explicitly unfinished rows were reopened and subsequently re-reviewed at matching baseline blobs during Wave 1.5. Recorded coverage is not exhaustive independent certification. The 1,519 `NOT_APPLICABLE` dispositions cover 427 static image/font/SVG assets and 1,092 non-runtime Markdown documentation, agent-context, and editor metadata files.

## Feature coverage (recorded dispositions; reopened entries reconciled)

| Feature | Reviewed | In progress | Pending | Total |
|---|---:|---:|---:|---:|
| Ai | 35 | 0 | 0 | 35 |
| Communications | 85 | 0 | 0 | 85 |
| Community | 17 | 0 | 0 | 17 |
| Contributions | 91 | 0 | 0 | 91 |
| Discovery | 38 | 0 | 0 | 38 |
| DonationChannels | 62 | 0 | 0 | 62 |
| Engagement | 45 | 0 | 0 | 45 |
| Events | 424 | 0 | 0 | 424 |
| Feedback | 36 | 0 | 0 | 36 |
| GitHubIssues | 20 | 0 | 0 | 20 |
| Identity | 109 | 0 | 0 | 109 |
| Inspirations | 25 | 0 | 0 | 25 |
| Institutions | 119 | 0 | 0 | 119 |
| Mcp | 24 | 0 | 0 | 24 |
| Membership | 87 | 0 | 0 | 87 |
| Moderation | 8 | 0 | 0 | 8 |
| Organizations | 25 | 0 | 0 | 25 |
| Persons | 117 | 0 | 0 | 117 |
| Places | 75 | 0 | 0 | 75 |
| Prayer | 51 | 0 | 0 | 51 |
| References | 80 | 0 | 0 | 80 |
| Referrals | 13 | 0 | 0 | 13 |
| Registration | 76 | 0 | 0 | 76 |
| Reports | 59 | 0 | 0 | 59 |
| Rewards | 52 | 0 | 0 | 52 |
| SavedSearches | 31 | 0 | 0 | 31 |
| ShareTracking | 143 | 0 | 0 | 143 |
| SlugRedirects | 33 | 0 | 0 | 33 |

## Wave 1 completion summary & remaining verification blockers

- **Completed cross-boundary analyses**: Identity/Filament Authz (`A03-012`–`A03-016`), Membership (`A03-017`–`A03-018`), Registration/Refunds/OfflineAdmissions/Participants/Checkout (`A04-008`–`A04-011`), Events domain/notifications/moderation/public show (`A01-002`–`A01-004`, `A02-002`–`A02-003`), ShareTracking/Engagement (`A05-002`), Institutions/Persons (`A06-001`), DonationChannels/Places/Organizations (`A07-003`–`A07-004`), References (`A08-005`), Communications `PushChannel` (`A10-005`), Reports (`A11-001`), and `bootstrap/app.php` exception rendering (`A14-002`).
- **Remaining runtime verification blockers** (documented in [VERIFICATION.md](VERIFICATION.md)):
  - Local `vendor/` has `spatie/laravel-sluggable` 4.0.6 vs `composer.lock` 6.0.1 (`HasSlugWithUuids`), blocking local Pest, Larastan/PHPStan, and `artisan route:list` execution until CI or locked dependency sync runs in Wave 2/3.
  - Local Commerce symlink directory (`/Users/Saiffil/Herd/commerce`) is outside the connected folder boundary; Commerce contracts were audited from Ilmu360's consumer call sites against the pinned checkout `268721f7c90d090b9ff9e68dc6164db7d4d0b7c1`.
  - Operational check for `A14-001` (whether demo seeders ran on any deployed environment) and `A03-011` (whether membership evidence exists on a public disk in production) requires authorized owner environment access.

**Independent review rounds concluded. Wave 1.5 full PostgreSQL baseline passed at `81707b4`; the additional rollback regression awaits fresh CI. SQLite verification explicitly waived by the owner. Wave 2 remains locked until explicit owner authorization; unresolved external/operational gates apply to affected tickets. No merge authorization.**

### Wave 1.5 targeted source reconciliation

Re-reviewed all 30 reopened paths at `7a76c5576e9688bcb4a67e1ffd1fbec4cdd270e8`, checking current blobs against baseline hashes: agent 05 (2), agent 08 (14 including two additional Prayer entries), agent 09 (5), agent 12 (9). Each row identifies the relevant actual caller/contract or open finding. This is not an independent re-audit of the other 3,523 applicable files or runtime certification.
