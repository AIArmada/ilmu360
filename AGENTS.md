<laravel-boost-guidelines>
=== .ai/addressing rules ===

# Addressing & Geography Guidelines

This application uses `aiarmada/addressing` natively. Treat the package's current migrations, models, country profiles, and actions as canonical: direct country/state/city IDs plus role-based address-area assignments. Do not invent fixed admin-area columns, aliases, or backward-compatibility shims, and never assume one country's profile maps to another's fixed columns.

## Canonical address data

| Data | Storage |
|------|---------|
| Country | `addresses.country_id` (UUID) |
| State or federal territory | `addresses.state_id` (UUID) |
| City | `addresses.city_id` (UUID, optional) |
| Administrative and postal areas | `address_area_assignments` rows (`address_id`, `address_area_id`, `role`, `is_primary`, `metadata`) |

Use `Address::areaAssignments()`, `AddressAreaAssignment`, `AddressLocationData::areaAssignments`, `SyncAddressAreaAssignmentsAction`, and the configured `CountryAddressProfile`.

For Malaysia, the profile defines roles such as `administrative_division`, `administrative_district`, `administrative_subdivision`, and `postal_locality`. The selected state remains `state_id`; an address-area assignment is not a substitute for the state relation.

Denormalized text and provider/navigation fields may also be stored when useful: `line1`, `line2`, `postcode`, `state`, `city`, `country`, `country_code`, and the package's geo/provider fields.

## Form and validation

Use the package's country → state → optional city flow, then the area roles from the selected country's profile. Resolve options via package profile/provider APIs and persist via `SyncAddressAreaAssignmentsAction`; do not duplicate hierarchy rules in callers.

## Forbidden legacy keys

- Fixed `admin_area_1_id` through `admin_area_4_id` columns.
- Form-only aliases such as `state_area_id`.
- Removed geography keys/relations: `district_id`, `subdistrict_id`, `district()`, `subdistrict()`, `stateArea()`, `districtArea()`, `subdistrictArea()`.
- Integer geography tables or integer geography foreign keys.
- Dual API keys or caller-side remapping of obsolete keys.

`area_assignments`, `areaAssignments`, `AddressAreaAssignment`, and configured role names are current package APIs, not legacy consumers.

## Seed and import

- Countries, states, cities, geographies, and postal codes: the bundled `AIArmada\Addressing\Database\Seeders\AddressingSeeder` (via `DatabaseSeeder` or `php artisan db:seed --class='AIArmada\Addressing\Database\Seeders\AddressingSeeder'`). Piecemeal: `php artisan address:seed-geographies`, `php artisan address:seed-postal-codes`.
- Administrative/postal areas: import `address_areas` through package/import actions, then sync role-based assignments.

## Snapshots

Historical moments use `AddressSnapshot` or event-location snapshots; do not point historical records at mutable live address state.

## Verification

```bash
# Application code must not use removed fixed-column or legacy geography APIs.
rg -n "admin_area_[1-4]_id|state_area_id|\\bdistrict_id\\b|\\bsubdistrict_id\\b|stateArea\\(|districtArea\\(|subdistrictArea\\(" app/ tests/ database/ resources/ --glob '!**/storage/**'
```

=== .ai/brand rules ===

## Branding

The application is being rebranded to **ilmu360°** (ilmu360 with a degree sign after 360).

=== .ai/database rules ===

# Database Guidelines

- **PostgreSQL 19 only**: no alternative database drivers, compatibility branches, or alternate-engine test fixtures.

- **Primary keys**: `uuid('id')->primary()`. **Foreign keys**: `foreignUuid('col')` only — UUIDs end-to-end, no integer geography FKs.
- **Geography**: package addressing storage only — `country_id`, `state_id`, `city_id` plus role-based `address_area_assignments` (see `.ai/guidelines/addressing.blade.php`).
- **Never** database foreign-key constraints or referential cascades; enforce reference integrity in application logic (models/actions/services). Unique indexes, including PostgreSQL partial unique indexes, are permitted for business uniqueness.
- **Migrations**: keep safe/idempotent; no `down()` required.
- **No SoftDeletes**: never use Laravel's `SoftDeletes` trait or `$table->softDeletes()`. This application uses `spatie/laravel-deleted-models` (`KeepsDeletedModels` trait) instead, which stores a full copy of the deleted model in a separate `deleted_models` table.

## Verification

- Reject foreign-key declarations and referential actions: `rg -ni -- '->\s*(foreign|constrained|cascadeOnDelete|restrictOnDelete|nullOnDelete|noActionOnDelete|onDelete|onUpdate)\s*\(|\bFOREIGN\s+KEY\b' database/migrations`
- Ensure no SoftDeletes slipped in: `rg -n -- "softDeletes\(\)|SoftDeletes" database/ app/Models/`

=== .ai/friendly rules ===

# Friendliness Audit (Package Extensibility)

## Extension Seams

- Put stable extension seams (contracts, hooks, resolvers, support classes) in `commerce-support` when multiple packages benefit.
- When a capability may grow variants, prefer contracts over hard-coded branching.
- Use tagged registrars or contributor interfaces for optional integrations instead of service-provider branching.

## Contracts

- Every resolvable concern gets a contract (`Contracts/`); default implementations live in `Services/` or `Resolvers/`.
- Ship null-object resolvers (`Null*Resolver`) with the contract so downstream code never checks "is this installed?".
- Separate workflow policy from implementation (e.g. `EventLifecycleWorkflow` interface + `DefaultEventLifecycleWorkflow`).

## Actions

- Extract reusable Actions for orchestration spanning transactions, side effects, normalization, or multiple entrypoints; keep trivial single-step handlers inline.
- Reuse existing Actions before creating new ones; merge Action/Service duplicates into one implementation, not two.

## Services

- Every service needs a clear role and (usually) a contract — contract-less or numerous services are catch-all smells; split them into Actions behind a thin service facade.

## Support Folder

- Don't mix policy, integration wiring, and normalization in `Support/`; split into `Support/Policy/`, `Support/Integration/`, `Support/Normalization/` as categories emerge.

## Verification

- Duplicate orchestration: `rg -n "function (handle|execute|process)" packages/*/src/Actions packages/*/src/Services`
- Services without contracts: `rg -l "class.*Service" packages/*/src/Services | xargs rg -L "implements"`
- Null-object adoption: `rg "Null.*Resolver|Null.*Dispatcher" packages/`

=== .ai/general rules ===

## Workflow Orchestration

### 1. Plan Node Default

Enter plan mode for ANY non-trivial task (3+ steps or architectural decisions); write detailed specs upfront. If something goes sideways, STOP and re-plan — don't keep pushing. Use plan mode for verification, not just building.

### 2. Subagent Strategy

Use subagents liberally (research, exploration, parallel analysis; one tack each) to keep the main context clean; throw more compute at complex problems.

### 3. Self-Improvement Loop

After ANY user correction, update `tasks/lessons.md` with the preventive pattern; iterate ruthlessly. Review lessons at session start.

### 4. Verification Before Done

Never mark complete without proof: diff vs main when relevant, ask "would a staff engineer approve?", run tests, check logs. **Run tests once** — one run must capture everything (save output to a file for expensive suites); never re-run just to re-read output.

### 5. UI Tracking Review

When a task changes UI behavior/navigation/forms/filters/tabs/actions/state, evaluate product event tracking: curated high-signal intent/workflow transitions (not blanket clicks); server-side Signals for backend-confirmed outcomes; centralized Signals UI helper for frontend-only intent. Skip only purely cosmetic changes that alter no behavior, entry points, or paths.

### 6. Demand Elegant (Balanced)

For non-trivial changes ask "is there a more elegant way?" — if hacky, re-implement knowing what you know now. Skip for simple obvious fixes.

### 7. Autonomous Bug Fixing

Just fix reported bugs (logs, errors, failing tests — including CI) with zero hand-holding or context switches.

### 8. Laravel Actions Where Appropriate

Prefer Actions for reusable orchestration (validation-adjacent normalization, transactions, side effects, multiple entrypoints); extend existing Actions before creating new ones. Invoke the `laravel-actions` skill for entrypoint patterns and testing.

### 9. Spatie Laravel Data Adoption

Use `spatie/laravel-data` as a boundary-contract layer, not a default: API response DTOs for large/nested/reused payloads or public-mobile consistency; controller→action payloads only when large/nested/reused/shared. Start output-only (keys/nullability/nesting/status/errors unchanged + parity tests); treat input/validation refactors as behavior changes (contract tests first). Not for Livewire/Filament form state, simple readonly DTOs, tiny endpoints, or dynamic catalog/config payloads (prefer arrays/readonly objects) unless proven beneficial. When in doubt, fewer Data classes on stable boundaries.

## Task Management

1. *Plan First*: plan to `tasks/todo.md`. 2. *Verify Plan*: check in before implementing. 3. *Track Progress*: mark items done. 4. *Explain Changes*: summary each step. 5. *Document Results*: review section in todo. 6. *Capture Lessons*: `tasks/lessons.md` after corrections.

## Core Principles

- *Simplicity First*: smallest possible change. *No Laziness*: root causes, no temp fixes, senior standards. *Minimal Impact*: touch only what's necessary.

---------

# Filament Form Data Handling with Enums

Filament deserializes enums in form closures but passes strings after submit — match the context:

| Context | Data | Compare with |
|---|---|---|
| Field closures (`->disabled()`, `->visible()`, `->required()`, `->hidden()`, `->afterStateUpdated()`, `->reactive()`, validation reading `Get $get`) | Enum objects | `EventAgeGroup::Children` directly |
| `submit()`/`action()`/validated state | Strings | `EventAgeGroup::Children->value` |
| Database queries | Backing values | `->value` (e.g. `where('age_group', …->value)`) |

```php
->disabled(function (Get $get): bool {
    $ageGroups = $get('age_group') ?? []; // [EventAgeGroup::AllAges, …] — objects, so ->value never matches here
    return in_array(EventAgeGroup::Children, $ageGroups, true)
        || in_array(EventAgeGroup::AllAges, $ageGroups, true);
});
```

Unsure? Log `$get('field')` + `array_map('gettype', …)` and check `storage/logs/laravel.log`.

---

# Model Sorting with Spatie Eloquent Sortable

Always use `spatie/eloquent-sortable` (never manual sort columns): model `implements Sortable` + `SortableTrait` with `order_column_name => 'order_column'`, `sort_when_creating => true`; migration `$table->unsignedInteger('order_column')->nullable()`; `order_column` in `$fillable`; query via `->ordered()` (incl. relationships) — never `orderBy('order_column')` or manual values. No current app models use it — reintroduce per model when ordering is needed.

---

# Event Classification (Package Taxonomies)

