<?php

declare(strict_types=1);

use AIArmada\Events\Data\EventFormat;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\Api\AdminEventWriter;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Models\Event;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Models\User;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ScopedMemberRolesSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $this->seed(EventRoleSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(ScopedMemberRolesSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('forces the selected person as organizer despite a forged organizer id and isolates the new event', function (): void {
    $actor = User::factory()->create();
    $selectedPerson = Person::factory()->create(['name' => 'Selected Speaker', 'status' => 'verified']);
    $otherPerson = Person::factory()->create(['name' => 'Forged Speaker', 'status' => 'verified']);
    addTestMember($selectedPerson, $actor, MemberRole::Admin);
    addTestMember($otherPerson, $actor, MemberRole::Admin);

    $date = now()->addDays(12)->toDateString();
    $payload = [
        'title' => 'Selected Workspace Speaker Event',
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
        'primary_organizer_id' => (string) $otherPerson->getKey(),
        'persons' => [],
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'gender' => EventGenderRestriction::All->value,
        'age_group' => [EventAgeGroup::AllAges->value],
    ];

    $this->actingAs($actor);
    activateUrusTenant($selectedPerson);

    $eventId = app(AdminEventWriter::class)->save($payload, (string) $actor->getKey());

    $event = Event::query()
        ->withoutGlobalScope(App\Features\Events\Support\UrusEventVisibility::EVENT_SCOPE)
        ->withoutOwnerScope()
        ->whereKey($eventId)
        ->firstOrFail();

    $organizer = DB::table('event_involvements')
        ->where('event_id', $eventId)
        ->where('role_code', 'organizer')
        ->where('is_primary', true)
        ->first();

    expect((string) ($organizer->involveable_id ?? ''))->toBe((string) $selectedPerson->getKey())
        ->and((string) ($organizer->involveable_type ?? ''))->toBe('person')
        ->and(Event::query()->whereKey($eventId)->exists())->toBeTrue();

    activateUrusTenant($otherPerson);

    expect(Event::query()->whereKey($eventId)->exists())->toBeFalse();
});
