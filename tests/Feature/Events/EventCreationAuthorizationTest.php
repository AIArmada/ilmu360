<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Organizations\Models\Organization;
use App\Features\Events\Actions\Changes\CreateReplacementDraftAction;
use App\Features\Events\Api\AdminEventWriter;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\EntryPoints\Filament\Resources\Events\Pages\CreateEvent;
use App\Features\Events\Models\Event;
use App\Features\Events\Policies\EventPolicy;
use App\Features\Institutions\Models\Institution;
use App\Features\Organizations\Api\OrganizationAccess;
use App\Features\Organizations\Api\OrganizationCommands;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\References\Models\Reference;
use App\Models\User;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ScopedMemberRolesSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $this->seed(EventRoleSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(ScopedMemberRolesSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('allows organization event creation only through selected organization authority', function (): void {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Generic Create Org']);
    addTestMember($organization, $editor, MemberRole::Editor);

    $policy = app(EventPolicy::class);

    expect(app(OrganizationAccess::class)->canCreateEvent((string) $owner->getKey(), (string) $organization->getKey()))->toBeTrue()
        ->and(app(OrganizationAccess::class)->canCreateEvent((string) $editor->getKey(), (string) $organization->getKey()))->toBeFalse()
        ->and($policy->create($owner))->toBeFalse()
        ->and($policy->create($editor))->toBeFalse();

    activateUrusTenant($organization);

    expect($policy->create($owner))->toBeTrue()
        ->and($policy->create($editor))->toBeFalse();

    $this->actingAs($editor);
    expect(EventResource::canCreate())->toBeFalse();

    $this->actingAs($owner);
    expect(EventResource::canCreate())->toBeTrue();
});

it('rolls back an event creation when a scoped creator cannot approve it', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $editor = User::factory()->create();
    addTestMember($institution, $editor, MemberRole::Editor);

    $venue = Venue::factory()->create(['status' => 'verified']);
    $speaker = Person::factory()->create(['status' => 'verified']);
    $date = now()->addDays(10)->toDateString();

    $payload = [
        'title' => 'Rollback Approved Event Creation',
        'status' => 'approved',
        'visibility' => 'public',
        'event_format' => EventFormat::InPerson->value,
        'event_date' => $date,
        'prayer_time' => EventPrayerTime::LainWaktu->value,
        'custom_time' => '10:00',
        'end_date' => $date,
        'end_time' => '11:00',
        'timezone' => 'Asia/Kuala_Lumpur',
        'schedule_kind' => 'single',
        'primary_organizer_id' => (string) $institution->getKey(),
        'venue_id' => (string) $venue->getKey(),
        'persons' => [(string) $speaker->getKey()],
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'gender' => EventGenderRestriction::All->value,
        'age_group' => [EventAgeGroup::AllAges->value],
    ];

    expect(fn () => app(AdminEventWriter::class)->save($payload, (string) $editor->getKey()))
        ->toThrow(AuthorizationException::class)
        ->and(Event::query()->where('title', 'Rollback Approved Event Creation')->exists())->toBeFalse();
});

it('blocks organization event cloning and replacement drafts without organization creation authority', function (): void {
    $orgOwner = User::factory()->create();
    $actor = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($orgOwner, ['name' => 'Clone Guard Org']);
    $event = Event::factory()->create([
        'status' => 'approved',
        'owner_type' => (new Organization)->getMorphClass(),
        'owner_id' => (string) $organization->getKey(),
    ]);
    addTestMember($event, $actor, MemberRole::Owner);

    $this->actingAs($orgOwner);
    activateUrusTenant($organization);

    expect(EventResource::canClone($event, $actor))->toBeFalse()
        ->and(EventResource::canClone($event, $orgOwner))->toBeTrue()
        ->and(fn () => app(CreateReplacementDraftAction::class)->handle($event, $actor))
        ->toThrow(AuthorizationException::class);

    $eventCount = Event::query()->count();

    app(OrganizationCommands::class)->suspend((string) $organization->getKey(), (string) $orgOwner->getKey());

    expect(EventResource::canClone($event, $orgOwner))->toBeFalse()
        ->and(fn () => app(CreateReplacementDraftAction::class)->handle($event, $orgOwner))
        ->toThrow(AuthorizationException::class)
        ->and(Event::query()->count())->toBe($eventCount);
});

it('lets an authenticated institution editor create an event through the Urus create page', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $editor = User::factory()->create();
    addTestMember($institution, $editor, MemberRole::Editor);
    $venue = Venue::factory()->create(['status' => 'verified']);
    $speaker = Person::factory()->create(['status' => 'verified']);
    $reference = Reference::factory()->create(['status' => 'verified']);
    $date = now()->addDays(10)->toDateString();

    activateUrusTenant($institution);

    OwnerContext::withOwner(null, function () use ($editor, $institution, $venue, $speaker, $reference, $date): void {
        $this->actingAs($editor);
        expect(EventResource::canCreate())->toBeTrue();

        $component = Livewire::actingAs($editor)->test(CreateEvent::class);
        $component->assertSuccessful();

        $component->fillForm([
            'title' => 'Urus Scoped Creation Event',
            'status' => 'draft',
            'visibility' => 'public',
            'event_format' => EventFormat::InPerson->value,
            'event_date' => $date,
            'prayer_time' => EventPrayerTime::LainWaktu->value,
            'custom_time' => '10:00',
            'end_date' => $date,
            'end_time' => '11:00',
            'timezone' => 'Asia/Kuala_Lumpur',
            'schedule_kind' => 'single',
            'primary_organizer_id' => (string) $institution->getKey(),
            'venue_id' => (string) $venue->getKey(),
            'persons' => [(string) $speaker->getKey()],
            'references' => [(string) $reference->getKey()],
            'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
            'gender' => EventGenderRestriction::All->value,
            'age_group' => [EventAgeGroup::AllAges->value],
        ]);

        $component->instance()->create();
    });

    $event = Event::query()->where('title', 'Urus Scoped Creation Event')->sole();

    expect((string) $event->status)->toBe('draft')
        ->and($event->created_by_type)->toBe($editor->getMorphClass())
        ->and((string) $event->created_by_id)->toBe((string) $editor->getKey())
        ->and($event->primaryOrganizerInvolvement?->involveable_id)->toBe((string) $institution->getKey())
        ->and($event->primaryOccurrence)->not->toBeNull();
});