All event classification uses the events package taxonomy store — `EventTaxonomy` + `EventTerm` + `EventClassification`, read via `$event->classifications()`. There is no Spatie-tags layer: no `Tag` model, no `taggables` writes, no `/tags` alias (removed; it 404s).

- Vocabulary: `App\Shared\Taxonomy\EventTaxonomyCode` (`domain`, `discipline`, `source`, `issue` → label/description/color/icon) plus `EventCategoryCatalog` (hierarchical event categories); seed terms live in `App\Enums\TaxonomyTerm\*TermCode`.
- Sync: app `SyncEventClassificationsAction` (vocabulary adapter) → package synchronizer; payload keys `domain_tags` / `discipline_tags` / `source_tags` / `issue_tags` (+ `taxonomy_term_ids`, `event_category_ids`).
- Catalog: `/taxonomy-terms/{type}` is the canonical options endpoint (via `FrontendCatalogService::taxonomyTerms()`); user-created terms are `firstOrCreate`d active with `sort_order` 0.

---

# Testing Best Practices

Use `vendor/bin/dune tests` for mandatory complete execution and reconciliation. Use focused Pest or TIA only during local iteration; follow `.ai/rules/tests.md`.

---

# Static Analysis (Dune)

Preserve runtime extensions and native Laravel behavior. Verify macros, mixins, traits and plugin extensions before changing a diagnostic site. Use Dune's canonical Level 8 gate (`vendor/bin/dune check`); model verified types accurately, never suppress diagnostics or weaken analysis.

---

# Timezone Handling (Critical)

Store UTC; resolve viewer tz per-request via `UserTimezoneResolver`; format via `UserDateTimeFormatter::format($date, 'h:i A')` / `::translatedFormat($date, 'l, j F Y')` — never `->format()` in public views (unless storage-tz output is intended) and never hardcode region tz (e.g. `Asia/Kuala_Lumpur`) in public query/filter logic. Date-only filters (`starts_after`, …): parse user-local date → UTC day boundaries (`parseUserDateToUtc`). Prayer labels (`Selepas Jumaat/Maghrib/Tarawih`): `prayer_display_text` keyword + `prayer_reference` mapping; `Tarawih` is label-only, not a `PrayerReference` value.

---

# Query Safety Notes

Qualify columns in reused scopes (`events.is_active`, not `is_active`) to survive joins. Public listings: explicitly constrain `status = approved` even with broader reusable scopes.

---

# OpenAI Developer Docs MCP

Always use the OpenAI developer documentation MCP server (`openaiDeveloperDocs`) if you need to work with the OpenAI API, ChatGPT Apps SDK, Codex, Responses API, or any other OpenAI product — without the user having to explicitly ask.

---

# Git Safety

Never run destructive git commands (`clean -fdx`, `reset --hard`, `checkout -- .`, `push --force`/`--delete`, `stash drop`/`clear`) or multi-commit operations without explicit per-command approval — ask first. Safe: `git stash` / `stash pop`.

=== .ai/lifecycle rules ===

# Lifecycle Audit (Status & Timestamp Columns)

## Core Rules

- Every model with a status/state machine has a `status` column (string-backed enum); never use `is_*` booleans for derivable state, and never bury operational lifecycle events in JSON or booleans.
- Each terminal status transition records a dedicated `timestampTz` column (`published_at`, `cancelled_at`, `archived_at`); keep scheduled deadlines (`expires_at`, `registration_opens_at`) separate from transition times.

## Naming

- Status column: `status` (not `state`/`status_code`/`is_active`); timestamps: `{status_name}_at` (`confirmed_at`, `refunded_at`, …); visibility: `visibility` enum (not `is_public`/`is_visible`); deadlines: `{purpose}_at` (`registration_opens_at`, `check_in_closes_at`).

## Transition Integrity

- Centralise status→timestamp mapping in the transition method/trait: on X→Y set `y_at = now()` plus `last_state_change_at = now()`; cast lifecycle timestamps as `'immutable_datetime'`.

## Migration Pattern

- Phase 1: add nullable `status` + `*_at`. Phase 2: drop old booleans (`is_active`, `is_public`). Phase 3: make `status` NOT NULL.

## Verification

- Boolean anti-patterns: `rg -n "is_active|is_public|is_archived|registration_required|waitlist_enabled|approval_required" packages/*/database/migrations`
- `*_at` coverage: `rg -n "timestampTz\('.*_at'\)" packages/*/database/migrations`
- `state` vs `status`: `rg -n "\bstate\b" packages/*/src/Models`

=== .ai/livewire rules ===

# Livewire 4 Documentation Reference

This project uses Livewire 4. Invoke the `livewire-development` skill for any Livewire task (components, reactivity, validation, loading states, testing) and use `search-docs` for API details. Always follow the project's existing component format first.

=== .ai/media rules ===

# Media Management Guidelines (Spatie Medialibrary v11 + Filament v5)

Media architecture already implemented app-wide. Follow exactly when adding/modifying media features.

## Core Stack

- `spatie/laravel-medialibrary` v11 + `filament/spatie-laravel-media-library-plugin` v5
- Config: `config/media-library.php`; upload policy: `app/Providers/AppServiceProvider.php` (static boot guards — keep for Octane)
- Naming: `app/Platform/Media/MediaFileNamer.php`; paths: `app/Platform/Media/MediaPathGenerator.php`

## Global Upload Policy (Do Not Bypass)

All `SpatieMediaLibraryFileUpload` fields inherit: size from `media-library.max_file_size` (10MB), `maxParallelUploads(2)`, `appendFiles()`, immutable cache header (`public, max-age=31536000, immutable`), filename `<slug-or-model-base>-<8-char-ulid>.<ext>`, human `name` from model + collection label, `custom_properties` = `collection` + `original_file_name`.

## Naming & Paths

- Storage base priority: `slug` → `name` → `title` → `label` → morph alias/class basename. Display name: `<Collection Label> - <Subject Label>` (fallback: original filename). Labels: poster→Event Poster, cover→Cover Image, logo→Logo, avatar→Avatar, main→Main Image, gallery→Gallery Image, qr→QR Code, evidence→Evidence File.
- Directory: `{model_type_plural}/{uuid_shard}/{model_uuid}/{collection}/` (e.g. `events/019c/019c4228-…/poster/`); sharding avoids hot directories and groups by owner+collection.

## Media Library Config (`config/media-library.php`)

- `version_urls`, lazy loading (`default_loading_attribute_value`, `force_lazy_loading`), queued conversions (+ after commit), `FileBaseFileRemover`, image optimizers (JPEG/PNG/SVG/GIF/WebP/AVIF), generators (image/webp/avif/pdf/svg/video).
- Custom `file_namer` (`App\Platform\Media\MediaFileNamer`) and `path_generator` (`App\Platform\Media\MediaPathGenerator`).

## Model Collection Matrix (Canonical)

- **Event**: `cover` (16:9, required) + `poster` (3:4 portrait, required) + `gallery` — jpeg/png/webp, responsive, cover/poster single-file w/ placeholder. Conversions: `thumb` 1920×1080 crop webp+sharpen10 (cover,gallery); `card`/`preview` max-1920 webp (cover,poster).
- **Institution**: `logo` (jpeg/png/webp/svg, single, placeholder) + `cover` (responsive, single, placeholder) + `gallery` (responsive, multi). Conversions: `thumb` 1080² webp+sharpen10 (logo); `banner` 1920×1080 crop webp (cover); `gallery_thumb` 1920×1080 crop webp+sharpen10.
- **Speaker**: `avatar` (single, placeholder) + `main`/`cover` (responsive, single, placeholder) + `gallery` (multi) — jpeg/png/webp. Conversions: `thumb`/`profile` 1080² webp (+sharpen10 on thumb), `card` 1080×1440 (avatar); `main_thumb` 1080²+sharpen10, `display` 1080×1440 crop (main); `banner` 1920×1080 (cover); `gallery_thumb` 1920×1080+sharpen10.
- **Venue**: `main`/`cover` (responsive, single, placeholder) + `gallery` (multi). Conversions: `thumb` 1920×1080 crop+sharpen10 (all); `banner` 1920×1080 (main,cover).
- **Series**: `cover` (responsive, single) + `gallery` (multi). Conversion: `thumb` 1920×1080 crop+sharpen10 (both).
- **Reference**: `front_cover`/`back_cover` (responsive, single) + `gallery` (multi). Conversions: `thumb` 1080×1440 crop+sharpen10 (covers); `gallery_thumb` 1920×1080+sharpen10.
- **DonationChannel**: `qr` (single) → `thumb` 1080² webp. **Report**: `evidence` (jpeg/png/webp/pdf, multi, max 8) → `thumb` 1080² webp.

## Event Aspect Ratio Contract

- `cover` = primary website/app visual, always 16:9 (submit/contribution/admin forms, APIs, MCP images). `poster` = shareable flyer, always 3:4 portrait (same surfaces). MCP: separate cover/poster tools, fixed ratios — no generic ratio selector.

## Card Image Fallback (`Event::getCardImageUrlAttribute`)

Event cover (`card`/`preview`/`thumb`) → poster (same) → institution logo `thumb` → global placeholder. Use for cards, previews, and social images.

## Filament Integration

- Forms (Events, Institutions, Speakers, Venues, Series, References, DonationChannels, Reports): `SpatieMediaLibraryFileUpload` + `->collection()`, `->image()`/`->imageEditor()`, `->responsiveImages()`, `->conversion(thumb|banner|gallery_thumb|preview)`; galleries/evidence `->multiple()->reorderable()`. Public submit (`components/pages/submit-event/create.blade.php`): cover 16:9 + poster 3:4 + gallery. Quick-create schemas (`Institution`/`Speaker`/`VenueFormSchema`) then `$schema?->model($model)->saveRelationships()`.
- Tables/infolists: conversion-specific `SpatieMediaLibraryImageColumn`/`SpatieMediaLibraryImageEntry` (never full originals in grids).

## Frontend Consumption

- Event detail (`Livewire/Pages/Events/Show.php` + blade): gallery from `poster` + `gallery` via `getAvailableUrl(['preview','thumb'])` w/ original fallback; slider + thumbnails; related-events + share modal use `card_image_url`.
- Elsewhere: conversion URLs (`profile`, `banner`, `gallery_thumb`, …); eager-load `media` on all list/detail queries (`->with('media')`).

## Maintenance & Optimization

- Scheduled: daily `media-library:clean --delete-orphaned --force`; weekly `media-library:regenerate --only-missing --with-responsive-images --force`.
- Rules: conversion URLs for UI (grids/cards/galleries/previews); responsive images on major collections; strict per-collection MIME; singular assets as `singleFile()`. Indexes: `media.order_column`, `media_model_collection_order_index`, `media_collection_created_at_index`.
- Tests: `MediaConversionsTest` + `SubmitEventMediaTest` cover MIME acceptance, conversion registration, fallbacks, custom config, submit uploads.

