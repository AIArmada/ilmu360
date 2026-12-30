<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\Series;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\References\Models\Reference;
use App\Models\PassportUser;
use App\Models\User;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

function ensureMcpMalaysiaCountryExists(): string
{
    return (string) ensureTestMalaysiaCountry()->getKey();
}

function adminPassportUser(User $user): PassportUser
{
    return PassportUser::query()->findOrFail($user->getKey());
}

function adminMcpUser(string $role): User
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

    return $user->fresh();
}

/**
 * @return array{filename: string, mime_type: string, content_base64: string}
 */
function adminMcpImageDescriptor(string $name): array
{
    $upload = fakeGeneratedImageUpload($name, 640, 480);
    $contents = file_get_contents((string) $upload->getRealPath());

    if (! is_string($contents) || $contents === '') {
        throw new RuntimeException('Unable to create MCP image descriptor.');
    }

    return [
        'filename' => $name,
        'mime_type' => 'image/png',
        'content_base64' => base64_encode($contents),
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function configureGithubIssueReportingForMcp(array $overrides = []): void
{
    config()->set('services.github.issues', array_replace([
        'enabled' => true,
        'token' => 'github-token',
        'api_base' => 'https://api.github.com',
        'api_version' => '2026-03-10',
        'repository_owner' => 'AIArmada',
        'repository_name' => 'ilmu360',
        'base_branch' => 'main',
        'custom_agent' => null,
        'custom_instructions' => 'Use repository tests and conventions when following up.',
        'admin_model' => 'GPT-5.4',
        'admin_model_fallbacks' => ['GPT-5.2-Codex', 'Auto'],
        'admin_copilot_assignment_enabled' => true,
        'copilot_assignee' => 'copilot-swe-agent[bot]',
    ], $overrides));
}

function adminMcpEventTerm(string $taxonomyCode, string $name): EventTerm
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
function adminMcpEventPayload(array $fixtures, array $overrides = []): array
{
    return array_replace([
        'title' => 'Admin MCP Event Created',
        'event_date' => '2026-05-27',
        'prayer_time' => EventPrayerTime::LainWaktu->value,
        'custom_time' => '20:00',
        'end_time' => '22:00',
        'timezone' => 'Asia/Kuala_Lumpur',
        'event_format' => EventFormat::Hybrid->value,
        'visibility' => EventVisibility::Public->value,
        'event_url' => 'https://example.com/events/admin-mcp-event-created',
        'live_url' => null,
        'recording_url' => 'https://example.com/recordings/admin-mcp-event-created',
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
                'display_name' => 'Admin MCP Moderator',
                'visibility' => 'public',
                'notes' => 'Will host the session.',
            ],
        ],
        'registration_required' => true,
        'status' => 'draft',
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function adminMcpStableEvent(array $overrides = []): Event
{
    $startsAt = now()->addDays(14)->setTimezone('UTC')->startOfHour();

    $event = Event::factory()->create(array_replace([
        'institution_id' => Institution::factory(),
        'title' => 'Admin MCP Stable Event',
        'description' => null,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHours(2),
        'timezone' => 'Asia/Kuala_Lumpur',
        'timing_mode' => TimingMode::Absolute->value,
        'prayer_reference' => null,
        'prayer_offset' => null,
        'prayer_display_text' => null,
        'event_category_ids' => [eventCategoryId('lain_lain')],
        'gender' => EventGenderRestriction::All->value,
        'age_group' => [EventAgeGroup::AllAges->value],
        'children_allowed' => true,
        'delivery_mode' => EventFormat::InPerson->value,
        'visibility' => EventVisibility::Public->value,
        'status' => 'draft',
        'published_at' => null,
        'live_url' => null,
        'recording_url' => null,
        'is_muslim_only' => true,
    ], $overrides));

    $event->setPrimaryOrganizer(Institution::query()->findOrFail((string) $event->institution_id));

    $event->accessPolicy()->delete();

    return $event->fresh();
}
