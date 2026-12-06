<?php

use AIArmada\Addressing\Features\Geography\Models\AddressAreaStateLink;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\Api\RegistrationScope;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\Series;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\References\Models\Reference;
use App\Models\User;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

function adminApiEventTerm(string $taxonomyCode, string $name): EventTerm
{
    $taxonomy = EventTaxonomy::query()->firstOrCreate(
        ['code' => $taxonomyCode],
        [
            'name' => ucfirst($taxonomyCode),
            'description' => null,
            'is_hierarchical' => false,
            'is_active' => true,
        ],
    );

    return EventTerm::query()->firstOrCreate(
        [
            'event_taxonomy_id' => $taxonomy->getKey(),
            'code' => Str::slug($name),
        ],
        [
            'name' => $name,
            'sort_order' => 0,
            'is_active' => true,
        ],
    );
}

function ensureAdminApiMalaysiaCountryExists(): string
{
    return (string) ensureTestMalaysiaCountry()->getKey();
}

/**
 * @return array{
 *     country_id: string,
 *     state_id: string,
 *     district_area_id: string,
 *     subdivision_area_id: string,
 *     subdistrict_name: string
 * }
 */
function ensureAdminApiSubdistrictFixtures(): array
{
    $suffix = Str::lower(Str::random(8));
    $subdistrictName = 'Admin API Mukim '.$suffix;
    $geo = createTestPackageGeography(
        'Admin API Negeri '.$suffix,
        'Admin API Daerah '.$suffix,
        $subdistrictName,
    );

    AddressAreaStateLink::query()->firstOrCreate([
        'address_area_id' => $geo['area_tree_root']->getKey(),
        'state_id' => $geo['state']->getKey(),
    ]);

    return [
        'country_id' => (string) $geo['country']->getKey(),
        'state_id' => (string) $geo['state']->getKey(),
        'district_area_id' => (string) $geo['district']->getKey(),
        'subdivision_area_id' => (string) $geo['subdistrict']->getKey(),
        'subdistrict_name' => $subdistrictName,
        'area_tree_root_id' => (string) $geo['area_tree_root']->getKey(),
    ];
}

function adminApiUser(string $role): User
{
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    if (! Role::query()->where('name', $role)->where('guard_name', 'web')->exists()) {
        $roleRecord = new Role;
        $roleRecord->forceFill([
            'id' => (string) Str::uuid(),
            'name' => $role,
            'guard_name' => 'web',
        ])->save();
    }

    $user = User::factory()->create();
    $user->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $user;
}

/**
 * @param  array{
 *     institution: Institution,
 *     person: Person,
 *     reference: Reference,
 *     series: Series,
 *     domain_tag: EventTerm,
 *     discipline_tag: EventTerm
 * }  $fixtures
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function adminApiEventPayload(array $fixtures, array $overrides = []): array
{
    return array_replace([
        'title' => 'Admin API Event Created',
        'event_date' => '2026-05-20',
        'prayer_time' => EventPrayerTime::LainWaktu->value,
        'custom_time' => '20:00',
        'end_time' => '22:00',
        'timezone' => 'Asia/Kuala_Lumpur',
        'event_format' => EventFormat::Hybrid->value,
        'visibility' => EventVisibility::Public->value,
        'event_url' => 'https://example.com/events/admin-api-event-created',
        'live_url' => null,
        'recording_url' => 'https://example.com/recordings/admin-api-event-created',
        'gender' => EventGenderRestriction::All->value,
        'age_group' => [EventAgeGroup::AllAges->value],
        'children_allowed' => true,
        'is_muslim_only' => true,
        'event_category_ids' => [eventCategoryId('lain_lain')],
        'domain_tags' => [(string) $fixtures['domain_tag']->getKey()],
        'discipline_tags' => [(string) $fixtures['discipline_tag']->getKey()],
        'source_tags' => [],
        'issue_tags' => [],
        'references' => [(string) $fixtures['reference']->getKey()],
        'primary_organizer_id' => (string) $fixtures['institution']->getKey(),
        'institution_id' => (string) $fixtures['institution']->getKey(),
        'series' => [(string) $fixtures['series']->getKey()],
        'persons' => [(string) $fixtures['person']->getKey()],
        'other_key_people' => [
            [
                'role_code' => 'moderator',
                'display_name' => 'Admin API Moderator',
                'visibility' => 'public',
                'notes' => 'Will host the session.',
            ],
        ],
        'registration_required' => true,
        'registration_mode' => RegistrationScope::Event->value,
        'status' => 'draft',
    ], $overrides);
}