## AI Checklist for New Media Features

1. Collection + conversions in model. 2. `SpatieMediaLibraryFileUpload` w/ explicit collection/conversion. 3. Conversion-specific columns/entries. 4. Conversion URLs on frontend + eager-load `media`. 5. Tests for MIME/conversions/fallbacks. 6. Never ad-hoc filenames, never originals in lists, never drop MIME rules or Octane boot guards.

=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.6. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== laravel-octane/core rules ===

# Laravel Octane

This application uses Laravel Octane, a long-running PHP server. The application bootstraps once and handles many requests within the same process.

- Never store request-specific state in singletons or static properties, because it can leak across requests.
- Use `config('octane.server')` to detect the active driver (`swoole`, `roadrunner`, or `frankenphp`).
- Prefer scoped bindings (`$this->app->scoped()`) over singletons for per-request services.

When working on Octane-specific features (concurrency, shared tables, memory, driver configuration, testing), invoke `octane-development` for detailed rules.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

=== aiarmada/addressing/core rules ===

## Addressing

- Resolve formatting, validation, normalization, navigation links and lookup through the contracts in `AIArmada\Addressing\Contracts`.
- Keep geography providers declarative: return CountryStateSeedData and area metadata; do not write database rows from a provider.
- Use CountryGeographySeeder and AddressingDatasetSeeder to orchestrate the reference imports.
- Use AddressWriter, AddressAreaWriter, PostalCodeWriter and AddressSnapshotWriter for mutations; they return persisted IDs. Pass null as AddressWriter's assignment map to preserve existing compatible assignments, or an explicit map to replace them. Pass assignment metadata (for example `['source' => 'filament-addressing']`) when the caller owns the provenance.
- Manual postcode coverage is owned by `source = manual`; imports replace only the `(source, source_id)` scopes present in their payload and reject retained-scope conflicts instead of overwriting another source's edge.
- Google Maps link resolution follows only the documented Maps, shortener, and consent hosts; unsupported regional domains fail closed and server lookups are skipped without a configured API key.
- Attach, update, detach and select primary addresses through AddressAttachmentWriter. Pass persisted identifiers; revalidate owner scope on every mutation.
- Eloquent model imports used only in relationship generics and configured model resolver annotations are permitted; executable cross-feature references remain restricted to feature APIs and configured model resolution. Contracts and Data must remain ORM-free.
- AddressAreaSearch returns a list of immutable AddressAreaMatchData values, not Eloquent models.
- Report unresolved values through ResolutionGapReporter::report(), which returns a persisted gap ID. Use ResolutionGapCuration to match or ignore that ID; do not write gap records from adapters.
- Keep external HTTP requests in Drivers. Do not call Google or OneMap directly from Filament components.
- Use immutable AddressData for formatting, validation and navigation. Do not duplicate the normalization rules in consuming packages.

```php
use AIArmada\Addressing\Contracts\AddressNormalizer;
use AIArmada\Addressing\Contracts\AddressFormatter;
use AIArmada\Addressing\Contracts\AddressValidator;
use AIArmada\Addressing\Contracts\AddressNavigationLinks;

$address = app(AddressNormalizer::class)->normalize($input);
$errors = app(AddressValidator::class)->validate($address);
$formatted = app(AddressFormatter::class)->format($address);
$links = app(AddressNavigationLinks::class)->build($address);
```

=== aiarmada/affiliates/core rules ===

## Affiliates

Use the modular Dune affiliate engine through feature APIs; never import another feature's internal actions, queries or models. Identity owns affiliate profiles, registration and credentials; Attribution owns tracking and touchpoints; Conversions owns conversion accounting and balances; Payouts owns settlement and payout lifecycle; Programs, Commissions, Upline, Fraud, Tax, Support, Reporting and Webhooks own their respective capabilities. Read the feature manifests for exact durable ownership.

- Resolve public affiliates with `AIArmada\\Affiliates\\Features\\Identity\\Api\\AffiliateDirectory`; `findByCode()` is owner scoped and `codeAvailable()` checks global case-insensitive uniqueness without returning foreign records.
- Public signup uses `RegistrationApi::register()`; commission terms are derived from configuration and sponsorship is resolved inside the transaction. Administrative changes use `AffiliateAdministration` and lifecycle APIs.
- Record cart conversions through `CartConversionRecording`; post fixed awards through `AwardPosting`. Never write conversion or balance rows directly from application code.
- Use `PayoutReconciliationQueries::settlementExport()` for settlement rows and their matching summary; do not resolve arbitrary payee relations in exports.
- Payout reconciliation and reversal honor active operation leases; provider I/O stays outside database transactions, and global affiliate accounting re-enters the canonical owner context (including explicit global).
- Amounts are integer minor units with an explicit ISO currency. Scope reads and mutations to the current owner; explicit global context is not equivalent to a missing owner. Do not bypass ownership or use cross-feature ORM relationships.
- Configure a local renderer for private tax worksheets. TINs must be masked and tax documents stored privately. No legacy aliases or backfills.

=== aiarmada/authz/core rules ===

## Authz

The package uses the modular Laravel Dune layout. Authorization owns scopes, roles, permissions and assignment tables. Impersonation owns the impersonation session workflow.

- Inject `AIArmada\Authz\Features\Authorization\Api\AuthorizationApi` for permission keys and scoped authorization checks.
- Inject `AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi` for role definitions and assignment reconciliation. Use `AIArmada\CommerceSupport\Data\RecordReference` to identify persisted users.
- Inject `AIArmada\Authz\Features\Impersonation\Api\ImpersonationApi` for impersonation. The current authenticated actor and target must pass the impersonation guard.
- The host must authorize administrative actions before invoking the role administration API. Do not expose it as an unguarded HTTP endpoint.
- Use `withScope()` for scoped work. Null denotes deliberate global scope; a non-null unresolved scope is an error, not global access.
- Never write Authz-owned assignment tables directly from another package or a controller, command, Filament page, or job.
- Configure the `authz-session` guard driver explicitly where impersonation-aware session behavior is required; do not replace Laravel's session driver globally.
- Keep Spatie model bindings and Filament/Eloquent integration at the framework boundary.

<code-snippet name="Check access in a scope" lang="php">
use AIArmada\Authz\Features\Authorization\Api\AuthorizationApi;

$allowed = app(AuthorizationApi::class)->userCanInScope($user, 'orders.view', $scope);
</code-snippet>

=== aiarmada/cart/core rules ===

# Cart

Cart's durable resources are owned by the LiveCart, Conditions and Snapshots features. GuestMigration owns guest-to-user orchestration. Use the Cart facade/manager and storage contract for live cart operations; never write normalized snapshots as a substitute for mutating the live cart. Use the owning feature actions for stored-condition administration and checkout lifecycle. Preserve exact owner tuples, CAS revisions, integer minor-unit money and immutable buyable quotes. Never use a normalized read model as the authoritative checkout price.

### Runtime extension interfaces

The pure `AIArmada\\Cart\\Contracts` namespace is reserved for data-oriented interfaces and immutable values. Laravel-facing cart extension interfaces that accept a mutable cart, cart item, condition object, or Eloquent owner model live in `AIArmada\\Cart\\Runtime`: `CartManagerInterface`, `CartSnapshotSyncInterface`, `CartValidatorInterface`, `CartConditionConvertible`, and `ConditionProviderInterface`. Import these directly from Runtime.

=== aiarmada/cashier/core rules ===

Cashier is the unified billing abstraction for Stripe and CHIP. Resolve gateways through the Cashier facade and GatewayContract; concrete SDK adapters live under Drivers. Use Actions for billing operations, Queries for subscription reads, and EntryPoints for CLI commands. Scope billable records to the current owner before payment or subscription changes; owner mode is enabled by `commerce-support.owner.enabled` or the billable model's own owner scope, and disabled tenancy stays single-tenant functional. Never trust unsigned HTTP webhook payloads; pass the raw request body to `SyncWebhook`, and replay only gateway-fetched events by ID through `ReplayWebhook`.
Use InvoiceContract::customerId() to compare customer identity; findInvoice() enforces both the requested billable and owner scope. Refunds must authorize the payment before any provider mutation.

=== aiarmada/cashier-chip/core rules ===

## Cashier CHIP

- Subscription renewal claims, settlement and reconciliation belong to the Subscriptions feature. Preserve owner context and the frozen renewal amount.
- Use concrete Actions rather than writing subscription or renewal state from entry points.
- Customer sync runs in Cashier CHIP, not the Filament adapter. An unresolved owner must not become an implicit global job.
- Do not retry an ambiguous remote charge using a new idempotency key.
- The default Docs invoice renderer renders a transient document through `Runtime\DocumentRendering`; it must remain repeatable and must not persist duplicate docs for the same CHIP invoice.

```php
use AIArmada\CashierChip\Features\Subscriptions\Actions\RenewSubscriptions;

$summary = app(RenewSubscriptions::class)->handle(dryRun: true, graceHours: 0);
```

Subscription creation uses `Billing\SubscriptionBuilder` or the pure `Features\Subscriptions\Api\CreateSubscription` contract with `SubscriptionDraft`. Feature persistence classes are internal; pass `RecordReference` across feature boundaries.

=== aiarmada/checkout/core rules ===

# Checkout

Checkout orchestrates cart pricing, discounts, shipping, tax, payment and order finalization. The checkout session is an owner-scoped runtime record, not a cart or order replacement.

- Use `AIArmada\Checkout\Facades\Checkout` or the runtime `CheckoutServiceInterface` after authorizing the actor's cart and session. Set only host input fields before processing; never accept client totals, payment evidence, status or owner tuples.
- Treat `Data\CheckoutResult` and payment/step results as immutable. Checkout result status is `Data\CheckoutStatus`; persisted session state is distinct. Payment and step statuses are `Data\PaymentStatus` and `Data\StepStatus`.
- Computed session writes belong to `Persistence\CheckoutSessionStore`. Do not bypass attempt fencing or write raw session records from controllers, jobs or integrations.
- Runtime checkout step, gateway and transformer interfaces live in `Runtime/`. Public pure contracts and DTOs live in `Contracts/` and `Data/`. Drivers are resolved through interfaces by `CheckoutServiceProvider`.
- Register custom steps and payment processors using the documented tagged extension seams. Keep callbacks gateway-specific and validate signatures, attempt identity, amount, currency and the browser token under the session lock. Never expose secrets or callback tokens in client logs.
- Preserve frozen cart composition and payment identity on reconciliation; never charge again merely because a response was lost. Respect owner scoping for every related package operation.

=== aiarmada/commerce-support/core rules ===

## Commerce Support

