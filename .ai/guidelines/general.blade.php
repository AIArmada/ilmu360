## UI Tracking Review
When a task changes UI behavior/navigation/forms/filters/tabs/actions/state, evaluate product event tracking: curated high-signal intent/workflow transitions (not blanket clicks); server-side Signals for backend-confirmed outcomes; centralized Signals UI helper for frontend-only intent. Skip only purely cosmetic changes that alter no behavior, entry points, or paths.

## Spatie Laravel Data Adoption
Use `spatie/laravel-data` as a boundary-contract layer, not a default: API response DTOs for large/nested/reused payloads or public-mobile consistency; controller→action payloads only when large/nested/reused/shared. Start output-only (keys/nullability/nesting/status/errors unchanged + parity tests); treat input/validation refactors as behavior changes (contract tests first). Not for Livewire/Filament form state, simple readonly DTOs, tiny endpoints, or dynamic catalog/config payloads (prefer arrays/readonly objects) unless proven beneficial. When in doubt, fewer Data classes on stable boundaries.

---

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

# Event Classification (Package Taxonomies)

All event classification uses the events package taxonomy store — `EventTaxonomy` + `EventTerm` + `EventClassification`, read via `$event->classifications()`. There is no Spatie-tags layer: no `Tag` model, no `taggables` writes, no `/tags` alias (removed; it 404s).

- Vocabulary: `App\Features\Events\Api\EventTaxonomyCode` (`domain`, `discipline`, `source`, `issue` → label/description/color/icon) plus `EventCategoryCatalog` (hierarchical event categories); seed terms live in `App\Enums\TaxonomyTerm\*TermCode`.
- Sync: app `SyncEventClassificationsAction` (vocabulary adapter) → package synchronizer; payload keys `domain_tags` / `discipline_tags` / `source_tags` / `issue_tags` (+ `taxonomy_term_ids`, `event_category_ids`).
- Catalog: `/taxonomy-terms/{type}` is the canonical options endpoint (via `FrontendCatalogService::taxonomyTerms()`); user-created terms are `firstOrCreate`d active with `sort_order` 0.

---

# Timezone Handling (Critical)

Store UTC; resolve viewer tz per-request via `UserTimezoneResolver`; format via `UserDateTimeFormatter::format($date, 'h:i A')` / `::translatedFormat($date, 'l, j F Y')` — never `->format()` in public views (unless storage-tz output is intended) and never hardcode region tz (e.g. `Asia/Kuala_Lumpur`) in public query/filter logic. Date-only filters (`starts_after`, …): parse user-local date → UTC day boundaries (`parseUserDateToUtc`). Prayer labels (`Selepas Jumaat/Maghrib/Tarawih`): `prayer_display_text` keyword + `prayer_reference` mapping; `Tarawih` is label-only, not a `PrayerReference` value.

---

# Query Safety Notes

Qualify columns in reused scopes (`events.is_active`, not `is_active`) to survive joins. Public listings: explicitly constrain `status = approved` even with broader reusable scopes.

---

# Git Safety

Never run destructive git commands (`clean -fdx`, `reset --hard`, `checkout -- .`, `push --force`/`--delete`, `stash drop`/`clear`) or multi-commit operations without explicit per-command approval — ask first. Safe: `git stash` / `stash pop`.
