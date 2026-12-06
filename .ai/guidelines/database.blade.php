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