- Use `Data\RecordReference` for persisted identities across package contracts. Convert Eloquent models at the application or driver boundary using `Support\EloquentRecordReference`.
- Host tenancy resolvers implement `Contracts\OwnerResolverInterface::resolve(): ?RecordReference`. Null is unresolved; it does not grant global access.
- Re-enter trusted owner context with `Support\OwnerContext::withOwner()` and enforce scoped writes. Only explicitly authorized system work may use a null owner.
- Queued work implements `Contracts\OwnerScopedJob` and returns `Data\OwnerJobContext`; `Traits\OwnerContextJob` restores the trusted owner before executing `performJob()`.
- Use `Persistence\OwnerCache`, `Persistence\OwnerFilesystem`, and `Persistence\VersionedCache` rather than constructing ad hoc tenant cache keys or paths.
- Reference-data operations go through `Features\ReferenceData\Api\ReferenceDataApi`. Reporting and UserPreferences own their own table writes.
- Webhooks owns the `webhook_calls` writes; extend `Features\Webhooks\EntryPoints\CommerceWebhookProcessor` for provider jobs. Use `Features\Webhooks\Api\WebhookRetention`, `WebhookRetries`, and `UnlinkWebhookOrder` for retention, fenced retries, and order-reference cleanup. Integration-specific schema extensions do not confer write ownership. Use `Features\SignedDownloads\Api\SignedDownloadApi` for owner-bound temporary download issuance and authorization.
- Payment subject contracts carry record identities and actor data rather than Eloquent models. Convert incoming HTTP requests to `Data\WebhookRequestData` with `EntryPoints\Http\WebhookRequestMapper` before entering payment webhook contracts.
- Outbound HTTP uses validated public targets and the pinned HTTP driver where untrusted URLs are involved. Never bypass DNS/IP validation or enable unvalidated redirects.

=== aiarmada/communications/core rules ===

# Communications development

- Use owner-scoped communications and delivery lifecycle actions; use `AIArmada\Communications\Contracts\CommunicationManager` for managed notifications. Never construct a second notification delivery pipeline.
- Aggregate owns message creation, recipients, references, threads, content, attachments and cancellation. The attachment model is `Features\Aggregate\Models\CommunicationAttachment`. Delivery owns attempts, eligibility, provider events and delivery status; use `Features\Delivery\Actions\ApplyProviderEventAction` for provider events.
- Inbox, Suppressions, Templates and Tracking own their respective mutations. Use `Features\Suppressions\Actions\CreateSuppressionAction` and `LiftSuppressionAction`; use `Features\Tracking\Actions\CreateTrackingTokenAction` for tracked links.
- HTTP, queue, CLI and listener adapters are under `EntryPoints/` or the owning feature. Verify webhook signatures over timestamp plus raw request body, enforce the replay window and preserve owner context. Never log raw tokens or decrypted destinations.

- RecipientRouting owns stored destinations and preferences. Use `Features\RecipientRouting\Actions\SaveRecipientDestination` and `SaveRecipientPreference` with persisted recipients; the destination model hides addresses and external identifiers during serialization.

- Webhook provider interfaces live in `Contracts/`; concrete provider registration, normalization and owner resolution adapters live in `Drivers/Webhooks/`.

- Default notification, audit, eligibility, encryption and cache implementations are in `Drivers/Notifications/`, `Drivers/Audit/`, `Drivers/Eligibility/`, `Drivers/Security/` and `Drivers/Cache/`. Bind their package contracts rather than reaching into implementation classes.

- Delete batches and threads through `Features\Aggregate\Actions\DeleteCommunicationBatchAction` and `DeleteCommunicationThreadAction`; never cascade their communications from UI code.
- Thread external ids are unique per owner tuple and separately in the global partition. `ResolveCommunicationThreadAction` writes only the partition implied by `auto_assign_on_create`; it never adopts global rows from an owned context. PostgreSQL `REPEATABLE READ` callers retry when it rethrows `UniqueConstraintViolationException`.
- `CommunicationBatch`, `CommunicationThread` and `CommunicationReference` live under `Features/Aggregate/Models/`; use the owning Aggregate actions for mutations.

- `CommunicationContent` and `CommunicationRecipient` are Aggregate-owned models under `Features/Aggregate/Models/`. Use Aggregate actions to create or modify recipient and content records.

- Native notification recording uses the registered notification event listeners and `NativeNotificationCapture`; the manager handles managed notification dispatch only.

- Managed notification dispatch (`CommunicationManager::notify()` / `Communications::notify()`) accepts `CommunicationContextData` or null and returns the persisted communication ID as a string. Pass event morph type and ID in the context instead of passing an Eloquent model or an untyped array.

- Use `Contracts\CommunicationReferenceWriter` for cross-feature reference attachment. Reference writes are serialized on the owning communication row and return a scalar reference ID.

- Managed dispatch idempotency keys are scoped to the effective communication owner and hashed in a dedicated `managed:` namespace. Never pass raw managed keys to the cache lock contract.

- Use `AIArmada\Communications\Features\Inbox\Traits\HasInbox` on recipient models. Render template content through `Features\Aggregate\Actions\RenderCommunicationContentAction` using the scalar template ID, not a Templates model.

=== aiarmada/contacting/core rules ===

# Contacting

Contact methods, social profiles and immutable snapshots are separate owned features under `AIArmada\Contacting\Features`. Use the concrete create, update and primary-selection Actions in the owning feature. Use the public `HasContactMethods` and `HasSocialProfiles` concerns for host model integration. Apply explicit owner context for all tenant writes. Never expose private contact details without an explicit visibility decision. Snapshots are append-only and omit loaded relationship payloads.

=== aiarmada/engagement/core rules ===

# Engagement

Engagement capabilities are owned by `Features/Interactions`, `Features/Reminders`, `Features/Subscriptions`, and `Features/Counters`. Resolve concrete Actions from the container for mutations. Use feature-local model concerns for host integration and the counter read API for aggregate reads. Preserve actor and subject authorization, owner context, reminder idempotency and subscription lifecycle guards.

The Events engagement adapter returns detached record arrays for successful writes (including `id` and persisted attributes), or `null` from the null driver. It does not expose Eloquent models across the package boundary.

Collection membership writes lock the collection and bookmark in a consistent order and use exact owner scope, even when global rows are readable. Repeated additions are idempotent; unrelated database errors are not suppressed.

=== aiarmada/events/core rules ===

## Events (`aiarmada/events`)

Modular Dune event platform for Laravel: 9 owned features (`Catalog`, `Venues`, `Taxonomy`, `Registrations`, `Attendance`, `Commerce`, `Changes`, `Governance`, `Search`) behind pure scalar-ID contracts.

### Key Conventions

- Configure package options in `config/events.php` rather than calling `env()` directly.
- Resolve configured models through `AIArmada\Events\Platform\ModelResolver` (`eventClass()`, `registrationClass()`, …). Non-final bindings must extend their package base; `EventTemplate`, `EventTaxonomy`, `EventTerm`, `EventClassification`, approval/escalation, participant, change-log/update, search-document, walk-in/headcount models are final. Invalid bindings fail closed.
- Register policies for each configured model subclass: Laravel resolves policies by concrete class, so a base-class policy does not authorize a host subclass.
- Host form-extension fields on events/occurrences persist only when declared on the configured model's `$fillable`; `ManageEventAction` and occurrence actions reject owner/system IDs and lifecycle states/timestamps and validate `default_venue_id`. Final `EventTerm` extensions use dotted `metadata.*`, merged on edit.
- Depend on public contracts under `AIArmada\Events\Contracts\` and feature `Api` classes (`Features\...\Api\`) plus immutable DTOs under `AIArmada\Events\Data\`. These expose only scalar IDs, arrays, and `final readonly` DTOs — no Eloquent models, no `spatie/laravel-data`.
- Single-writer rule: every durable `table:*` resource is owned by exactly one feature listed in `src/Features/<Feature>/feature.json`. Mutate it only through that feature's `Actions`/`Persistence` classes; verify with `vendor/bin/dune architecture`.
- No legacy surface: there is no `Events` facade and no legacy top-level namespaces under `AIArmada\Events` — update call sites instead of adding shims.
- External integrations live behind `AIArmada\Events\Contracts\` and resolve through `AIArmada\Events\Drivers\`; bind a custom driver or contract implementation in a service provider.
- Scope extensions use Laravel container tags keyed by `AIArmada\Events\Contracts\EventScopeCascadeDeleter::class` and `EventScopeCloner::class`; register implementations in the owning native feature service provider.
- Ownership: event roots use `commerce-support` owner scoping; event children inherit the event boundary via `Platform\ScopesByEventOwner` with `Platform\EventWriteGuard::findOrFail()` on write paths. `CatalogApi::describeScope()` and `RegistrationsApi::lock()` also honor the active owner context.
- Record privacy: public events do not expose registration or submission records; `EventRegistrationPolicy` and `EventSubmissionPolicy` allow managers and the polymorphic record owner only. `requestRefund` and `manageAdmissions` are explicit deny-by-default abilities.
- Pass issuance: `IssueEventRegistrationPassesAction` locks the scope chain and registration row, aggregates item quantities per ticket type, and only issues for `events.lifecycle.registration.pass_issuance_statuses`.
- Registration modes (`pricing_mode`, `registration_mode`, `issue_passes_for_free`) inherit session → occurrence → event; `issue_passes_for_free` is nullable at every level, and explicit `false` must be preserved.

<code-snippet name="Resolve the configured event model and check in an attendee" lang="php">
use AIArmada\Events\Contracts\EventCheckInService;
use AIArmada\Events\Platform\ModelResolver;

$eventClass = ModelResolver::eventClass();
$event = $eventClass::query()->findOrFail($eventId);

$attendance = app(EventCheckInService::class)->checkIn([
    'event_id' => $eventId,
    'event_occurrence_id' => $occurrenceId,
    'event_registration_id' => $registrationId,
    'check_in_source' => 'qr',
]);
</code-snippet>

<code-snippet name="Free registration through the scalar-ID action" lang="php">
use AIArmada\Events\Features\Registrations\Actions\RegisterForFreeAction;

$registrationIds = app(RegisterForFreeAction::class)->execute(
    'occurrence',
    $occurrenceId,
    participants: [['name' => 'Alice', 'email' => 'alice@example.com']],
);
</code-snippet>

The Events engagement adapter returns detached record arrays for successful writes (including `id` and persisted attributes), or `null` from the null driver. It does not expose Eloquent models across the package boundary.

=== aiarmada/filament-addressing/core rules ===

## Filament Addressing

- This package adapts the core addressing features to Filament v5. Do not duplicate formatting, geographic matching, owner authorization, or persistence rules.
- Resources and relation managers must check the current owner scope and resource permission. Never trust a submitted record identifier without server-side revalidation.
- Route country, state, city and address mutations through the core addressing contracts.
- Keep filter option caches in Persistence and invalidate them after reference-data edits.

```php
use AIArmada\Addressing\Contracts\GeographyReferenceEditor;

