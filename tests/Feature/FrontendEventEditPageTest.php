<?php

declare(strict_types=1);

use AIArmada\Events\Data\EventFormat;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(EventRoleSeeder::class);
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function frontendEventEditEvent(Institution $institution): Event
{
    $event = Event::factory()->for($institution)->create([
        'title' => 'Frontend Editable Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subMinute(),
        'delivery_mode' => EventFormat::InPerson,
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'starts_at' => now()->addDays(4)->setTime(20, 0),
        'ends_at' => now()->addDays(4)->setTime(22, 0),
        'timing_mode' => TimingMode::Absolute,
    ]);
    $event->setPrimaryOrganizer($institution);
    $event->syncLanguages([languageId('ms')]);

    return $event->refresh();
}

it('removes the legacy frontend event editor route', function (): void {
    expect(Route::has('dashboard.events.edit'))->toBeFalse()
        ->and(Route::has('dashboard.events.schedule'))->toBeFalse();

    $this->get('/dashboard/majlis/'.Illuminate\Support\Str::uuid().'/sunting')->assertNotFound();
    $this->get('/dashboard/majlis/'.Illuminate\Support\Str::uuid().'/jadual')->assertNotFound();
});

it('serves scoped event editing from the urus panel', function (): void {
    config(['events.features.owner.enabled' => false]);

    $institution = Institution::factory()->create(['status' => 'verified']);
    $event = frontendEventEditEvent($institution);
    $maintainer = User::factory()->create();
    addTestMember($institution, $maintainer, MemberRole::Admin);
    $tenant = activateUrusTenant($institution);

    $url = EventResource::getUrl('edit', ['record' => $event->getKey()], panel: 'urus', tenant: $tenant);

    $this->actingAs($maintainer)
        ->get($url)
        ->assertSuccessful()
        ->assertSee($event->title);
});

it('forbids viewer members from the urus event editor', function (): void {
    config(['events.features.owner.enabled' => false]);

    $institution = Institution::factory()->create(['status' => 'verified']);
    $event = frontendEventEditEvent($institution);
    $viewer = User::factory()->create();
    addTestMember($institution, $viewer, MemberRole::Viewer);
    $tenant = activateUrusTenant($institution);

    $url = EventResource::getUrl('edit', ['record' => $event->getKey()], panel: 'urus', tenant: $tenant);

    $this->actingAs($viewer)
        ->get($url)
        ->assertForbidden();
});