app(GeographyReferenceEditor::class)->city((string) $city->getKey(), $validatedData);
```

=== aiarmada/filament-affiliates/core rules ===

## Filament Affiliates

Register `AIArmada\\FilamentAffiliates\\FilamentAffiliatesPlugin::make()` on the intended admin panel. The separate `AffiliatePanelProvider` configures the affiliate self-service portal; use the package configuration to enable or disable its capabilities.

- Feature modules contribute resources, pages, widgets and portal capabilities through the extension registry. Do not hardcode duplicate resource registration.
- Eloquent resource models are Filament adapter records; business mutations must go through the owning affiliate engine feature API, not through resource hooks that write records directly. Prefer scoped read projections for tables, selectors and reports.
- Use `AIArmada\\FilamentAffiliates\\Features\\Identity\\Api\\AffiliateAdminLinks::view($affiliateId)` for cross-package affiliate admin links. Do not import private resource classes from other packages.
- Authorize every action server-side, including bulk operations, and validate owner context before resolving records. Use engine APIs for payouts, program membership, support, fraud and conversion transitions.
- Preserve currency boundaries in reporting and settlement. Export sensitive data only after authorization.
- Resolve portal actors through `AIArmada\\Affiliates\\Features\\Identity\\Api\\PortalActorAffiliateReader`; never duplicate email matching or trust caller-supplied verification. Registration writes user, affiliate, and role atomically on a verified shared connection.

=== aiarmada/filament-authz/core rules ===

## Filament Authz

This package is a thin Filament v5 adapter over `aiarmada/authz`. It owns the roles, permissions, and users admin UI, entity discovery, and the impersonation UI. All authorization math lives in `authz`.

- Inject `AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi` for role, permission, and assignment reconciliation. Never write the authz-owned assignment tables directly from a resource, page, or command.
- Resolve users by `AIArmada\CommerceSupport\Data\RecordReference`; pass ids as strings so UUID and integer keys behave identically.
- Treat Filament tenancy as presentation only. Revalidate every submitted id against the active owner/team scope on the server before writing.
- Use `SyncAuthzTenant` in a panel's `tenantMiddleware` to keep the Spatie team context aligned with the active Filament tenant.
- Keep the adapter UI-only. If behavior or a calculation is missing, add it to `authz` and consume it through the feature API.

<code-snippet name="Reconcile a role through the core API" lang="php">
use AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi;
use AIArmada\CommerceSupport\Data\RecordReference;

app(RoleAdministrationApi::class)->ensurePermissions($guard, $permissionNames);
app(RoleAdministrationApi::class)->syncUserRoles(
    new RecordReference($user->getMorphClass(), (string) $user->getKey()),
    $roleIds,
    $guard,
    true,
    'all',
    null,
    false,
);
</code-snippet>

=== aiarmada/filament-commerce-support/core rules ===

## Filament Commerce Support

The package is a Filament v5 adapter that owns the navigation manager UI and read-only reference-data browsing (currencies, languages, timezones). Domain state and its writes stay in `commerce-support`; this package only adapts them to Filament.

- Register `AIArmada\FilamentCommerceSupport\FilamentCommerceSupportPlugin` on the panel to mount the pages and reference resources.
- Persisted navigation lives in `CommerceNavigationSettings`. Rebuild runtime config by restoring genuine file defaults before re-applying saved settings, so stale overrides never accumulate.
- Long-lived Octane workers refresh saved navigation on `Laravel\Octane\Events\RequestReceived`; do not hand-cache navigation config across requests.
- Reference-data resources are read-only by default. Flip `filament-commerce-support.resources.<name>.read_only` to allow writes, and re-check every submitted ID server-side.
- Route all durable writes through the package's `Actions/` classes (`SaveNavigationSettings`, `SaveExchangeRates`, `SnapshotExchangeRates`).

<code-snippet name="Rebuild navigation after a settings change" lang="php">
use AIArmada\FilamentCommerceSupport\Support\NavigationConfigurator;

NavigationConfigurator::restoreGenuineDefaults();
NavigationConfigurator::apply();
</code-snippet>

=== aiarmada/filament-communications/core rules ===

# Filament Communications development

- Register `AIArmada\Filament\Communications\FilamentCommunicationsPlugin` on the panel.
- Resources and widgets are UI adapters. Use owner-scoped queries and core Communications actions for delivery retry, cancellation, suppression and template publication; do not write underlying tables directly.
- Keep redacted payloads and destination secrets protected. Check Filament authorization and owner scope independently; visibility is not authorization.

=== aiarmada/filament-contacting/core rules ===

# FilamentContacting

Register `FilamentContactingPlugin` on the Filament panel. Resources and imports live in feature-local `EntryPoints/Filament`; panel contributions are registered through feature modules. Use contacting Actions for mutations, enforce owner authorization and keep primary selection atomic.

=== aiarmada/filament-engagement/core rules ===

# FilamentEngagement

Register `FilamentEngagementPlugin` on the Filament panel. Resources and widgets live in feature-local `EntryPoints/Filament`; panel contributions are registered through feature modules. Delegate changes to the owning engagement Actions instead of writing models directly.

=== aiarmada/filament-events/core rules ===

# Filament Events

Register the FilamentEventsPlugin on the host panel. This package is a UI adapter for aiarmada/events; domain state and transactional mutations belong to Events. For approval requests use EventApprovalWorkflow with the authenticated panel actor and scalar request ID. Keep resource queries owner-scoped and revalidate submitted IDs on the server. Venue and taxonomy catalogs are intentionally global. Filament import/export actions capture the current owner or explicit global venue-catalog context and restore it in owner-aware jobs; page access uses configured model viewAny policies. Event and occurrence form-extension fields must be declared on the configured model's $fillable because domain actions persist them while rejecting owner/system IDs and lifecycle states/timestamps and validating default_venue_id; final EventTerm extensions use dotted metadata.*. Register policies for configured subclasses, and require the configured event model's view ability on public preview mount and every Livewire re-hydration.

=== aiarmada/filament-inventory/core rules ===

## AIArmada Filament Inventory

Use InventoryService for receipts, shipments, transfers and adjustments, including cycle counts. Use exact writable owner scopes when selecting locations for stock changes; readable global locations are not writable by tenants. Delegate reservation, replenishment and traceability changes to owning domain operations. Keep reporting and cache responsibilities in Queries and Persistence respectively.

=== aiarmada/filament-links/core rules ===

# Filament Links development

- This package is a Filament adapter. Use core Links actions for domain mutations and apply owner-scoped resource queries and server-side action authorization.
- Respect protected subject types for affiliate-managed links. Do not permit a generic form or table action to change protected attribution data.
- Generate public URLs through GenerateLinkUrl and leave signature enforcement and click writes to the core package.

=== aiarmada/filament-membership/core rules ===

# Filament Membership

Reusable Filament 5 relation managers for subjects using `AIArmada\Membership\Traits\HasMembers`.

Install `aiarmada/filament-membership` and extend the three abstract relation managers under `AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers`. Register the concrete managers in the host resource's `getRelations()`. Implement `authorizeSubject(Model $subject): void`, throwing an authorization exception on denial. Direct addition is disabled by default. Organizations use recipient-bound invitations and approved applications. Only a trusted host with independently established consent may enable direct addition by overriding both `allowsDirectAddition()` and `findEligibleUserByEmail()`. Return only a uniquely eligible persisted user in the current subject scope using an indexed normalized email lookup. Existing memberships are rejected under the subject lock. Mutations delegate to core membership actions. Owner assignment and transfer are excluded; use the subject's ownership workflow. No panel-wide resources are registered automatically.

Organization integration lives in `aiarmada/filament-organizations`. Tests live under the monorepo root `tests/src/FilamentMembership`.

=== aiarmada/filament-organizations/core rules ===

# FilamentOrganizations

Filament Organizations is an administration entry point, not a data owner. Delegate organization creation, editing and lifecycle changes to Organizations actions. Resolve the actor through Filament authentication and enforce organization authorization and membership invariants.

Do not introduce compatibility wrappers, dual writes, or backfills.

=== aiarmada/filament-persons/core rules ===

# Filament Persons development

- Register `AIArmada\FilamentPersons\FilamentPersonsPlugin` on the panel.
- Use core `CreatePersonAction`, `UpdatePersonAction`, `SavePersonName` and feature-specific title, credential and affiliation actions from resource pages and relation managers.
- Person identities are global, but related institution and country references still require server-side validation. Never authorize an attaching record merely because the related person is global.
- Configure affiliation institution display and search with `filament-persons.resources.institution.label_column` and `search_columns` (plain column names; search columns default to the label column).
- Use resource policies and explicit action authorization. Keep persistence and ordering in the owning persons feature.

=== aiarmada/filament-referrals/core rules ===

# Filament Referrals development

- This package is a Filament adapter. Core Referrals owns program, invite and reward mutations.
- Use TransitionReferralProgramStatus, RevokeReferralInvite, FulfillReferralReward and ReverseReferralReward for lifecycle actions. Do not persist lifecycle state directly from a resource or table.
- Keep query scoping in Persistence/ReferralFilamentScope. Visible records are not automatically writable: the core guard must re-resolve each record under its program owner.
- Authorize custom actions on the server, not only through visibility callbacks. Never expose plaintext invite contacts or tokens.

=== aiarmada/filament-rewards/core rules ===

# FilamentRewards

Filament Rewards is the administrative entry point for Rewards. Read program-scoped records through `AIArmada\FilamentRewards\Queries\RewardProgramScopeQuery`; delegate durable mutations to Rewards Actions. A staff role or explicit `reward-staff` Gate for users without role methods is required on all resource list and record pages, in addition to normal Filament authorization. Use `RewardAdminPresenter::staffActor()` to require a valid authentication identifier and `getAuthIdentifier()` for staff attribution, rather than assuming the actor is an Eloquent model. Fraud stewardship requires both staff access and the `reward-fraud-steward` ability. Recheck staff access and applicable operation-specific abilities inside handlers, including read-only qualification previews, not only in button visibility. When verifying a pending payee, pass its registration identity in `verified_from_registration_id`; stale or mismatched registrations must be refused. Never widen tenant scope for a record mutation. Do not add compatibility aliases.

Read budget and benefit stock balances through `AIArmada\Rewards\Features\Finance\Api\RewardBudgetReadApi` and `AIArmada\Rewards\Features\Benefits\Api\RewardBenefitStockReadApi`; both validate the current program owner scope before reading the ledger.

Use `RewardPayeeSelectionApi` for award-bound verified payout destination choices. It exposes masked labels and processor names only; the Finance request action revalidates the selected destination under lock.

Payout handlers require the corresponding `approve`, `submit`, `confirm`, `reconcile`, or `cancel` Gate ability on the payout record; the Finance action independently validates ownership and lifecycle state. Approval reasons are retained in the payout evidence, including each reapproval.

Payee verification and rejection require `verify` and `reject` Gate abilities on the record (or the payee model class for register-and-verify). Benefit grant handlers require `fulfill`, `consume`, `cancel`, `recordRecall`, `revoke`, or `expire` on the grant, and catalog retirement requires `retire` on the item. Host applications must explicitly authorize these operations; staff membership alone is insufficient.

Program header actions require `publishVersion`, `transitionStatus`, and `previewQualification` on the current scoped program. Funding source recording requires `record` on the funding source class; funding allocation requires `record` on the funding entry class with the target program ID. Catalog creation requires `create` on the benefit item class with the target program ID. These checks run before any action or ledger mutation.

Use the program directory's bounded `options($search)` for server-side program selectors and `title($id)` for the selected label. Both queries respect the current owner scope; search wildcards are treated literally.

=== aiarmada/filament-seating/core rules ===

# FilamentSeating

Register FilamentSeatingPlugin in the panel. Use SeatMapResource and SeatMapsRelationManager for map administration. Keep owner scoping and permission checks on every mutation. SeatMapEditor and SeatMapOccupancy are disabled by default; do not expose them without authorization. Use Seating actions for holds and allocations.

=== aiarmada/filament-signals/core rules ===

# Filament Signals development

- Register `AIArmada\FilamentSignals\FilamentSignalsPlugin` in the Filament panel.
- Configuration, Reporting and Alerts own their respective Filament entry points. Keep business writes in the core Signals feature APIs.
- Use `AIArmada\Signals\Features\Reporting\Api\DashboardRead` for dashboard widgets and `AIArmada\Signals\Features\Reporting\Api\SegmentOptions` for segment choices.
- Enforce both Filament authorization and the core owner boundary; never treat user-selected filters as authorization.
- Remote interaction-rule scans must use the pinned transport with bounded responses and disabled redirects.

=== aiarmada/filament-ticketing/core rules ===

# FilamentTicketing

Register FilamentTicketingPlugin in the panel. Use TicketTypeResource for ticket types and TicketTypesRelationManager for a fixed ticketable relationship. Validate submitted ticketable references through ValidateTicketableReference; retain owner-scoped queries and permission checks. Ticket prices are integer minor units; TicketMoney handles major-unit display and strict decimal parsing.

=== aiarmada/inventory/core rules ===

## AIArmada Inventory

Use Inventory actions for stock writes and the reservation contracts for checkout. Scoped resource capacity is owned by the ScopedCapacity feature; consume its public `ScopedCapacityReservationServiceInterface` rather than private persistence or model classes. Provide an explicit owner/global context when tenancy is enabled. Do not write reserved quantities directly.

Cart allocations are independent of checkout reservation groups. Use the checkout reservation contract for grouped lifecycle operations, not cart-reference mutations.

Allocation actions (`AllocateStock`, `CommitStock`, `ReleaseStock`) live under `AIArmada\Inventory\Features\Reservations\Actions`.

Stock levels, locations and movement ledger models live under `AIArmada\Inventory\Features\Stock\Models`.

Stock threshold evaluation, alert persistence and location hierarchy services belong to `Features/Stock/Persistence`; use the feature-owned classes directly.

Inventory reporting and reconciliation queries live under `AIArmada\Inventory\Features\Reporting\Queries`.

Use `AIArmada\Inventory\Features\Stock\Queries\FulfillmentLocationService` for read-only fulfillment location planning.

Inventory exports use `Contracts/ExportableInterface`, `Features/Reporting/Queries` and `Features/Reporting/Actions/ExportService`.

Use the immutable `AIArmada\Inventory\Data\AllocationContext` for allocation strategy inputs. Fluent context methods return new instances.

FEFO batch planning belongs to `Features/Traceability/Queries/FefoStrategy`; nearest-location planning belongs to `Features/Stock/Queries/NearestLocationStrategy`. Resolve FEFO through the container for the stock visibility dependency. These planners are read-only and do not reserve inventory.

Reorder suggestion reporting uses `Features/Replenishment/Api/ReorderSuggestionCounts`; implement `Contracts/ExportableInterface` for custom export rows.

Dashboard and location stock values represent recorded remaining cost layers in `inventory.defaults.currency`, defaulting to FIFO. Pass `CostingMethod::WeightedAverage` for weighted-average layers. Standard costing values physical on-hand balances at the effective standard cost in the configured currency. Uncosted stock is not included in monetary totals.

ABC analysis ranks positive monetary inventory values, not physical quantities. It uses the full valued inventory denominator even when the displayed result is limited. A SKU crossing a class threshold remains in the class where its cumulative contribution began.

Stagnant-stock reporting returns recorded inventory value for the exact SKU/location and `null` when no matching cost is recorded. Reorder value uses linked supplier order costs in the reporting currency for pending/approved suggestions, with an explicit unpriced count. Ordered suggestions are excluded.

Cycle counts are recorded through `AdjustInventory` with canonical reason `cycle_count`, including accurate zero-variance counts. Adjustment movements record locked before/after quantities. Cycle-count monetary variance is unavailable (`null`) for nonzero variances without historical cost evidence; percentage is unavailable if any count lacks a meaningful baseline.

Use `Features/Valuation/Api/InventoryValues` for reporting across FIFO, weighted-average and standard costing. Standard-cost lookup matches exact stock owner and item identities, with no cross-owner fallback.

Serial-number tracking uses `Features/Traceability/Traits/HasSerialNumbers`. Single and bulk registration use the Traceability persistence boundary and record registration history atomically.

Serial lifecycle mutations belong to `AIArmada\Inventory\Features\Traceability\Persistence\SerialService`. Use `AIArmada\Inventory\Features\Traceability\Queries\SerialLookupService` for `findBySerialNumber`, `getForModel`, `getAvailableForSale`, and `getHistory`; do not query through the mutation service.

Use `AIArmada\Inventory\Features\Traceability\Queries\BatchLookupService` for batch lookup, allocatable batches and total available quantities; use `ExpiryMonitorService` for expiry queries and `Actions\ProcessExpiredBatches` for expiration mutations. `BatchService` owns batch lifecycle writes.

Composite cart and order stock demand belongs to `AIArmada\Inventory\Queries\InventoryDemandResolver`. The Reservations query resolves frozen component snapshots and aggregates demand by actual inventory identity before allocating or deducting stock.

The Stock feature owns the public inventory service registration. Model read helpers call `InventoryStockQuery` directly. Default-location receipt and shipment use `Features/Stock/Actions/ReceiveAtDefault` and `ShipFromDefault` so location initialization and stock changes are atomic.

Use the pure `AIArmada\Inventory\Data\AllocationStrategy` enum when selecting allocation strategies across the stock and reservation boundaries.

Read per-location sellable quantity through the canonical `InventoryLevel::$available` attribute. Aggregate availability by clamping each location's on-hand minus reserved quantity to zero before summing.

Persisted inventory level identity (inventoryable type, inventoryable ID and location ID) is immutable. Use `TransferInventory` to move stock between locations rather than reassigning an existing level.

The Backorders feature owns its model states (`AIArmada\Inventory\Features\Backorders\States`). Register the stock health entry point `AIArmada\Inventory\Features\Stock\EntryPoints\Health\LowStockCheck` for active-location sellable stock checks.

Use `CartStockValidation` and `CartStockAllocation` from the Reservations API to validate and reserve the explicit checkout cart without accessing the ambient cart manager. Use `CartStockReservations` to commit or release ordinary cart allocations by their persisted reference.

=== aiarmada/links/core rules ===

# Links development

- Manage tracked links through CreateLink, CreatePublicLink, UpdateLink, DeactivateLink and ReactivateLink. These actions live under AIArmada\Links\Actions.
- The public redirect routes retain their configured names and signed URL semantics; RedirectToLinkController is an HTTP entry point, not a domain API.
- Implement LinkGateInterface and optional FallbackRedirectGateInterface using AIArmada\Links\Data\LinkGateContext. Register gate implementations with the LinkGateInterface container tag.
- Record clicks with RecordLinkClick. It writes counters and click rows in one locked transaction and refuses exhausted or inactive links.
- The public slug namespace is global. Management is owner-scoped; never use unscoped queries for an authenticated admin write.
- Run links:prune-clicks for bounded retention cleanup. Do not duplicate tracking writes or call the device parser implementation directly.

=== aiarmada/membership/core rules ===

# Membership

Membership owns applications, invitations and membership-role reconciliation. Call `AIArmada\Membership\Actions\AddMemberAction::run()`, `RemoveMemberAction::run()`, `ChangeMemberRoleAction::run()` and `SyncMembershipRolesAction` through the container. The subject must expose a belongs-to-many members relationship; use the `HasMembers` trait. Resolve owner scope before mutation, serialize changes under the subject row lock, and preserve the host subject's membership invariants. Invitation delivery, application lifecycle events and notifications, and `MembershipHook` callbacks occur after the outermost transaction commits. Use `MembershipMutationGuard` for synchronous invariant checks; hooks observe committed mutations and must not be used to veto writes. Do not add compatibility aliases for moved classes.

Register invitation transport and verifier implementations through `AIArmada\Membership\Support\InvitationChannelManager`; built-in email adapters live under `AIArmada\Membership\Drivers`.

The `membership:sync-roles` command is registered from `AIArmada\Membership\EntryPoints\Commands\SyncRolesCommand` and delegates role reconciliation to `SyncMembershipRolesAction`.

Only one pending application per subject and applicant is allowed. The database-generated pending guard preserves all terminal application history without preventing subsequent applications or requiring lifecycle writers to maintain a second status field.

=== aiarmada/moderation/core rules ===

# Moderation

Use `AIArmada\Moderation\Actions\BlockEntityAction` and `RecordModerationAction` for writes. Use `HasBlocks` and `HasModerationActions` on persisted target models. Set explicit owner context before moderation; never accept arbitrary actor morph types from requests. Configure `moderation.actors.allowed_types`. Use `Block::query()->active()` for date-aware enforcement.

New blocks require a future expiry. A cancelled persistence operation is a failed moderation action, not a successful result.

=== aiarmada/orders/core rules ===

## Orders

- Use Orders contracts for payments, refunds, draft editing, and document issuance; do not write payment or refund totals from integrations.
- Preserve tenant scope and use the persisted order identity when locking or issuing documents.
- Payment and refund amounts are integer minor units. Never replace completed payment evidence with the order total.
- Use `Contracts\OrderInvoiceNumber` for persistent invoice identity; never mint a new number on every download.
- Keep Spatie PDF and Browsershot infrastructure in `Drivers\SpatieOrderDocumentRenderer`, bound through `Runtime\OrderDocumentRenderer`.
- Use `Runtime\OrderInvoiceDownload` for authorized invoice responses without importing feature internals or the PDF SDK.
- After-commit order event dispatch must restore the order owner. Each outbox claim writes a claim token and attempt number, revalidates the order lifecycle before dispatch, and never holds an order row lock through listener I/O. Success, failure, suppression, and dead-state updates are token-fenced so stale workers cannot finalize newer claims.
- `OrderPaid` carries a `settled` snapshot. Invoice creation requires that snapshot and revalidates live settlement; confirmation email markers are written only after successful synchronous delivery.

```php
use AIArmada\Orders\Contracts\OrderInvoiceNumber;

$number = app(OrderInvoiceNumber::class)->assign($orderId);
```

=== aiarmada/organizations/core rules ===

# Organizations

Organizations owns organization lifecycle and ownership invariants. Invoke CreateOrganizationAction, UpdateOrganizationAction, ArchiveOrganizationAction, RestoreOrganizationAction, SuspendOrganizationAction, MakeOrganizationPublicAction, MakeOrganizationPrivateAction and TransferOrganizationOwnershipAction. Resolve actor and organization explicitly; lifecycle mutations authorize under a row lock. The current.organization middleware alias establishes OwnerContext. Use AddOrganizationMemberAction, ChangeOrganizationMemberRoleAction, RemoveOrganizationMemberAction, InviteOrganizationMemberAction and RevokeOrganizationInvitationAction for actor-authorized organization membership mutations; only the ownership-transfer workflow may replace the owner.

Do not introduce compatibility wrappers, dual writes, or backfills.

=== aiarmada/persons/core rules ===

# Persons development

- `AIArmada\Persons\Models\Person` is a shared global identity, not a tenant/customer profile. Resolve configurable host model bindings through `Support\ModelResolver`; do not hardcode host namespaces or morph aliases.
- Use `Features\Identity\Actions\CreatePersonAction`, `UpdatePersonAction`, `SavePersonName` and `ReorderFeaturedPersonsAction` for identity changes. The person-name action maintains searchable identity and prevents reparenting.
- Delete titles, categories and issuers through `Features\Titles\Actions\DeleteTitle`, `DeleteTitleCategory` and `DeleteTitleIssuer` so dependent assignments are cleaned or nulled atomically.
- Use `Features\Titles\Actions\AssignTitleAction` and `ReorderTitleAction`, `Features\Credentials\Actions\AssignCredentialAction`, and `Features\Affiliations\Actions\SaveAffiliation` for their respective capabilities. Models for these capabilities are in their owning feature.
- Validate institution and country references through `Support\PersonsModelReferenceGuard`. Shared person identity does not bypass ownership checks for referenced or attaching records.

- Person DTOs in `AIArmada\Persons\Data` are immutable and framework-independent. Use feature-owned `PersonDataMapper`, `TitleDataMapper`, `CredentialDataMapper` and `AffiliationDataMapper` queries to map persisted models into DTOs; serialize with `toArray()` or JSON.

=== aiarmada/promotions/core rules ===

# promotions

Promotions owns automatic campaigns and promotion targets. Use `AIArmada\Promotions\Runtime\PromotionServiceInterface` for applicability and the concrete CreatePromotion, UpdatePromotion, DeactivatePromotion and DeletePromotion actions for administration. Fixed discounts use integer minor units; promotion percentage values are whole percentages. Voucher issuance converts these into voucher basis points, checks the shared connection through the Lifecycle `VoucherCatalog` API and enforces matching promotion and voucher ownership. Fulfillment must count each order's promotion usage once; order metadata writes belong to Orders. Never directly increment usage from UI or checkout callbacks.

=== aiarmada/references/core rules ===

# References

References is a focused Dune package. Use owner-scoped Reference queries and the concrete actions for contributor sync and status transitions. A work owns authorship; editions and parts inherit it. Use explicit global owner context for global writes. Reference saves validate hierarchy, publication, owner, and fields even through quiet saves; saveOrIgnore keeps the same path. Deleting a reference locks the tree root, validates cancellations before writes, and defers media file removal plus deleted events until commit. Do not bulk-delete or bulk-update reference rows.

=== aiarmada/referrals/core rules ===

# Referrals development

- Resolve tenant writes through the owning ReferralProgram using ReferralProgramGuard. Invite and reward IDs alone do not authorize access.
- CreateReferralProgram and UpdateReferralProgram validate program attributes. Use TransitionReferralProgramStatus for locked lifecycle changes.
- CreateReferralInvite returns an action result containing the invite and a one-time plaintext token; do not log or persist the token. AcceptReferralInvite and ResolveReferralInviteLandingAction share the locked acceptance path; bind VerifiedReferralContactReader to the host's current verified-contact lookup.
- QualifyReferral freezes the reward intent. FulfillReferralReward and ReverseReferralReward own reward state transitions and metadata writes.
- Implement ReferralRewardFulfillment and ReferralAffiliateResolver with immutable AIArmada\Referrals\Data\ReferralRewardContext. Return ReferralFulfillmentResult; never mutate referral rows in a driver.
- Affiliates, Rewards, and Vouchers own their respective settlement ledgers. Use deterministic keys and preserve the host's owner context. A failed adapter must not leave partial database writes.
- Run referrals:expire-invites for bounded owner-scoped expiration.

=== aiarmada/rewards/core rules ===

# Rewards

Rewards owns program terms, enrollment, entitlements, awards, points and financial ledgers. Use named Actions for every durable mutation. Queue entry points live in `AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs`; dispatch `EvaluateRewardEntitlementJob` or `RecheckRewardAwardsJob` only for the committed source fact. Source facts are resolved through `AIArmada\Rewards\Contracts\RewardSourceFactReader`.

For cross-package points entitlement evaluation and reversal, inject `AIArmada\Rewards\Features\Entitlements\Api\RewardPointsEntitlementApi` rather than querying awards or dispatching correction actions directly. Use the owning feature APIs for program locks, enrollment consent, payout snapshots, points operations, and benefit recovery. Feature-owned Eloquent records are not integration contracts. Preserve owner scope, idempotency, immutable financial evidence, operation keys, and lock order. Do not create compatibility aliases for moved classes.

Read budget and benefit stock balances through `AIArmada\Rewards\Features\Finance\Api\RewardBudgetReadApi` and `AIArmada\Rewards\Features\Benefits\Api\RewardBenefitStockReadApi`; both validate the current program owner scope before reading the ledger.

Payout snapshot and benefit recovery APIs enforce program ownership independently of their callers. Benefit recovery also validates catalog-item scope; locking recovery reads require the caller's transaction.

Source correction sweeps and referral points settlement respect an existing owner context. Only ownerless system enumeration fans out across programs; scoped correction reports never expose foreign awards.

=== aiarmada/seating/core rules ===

# Seating

Seating owns seat maps, sections, seats, holds and allocations. Use `EnsureSeatHoldAction` for hold creation, `ConvertHoldsToAllocationsAction` for conversion, `EnsureSectionAllocationAction` for shared-capacity allocation, and `ReleaseAllocationsAction` for release. Cross-feature callers use `MapsApi` and `ReservationsApi`; the allocator and Livewire component delegate through those APIs. Preserve owner scoping, deterministic lock order, and owner-scoped layout caching. Livewire selections are not reservations.

=== aiarmada/signals/core rules ===

# Signals development

- Use owner-scoped feature APIs for mutations: Ingestion owns properties and interaction rules, Reporting owns goals, segments and saved reports, and Alerts owns alert rules and read state.
- Resolve the owner context before reading or writing analytics. A report filter does not authorize access.
- Use `AIArmada\Signals\Features\Reporting\Api\DashboardRead` for dashboard summaries, trends and registered report summaries. Pass a tracked-property ID, not a model.
- Use `AIArmada\Signals\Features\Reporting\Api\SegmentOptions` for active segment choices.
- Use `AIArmada\Signals\Features\Ingestion\Api\SignalIngestion` with a tracked-property ID and explicit trust flag for application-owned event producers. The result is an immutable receipt.
- Browser ingestion is non-financial; trusted HTTP outcomes require a signed server request. Direct untrusted ingestion enforces the browser event policy and structural limits; application-owned endpoints must still enforce request byte limits, authentication, and rate limits.
- Use `AIArmada\Signals\Support\Http\SignalsBrowserContextManager` with the explicit request for request-local browser context integration, and the Ingestion `*ReportRead` interfaces for typed report summaries and rows. Filament database-backed tables use owner-scoped `SignalEvent` and `SignalSession` report query entry points; never import the internal report services from siblings.
- Browser page properties are composable: implement `AIArmada\Signals\Features\Browser\Api\BrowserPagePropertyContributor` and register it on `BrowserPagePropertyRegistry` instead of replacing the `BrowserPageProperties` binding.
- Keep external transports behind package contracts and drivers. Do not write another feature's tables directly.

- Discover configured event names, source authorization, sensitivity, supported metrics and dimensions with `php artisan signals:catalog`. Use `EventCatalog` and `AnalyticsRead` / `AnalyticsQuery` from the Ingestion API rather than generating SQL.
- Privacy policies are configured per purpose under `signals.features.privacy.purposes` (`analytics`, `marketing`, `identity_linkage`, `precise_location`, `experience_recording`), each defaulting to `PurposePolicy::Required` (`'required' | 'anonymous'` for `analytics` only, otherwise fail-closed to `'required'`; `'exempt' | 'disabled'`). Use `PrivacyPolicyResolver` / `PrivacyPostureRead` to inspect effective policies, GPC/DNT modes (`BrowserSignalMode`: `ignore`, `suppress_implicit`, `override_all`), `policy_version`, identifier strategy (`BrowserIdentifierStrategy`: `cookie`, `ephemeral_hash`, `stateless`), IP treatment (`IpTreatmentMode`: `drop`, `truncate`, `keyed_hash`, `raw`), property filter rules (`features.privacy.properties.*`), tiered retention (`retention.days.{ip,geo,anonymize_raw,consent_audit,...}`), and k-anonymity (`reporting.privacy.{min_cohort_size,suppression_scope}`).
- Use `ConsentAdministration` for host-authorized decisions (with optional `ConsentDecisionContext`; analytics grants are never forced—callers may grant non-analytics purposes independently) and `ConsentRead` (`policy()`, `revision()`, `allows()`, `grantedPurposes()`, `reconsentRequired()`) to inspect state. Every grant, rejection, withdrawal, and erasure appends to `signal_consent_events`. Use `ConsentTokenResolver` to supply the original token; never synthesize grants or replace a stale revision on retries. Any explicit consent credential fails closed without falling back to implicit anonymous/exempt policies.
- Use `SubjectAdministration` (`export`/`exportSubject` including `consent_events`, `anonymize`/`anonymizeSubject`, `delete`/`deleteSubject`) for single- and cross-property DSAR and erasure.
- Browser consent gate config lives at `signals.integrations.browser.consent.*` (`route_prefix`, `purposes`, `expiry_days`/`max_expiry_days`, `policy_url`, `return_url`, `cookie`, `csp_nonce`, `copy`) with POST contract `action=accept_all|reject_all|save` + `purposes[]`, unconditional `EncryptCookies` on the five browser collect routes, and tracker APIs `window.Signals.updateConsent`/`withdrawConsent`. Changes to privacy config and schemas are clean-break: no legacy aliases, shims, or backfills. Never claim relaxed settings (`exempt`, `raw` IP, `min_cohort_size = 0`) establish legal compliance automatically.
- Keep browser, native and trusted financial sources distinct. Use `TrustedSignalAcceptance` for application-owned deferred trusted observations, and preserve source transaction ownership, idempotency and explicit reporting currency.
- Use `SubjectExplorerRead` only after separate subject-level authorization; export and scheduled report access must recheck owner, property, requester and permissions.
- For native clients, use the shared mobile/Expo adapter with encrypted bounded storage; revoke on logout or consent withdrawal and rotate opaque identifiers. Do not merge identities across unrelated consent subjects.
- Use `IdentityLinkAdministration` only from an authenticated and authorized host flow that verifies the property, consent subject and account. Never expose a generic client-controlled identity-linking endpoint; deny claims owned by another grant and rotate installation identifiers on account changes.
- Explicit source property configuration fails closed when absent, inactive or foreign-owned; do not substitute another property or manufacture consent. Inspect inbox and projection health with `php artisan signals:health`; operate the inbox and projection workers separately.

=== aiarmada/ticketing/core rules ===

# Ticketing

Ticketing owns ticket types, component and product bundles, passes, holders and transfer records. Use `IssuePassesAction` for issuance, `IssuePassesForOrderAction` for idempotent order fulfillment, the lifecycle actions for atomic transitions, and the dedicated transfer actions. Transfer notifications and bulk notification jobs carry immutable DTOs; restore owner context before reading holders. Maintain owner context for all mutations, especially asynchronous fulfillment. Do not issue additional passes on retries.

=== aiarmada/vouchers/core rules ===

# vouchers

Lifecycle owns vouchers, usage records and lookup caching. Wallet owns wallet records; CartIntegration owns reservation caching and cart integration. Use `AIArmada\Vouchers\Runtime\VoucherServiceInterface` or the Voucher facade for business operations. Use the Lifecycle `Api\VoucherBatchIssuer` for batch issuance and `Api\VoucherAvailability` / `Api\VoucherDepletion` with exact voucher IDs for state transitions. Use `Api\VoucherCreator` for creation and `Api\VoucherUpdater` with exact voucher IDs for updates; both return immutable `VoucherData`. Use `Api\VoucherDeletion` with exact voucher IDs for single or atomic batch deletion. Use the Wallet `Api\WalletEntryDeletion` and `Api\WalletTimestampTransition` with exact wallet entry IDs for atomic mutations, and `Api\WalletRemoval` with holder identity. Use Lifecycle `Api\VoucherUsageRecorder` with a `CommerceSupport\Data\RecordReference` redeemer and optional exact voucher ID; it returns immutable `VoucherUsageData`. Use Lifecycle `Api\VoucherRedemption` for manual and order redemption. Use Wallet `Api\WalletClaim` with a holder reference; it returns immutable `Data\WalletClaimData`, including whether a new entry was created. Do not import private feature actions or snapshot mappers. `Data\VoucherData` is an immutable snapshot with `Data\VoucherType` and `Data\VoucherStatus` enums. Use canonical snake_case array keys, integer minor units for money, and integer basis points for percentages. Resolve owner context explicitly for mutations. Usage recording enforces assignee, currency, validity, manual redemption permission, usage limits and idempotency. Never treat reservation cache entries as committed usage. Usage history returns a list of immutable `Data\VoucherUsageData` snapshots, newest first, with a default limit of 100 and a maximum of 1,000. It does not return Eloquent models or lazy-load redeemers.

Cart condition extensions are declared in the CartIntegration feature manifest and registered through the package extension registry. Dynamic voucher rule metadata must contain both `voucher_code` and `voucher_id`; use the validated voucher snapshot as the canonical identity. Never re-resolve an already selected voucher by code alone. Checkout currency must match voucher currency, and explicitly malformed eligibility rules fail closed.

=== dedoc/scramble/core rules ===

## Scramble

This project uses `dedoc/scramble` to generate OpenAPI documentation from application code. Prefer inference over redundant annotations.

Follow the `scramble-development` skill when changing API endpoints or the resources, FormRequests, shared types, and authentication they use, or when configuring or troubleshooting Scramble documentation.

=== spatie/laravel-activitylog/core rules ===

## Activitylog

- `spatie/laravel-activitylog` logs model events and manual activities to a database table, with subjects, causers, tracked attribute changes, and custom properties.
- Always activate the `activitylog-development` skill when working with activity logging or any code that uses the `LogsActivity`, `CausesActivity`, or `HasActivity` traits, `LogOptions`, the `Activity` model, or the `activity()` helper.
- If the skill is unavailable, read `vendor/spatie/laravel-activitylog/resources/boost/skills/activitylog-development/SKILL.md` before making changes.

=== aiarmada/dune/core rules ===

<!-- dune:guidelines:start -->

# Dune

Agent-first: minimize architectural ambiguity. One canonical path per responsibility. Laravel-native first: prefer native Laravel features and APIs over custom alternatives unless native Laravel hurts performance; see `laravel-native-first.md` in `dune-development`. Laravel owns runtime behavior; Dune provides development-time navigation and proven structural boundaries, not runtime interpretation.
Composer require alone does not publish agent context. Read `bootstrap-and-conversion.md`; use `vendor/bin/dune install --dry-run`, then install. Use `dune-development`; sync after Boost.
Run `vendor/bin/dune rules`, inventory, doctor, diagnose. Dev-only; confirmed violations and tool failures block; verify unknown evidence; no suppressions or legacy. `vendor/bin/dune ci` enforces PHPStan Level 8 (only `missingType.generics` ignored), tests and native boundaries; run consumer-owned quality and behavioral checks as applicable.
Use the `dune-development` no-comments review before handing off source changes.

<!-- dune:guidelines:end -->

=== pestphp/pest-plugin-agent/core rules ===

## Pest Agent Plugin

`vendor/bin/pest --agent="<code>"` runs a one-off Pest assertion without creating a test file — the fastest way to verify that a change actually works (a route response, a model relationship, a rendered page, a form submission, mail firing, a screenshot, JavaScript errors, and so on).

### ALWAYS load the skill first

Whenever the user asks you to check, verify, confirm, or "make sure" something **works** — and it can be exercised on a route, page, form, model, job, mail, notification, or screenshot — you **MUST** load the **`pest-plugin-agent` skill before doing anything else**. Do not reach for a shell command, a throwaway test file, or manual reasoning first. This includes prompts like "verify the login form works", "did my change break X", "screenshot the homepage", "check this route returns 200", "make sure the mail fires", "is the form working", or any behavioral check after a Blade, Livewire, CSS, or JS change. Load the skill, then follow it exactly.

### NEVER fight shell escaping — use SINGLE outer quotes

Inline the snippet, but wrap it in **single** quotes, not double. Single quotes tell the shell to interpret nothing, so `$variables`, `\App\Models\User`, backticks, and `!` all pass through to PHP literally — **there is nothing to escape.** Use double quotes for PHP string literals inside:

```bash
vendor/bin/pest --agent='$user = \App\Models\User::factory()->create(); visit("/login")->type("email", $user->email)->press("Log in")->assertPathIs("/dashboard");'
```

Double outer quotes are the trap the shell springs on you — `--agent="…$user…"` makes the shell interpolate `$user` to nothing. Never do that, and never hand-escape `\$`.

The one thing single quotes can't contain is a literal single quote (an apostrophe in the PHP). Only then, fall back to a file: **Write** the snippet to a `.php` file (plain body statements — no `<?php`, no `use`, fully qualified class names) and run `vendor/bin/pest --agent="$(cat /path/to/snippet.php)"`. `"$(cat …)"` passes the contents verbatim without re-parsing. The plugin resolves the test suite's `uses`/namespace itself, so the file's location does not matter (a scratch/temp path is fine — it need not live under `tests/`).

### Browser checks require the browser plugin — ask before installing

Whenever the request can only be answered in a real browser — "does login work", "is the page responsive", "screenshot the homepage", "check the mobile layout", "does the button click through", "are there JS/console errors", or any visual/interaction check — the `visit()` browser API is needed. It comes from a **separate** package, `pestphp/pest-plugin-browser`, which is powered by Playwright.

If `visit()` is undefined (or the package is not installed), **do not install it silently — ask the user for permission first**, since it pulls in Node/Playwright dependencies and downloads browser binaries. Explain that the browser check needs it and confirm before running these commands:

```bash
composer require pestphp/pest-plugin-browser --dev   # the browser plugin (needs Node.js)
npm install playwright@latest                         # Playwright driver
npx playwright install                                # download the browser binaries
```

Once the user approves and it's installed, add `tests/Browser/Screenshots` to `.gitignore` so captured screenshots aren't committed. Browser assertions then run through the same `vendor/bin/pest --agent='…'` flow:

```bash
vendor/bin/pest --agent='visit("/login")->type("email", "test@example.com")->type("password", "password")->press("Log in")->assertPathIs("/dashboard");'
vendor/bin/pest --agent='visit("/")->on()->mobile()->screenshot(fullPage: false, filename: "home-mobile");'
```

For full usage — backend examples, browser testing, screenshots, responsive checks, combining frontend and backend assertions, RefreshDatabase guidance, and pitfalls — load the **`pest-plugin-agent` skill**.

=== spatie/guidelines-skills/core rules ===

# Project Coding Guidelines

- This codebase follows Spatie's coding guidelines.
- Always activate the `spatie-laravel-php` skill when writing, editing, reviewing, or formatting Laravel or PHP code.
- Always activate the `spatie-javascript` skill when writing, editing, reviewing, or formatting JavaScript or TypeScript code.
- Always activate the `spatie-version-control` skill when creating commits, branches, or managing Git operations.
- Always activate the `spatie-security` skill when configuring security, signing commits, reviewing authentication, or setting up servers and databases.

</laravel-boost-guidelines>

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

When the user types `/graphify`, invoke the `skill` tool with `skill: "graphify"` before doing anything else.

Rules:
- For codebase questions, first run `graphify query "<question>"` when graphify-out/graph.json exists. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- Dirty graphify-out/ files are expected after hooks or incremental updates; dirty graph files are not a reason to skip graphify. Only skip graphify if the task is about stale or incorrect graph output, or the user explicitly says not to use it.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).

For development dependency updates, run `composer sync:dev` after Composer resolves dependencies. This republishes Boost resources, synchronizes Dune and checks its installation. Production-only Composer updates do not execute development tooling.
