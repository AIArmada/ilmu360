<?php

use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\VenueSpaceType;
use App\Features\Events\EntryPoints\Http\Data\EventPayloadData;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Places\Actions\Spaces\AttachInstitutionSpaceAction;
use App\Features\Places\Actions\Spaces\DetachInstitutionSpaceAction;
use App\Features\Places\Actions\Spaces\SaveSpaceAction;
use App\Features\Places\Actions\Spaces\SyncInstitutionSpacesAction;
use App\Features\Places\Api\SpaceEligibility;
use App\Features\Places\Api\SpaceWorkflow;
use App\Features\Places\EntryPoints\Filament\Resources\Spaces\Pages\EditSpace;
use App\Features\Places\EntryPoints\Filament\Resources\Spaces\RelationManagers\InstitutionsRelationManager;
use App\Features\Places\Models\Space;
use App\Features\Places\Models\Venue;
use App\Features\Places\Policies\SpacePolicy;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\VenueSpaceTypeSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

it('enforces catalog and owner-scoped space eligibility for every selected id', function (): void {
    $institution = Institution::factory()->create();
    $otherInstitution = Institution::factory()->create();
    $venue = Venue::factory()->create();
    $otherVenue = Venue::factory()->create();

    $catalog = Space::factory()->create(['venue_id' => null]);
    $institutionSpace = Space::factory()->create(['venue_id' => null]);
    $otherInstitutionSpace = Space::factory()->create(['venue_id' => null]);
    $venueSpace = Space::factory()->create(['venue_id' => $venue->getKey()]);
    $otherVenueSpace = Space::factory()->create(['venue_id' => $otherVenue->getKey()]);

    $institutionSpace->institutions()->attach($institution);
    $otherInstitutionSpace->institutions()->attach($otherInstitution);

    $resolver = app(SpaceEligibility::class);

    expect(array_keys($resolver->catalogOptions()))
        ->toContain((string) $catalog->getKey(), (string) $institutionSpace->getKey())
        ->not->toContain((string) $venueSpace->getKey())
        ->and(array_keys($resolver->institutionOptions((string) $institution->getKey())))->toContain((string) $catalog->getKey(), (string) $institutionSpace->getKey())->not->toContain((string) $otherInstitutionSpace->getKey(), (string) $venueSpace->getKey())
        ->and(array_keys($resolver->venueOptions((string) $venue->getKey())))->toContain((string) $venueSpace->getKey())->not->toContain((string) $catalog->getKey(), (string) $otherVenueSpace->getKey())
        ->and(fn (): mixed => $resolver->validateVenueSelection((string) $venue->getKey(), [
            (string) $venueSpace->getKey(),
            (string) $otherVenueSpace->getKey(),
        ]))->toThrow(ValidationException::class)
        ->and(fn (): mixed => $resolver->validateVenueSelection((string) $venue->getKey(), [
            (string) $catalog->getKey(),
        ]))->toThrow(ValidationException::class);
});

it('uses scoped slug uniqueness and stores venue ownership', function (): void {
    $this->seed(RoleSeeder::class);
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $venue = Venue::factory()->create();
    $otherVenue = Venue::factory()->create();
    $action = app(SaveSpaceAction::class);

    $catalog = $action->handle($administrator, ['name' => 'Catalog Hall', 'slug' => 'shared-hall']);
    $owned = $action->handle($administrator, [
        'name' => 'Venue Hall',
        'slug' => 'shared-hall',
        'venue_id' => $venue->getKey(),
    ]);
    $otherOwned = $action->handle($administrator, [
        'name' => 'Other Venue Hall',
        'slug' => 'shared-hall',
        'venue_id' => $otherVenue->getKey(),
    ]);

    expect($catalog->venue_id)->toBeNull()
        ->and($owned->venue_id)->toBe((string) $venue->getKey())
        ->and($otherOwned->venue_id)->toBe((string) $otherVenue->getKey())
        ->and(fn (): mixed => $action->handle($administrator, [
            'name' => 'Duplicate Venue Hall',
            'slug' => 'shared-hall',
            'venue_id' => $venue->getKey(),
        ]))->toThrow(ValidationException::class);
});

it('uses seeded taxonomy and preserves space names on event locations', function (): void {
    (new VenueSpaceTypeSeeder)->run();
    (new VenueSpaceTypeSeeder)->run();

    expect(VenueSpaceType::query()->where('code', 'hall')->count())->toBe(1);

    $space = Space::factory()->create([
        'name' => 'Historical Hall',
        'space_type' => 'hall',
    ]);
    $event = Event::factory()->create();

    $event->syncLocation(null, [(string) $space->getKey()]);

    $location = EventLocation::query()->where('event_id', $event->getKey())->firstOrFail();
    $hallType = VenueSpaceType::query()->where('code', 'hall')->firstOrFail();

    expect($location->space_name_snapshot)->toBe('Historical Hall')
        ->and((string) $location->venue_space_type_id)->toBe((string) $hallType->getKey());

    $space->update(['name' => 'Renamed Hall']);
    $event->syncLocation(null, [(string) $space->getKey()]);

    expect(EventLocation::query()->where('event_id', $event->getKey())->value('space_name_snapshot'))
        ->toBe('Historical Hall');

    $movedSpace = Space::factory()->create(['name' => 'Moved Hall', 'space_type' => 'hall']);
    $event->syncLocation(null, [(string) $movedSpace->getKey()]);

    expect(EventLocation::query()->where('event_id', $event->getKey())->value('space_name_snapshot'))
        ->toBe('Moved Hall');
});

it('rejects inactive taxonomy codes and institution links on venue-owned spaces', function (): void {
    $this->seed(RoleSeeder::class);
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    (new VenueSpaceTypeSeeder)->run();
    VenueSpaceType::query()->where('code', 'hall')->update(['is_active' => false]);

    $action = app(SaveSpaceAction::class);
    $venue = Venue::factory()->create();
    $institution = Institution::factory()->create();

    expect(fn (): mixed => $action->handle($administrator, [
        'name' => 'Invalid Type',
        'slug' => 'invalid-type',
        'space_type' => 'hall',
    ]))->toThrow(ValidationException::class)
        ->and(fn (): mixed => $action->handle($administrator, [
            'name' => 'Venue Institution Space',
            'slug' => 'venue-institution-space',
            'venue_id' => (string) $venue->getKey(),
            'institutions' => [(string) $institution->getKey()],
        ]))->toThrow(ValidationException::class);
});

it('uses institution pivot capacity overrides in event payloads', function (): void {
    $this->seed(RoleSeeder::class);
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $institution = Institution::factory()->create();
    $venue = Venue::factory()->create();
    $space = Space::factory()->create(['capacity' => 300]);
    $venueSpace = Space::factory()->create(['venue_id' => $venue->getKey(), 'capacity' => 300]);

    app(SaveSpaceAction::class)->handle($administrator, [
        'name' => $space->name,
        'slug' => $space->slug,
        'institutions' => [(string) $institution->getKey()],
        'institution_space_overrides' => [[
            'institution_id' => (string) $institution->getKey(),
            'capacity' => 120,
        ]],
    ], $space);

    $event = Event::factory()->create(['institution_id' => $institution->getKey()]);
    $event->syncLocation(null, [(string) $space->getKey()]);

    $payload = EventPayloadData::fromModel($event->fresh(['institution']))->toArray();

    expect(data_get($payload, 'institution_space.capacity'))->toBe(120);

    $venueEvent = Event::factory()->create([
        'institution_id' => $institution->getKey(),
        'default_venue_id' => $venue->getKey(),
    ]);
    $venueEvent->syncLocation((string) $venue->getKey(), [(string) $venueSpace->getKey()]);
    $venuePayload = EventPayloadData::fromModel($venueEvent->fresh(['institution']))->toArray();

    expect(data_get($venuePayload, 'institution_space'))->toBeNull()
        ->and(data_get($venuePayload, 'venue_space.capacity'))->toBe(300);
});

it('clears an institution capacity override when the selected override is removed', function (): void {
    $this->seed(RoleSeeder::class);
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $institution = Institution::factory()->create();
    $space = Space::factory()->create();

    app(SaveSpaceAction::class)->handle($administrator, [
        'name' => $space->name,
        'slug' => $space->slug,
        'institutions' => [(string) $institution->getKey()],
        'institution_space_overrides' => [[
            'institution_id' => (string) $institution->getKey(),
            'capacity' => 120,
        ]],
    ], $space);

    app(SaveSpaceAction::class)->handle($administrator, [
        'name' => $space->name,
        'slug' => $space->slug,
        'institutions' => [(string) $institution->getKey()],
        'institution_space_overrides' => [],
    ], $space->fresh());

    expect($institution->spaces()->whereKey($space->getKey())->firstOrFail()->pivot->capacity)
        ->toBeNull();
});

it('clears all institution capacity overrides without unlinking institutions when the override list is empty', function (): void {
    $this->seed(RoleSeeder::class);
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $firstInstitution = Institution::factory()->create();
    $secondInstitution = Institution::factory()->create();
    $space = Space::factory()->create();

    $space->institutions()->attach([
        $firstInstitution->getKey() => ['capacity' => 120],
        $secondInstitution->getKey() => ['capacity' => 180],
    ]);

    app(SaveSpaceAction::class)->handle($administrator, [
        'name' => $space->name,
        'slug' => $space->slug,
        'institution_space_overrides' => [],
    ], $space->fresh());

    $space->refresh()->load('institutions');

    expect($space->institutions)->toHaveCount(2)
        ->and($space->institutions->pluck('pivot.capacity')->all())->each->toBeNull();
});

it('preserves unlisted institution links and capacities when applying partial overrides', function (): void {
    $this->seed(RoleSeeder::class);
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $firstInstitution = Institution::factory()->create();
    $secondInstitution = Institution::factory()->create();
    $space = Space::factory()->create();

    $space->institutions()->attach([
        $firstInstitution->getKey() => ['capacity' => 120],
        $secondInstitution->getKey() => ['capacity' => 180],
    ]);

    app(SaveSpaceAction::class)->handle($administrator, [
        'name' => $space->name,
        'slug' => $space->slug,
        'institution_space_overrides' => [[
            'institution_id' => (string) $firstInstitution->getKey(),
            'capacity' => 90,
        ]],
    ], $space->fresh());

    $space->refresh()->load('institutions');
    $capacities = $space->institutions->mapWithKeys(
        fn (Institution $institution): array => [(string) $institution->getKey() => $institution->pivot->capacity],
    );

    expect($capacities->all())->toBe([
        (string) $firstInstitution->getKey() => 90,
        (string) $secondInstitution->getKey() => 180,
    ]);
});

it('manages institution space capacity links through named actions and detaches them on delete', function (): void {
    $institution = Institution::factory()->create();
    $space = Space::factory()->create(['venue_id' => null]);
    $institutionId = (string) $institution->getKey();
    $spaceId = (string) $space->getKey();

    app(AttachInstitutionSpaceAction::class)->handle($institutionId, $spaceId, 120);

    expect(DB::table('institution_space')->where('space_id', $spaceId)->value('capacity'))->toBe(120);

    app(AttachInstitutionSpaceAction::class)->handle($institutionId, $spaceId, 90);

    expect(DB::table('institution_space')->where('space_id', $spaceId)->count())->toBe(1)
        ->and(DB::table('institution_space')->where('space_id', $spaceId)->value('capacity'))->toBe(90);

    app(DetachInstitutionSpaceAction::class)->handle($institutionId, $spaceId);

    expect(DB::table('institution_space')->where('space_id', $spaceId)->count())->toBe(0);

    app(AttachInstitutionSpaceAction::class)->handle($institutionId, $spaceId);
    $space->delete();

    expect(DB::table('institution_space')->where('space_id', $spaceId)->count())->toBe(0);
});

it('routes space institution relation manager attach and detach through directory actions', function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $space = Space::factory()->create(['venue_id' => null]);
    $institution = Institution::factory()->create();

    Livewire::actingAs($administrator)
        ->test(InstitutionsRelationManager::class, [
            'ownerRecord' => $space,
            'pageClass' => EditSpace::class,
        ])
        ->callTableAction('attach', data: ['recordId' => (string) $institution->getKey()])
        ->assertHasNoTableActionErrors();

    expect($space->institutions()->whereKey($institution->getKey())->exists())->toBeTrue();

    Livewire::actingAs($administrator)
        ->test(InstitutionsRelationManager::class, [
            'ownerRecord' => $space,
            'pageClass' => EditSpace::class,
        ])
        ->callTableAction('detach', (string) $institution->getKey())
        ->assertHasNoTableActionErrors();

    expect($space->institutions()->whereKey($institution->getKey())->exists())->toBeFalse();
});

it('blocks deletion of spaces referenced by event locations', function (): void {
    $this->seed(RoleSeeder::class);
    $user = User::factory()->create();
    $user->assignRole('super_admin');
    $space = Space::factory()->create();
    $event = Event::factory()->create();
    $event->syncLocation(null, [(string) $space->getKey()]);

    $policy = new SpacePolicy;

    expect($policy->delete($user, $space))->toBeFalse()
        ->and(fn (): bool => (bool) $space->delete())->toThrow(ValidationException::class);

    $unreferenced = Space::factory()->create(['slug' => Str::slug('unreferenced-space').'-'.Str::random(5)]);

    expect($policy->delete($user, $unreferenced))->toBeTrue();
});

it('batches institution space links and preserves existing capacity overrides and creation timestamps', function (): void {
    $institutions = Institution::factory()->count(3)->create();
    $space = Space::factory()->create(['venue_id' => null]);
    $spaceId = (string) $space->getKey();
    $ids = $institutions->modelKeys();
    $attach = app(AttachInstitutionSpaceAction::class);
    $attach->handle((string) $ids[0], $spaceId, 120);
    $createdAt = DB::table('institution_space')->where('space_id', $spaceId)->value('created_at');

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $attach->handleMany($spaceId, [(string) $ids[0] => 90, (string) $ids[1] => 180, (string) $ids[2] => null]);

        expect(DB::getQueryLog())->toHaveCount(3);
    } finally {
        DB::disableQueryLog();
    }

    expect(DB::table('institution_space')->where('space_id', $spaceId)->count())->toBe(3)
        ->and(DB::table('institution_space')->where('space_id', $spaceId)->where('institution_id', $ids[0])->value('capacity'))->toBe(90)
        ->and(DB::table('institution_space')->where('space_id', $spaceId)->where('institution_id', $ids[0])->value('created_at'))->toBe($createdAt)
        ->and(fn () => $attach->handleMany($spaceId, [(string) $ids[0] => 200, (string) Str::uuid() => 100]))->toThrow(ValidationException::class)
        ->and(DB::table('institution_space')->where('space_id', $spaceId)->where('institution_id', $ids[0])->value('capacity'))->toBe(90);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        app(DetachInstitutionSpaceAction::class)->handleMany($spaceId, [(string) $ids[0], (string) $ids[1]]);

        expect(DB::getQueryLog())->toHaveCount(2);
    } finally {
        DB::disableQueryLog();
    }

    expect(DB::table('institution_space')->where('space_id', $spaceId)->pluck('institution_id')->all())->toBe([(string) $ids[2]]);
});

it('rolls back space edits when institution link validation fails', function (): void {
    $this->seed(RoleSeeder::class);
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $institution = Institution::factory()->create();
    $space = Space::factory()->create(['name' => 'Original Hall', 'venue_id' => null]);
    $space->institutions()->attach($institution, ['capacity' => 80]);
    $action = app(SaveSpaceAction::class);

    foreach (['malformed', [(string) Str::uuid()]] as $links) {
        expect(fn () => $action->handle($administrator, ['name' => 'Changed Hall', 'institutions' => $links], $space->fresh()))
            ->toThrow(ValidationException::class)
            ->and($space->fresh()->name)->toBe('Original Hall')
            ->and($space->institutions()->whereKey($institution->getKey())->firstOrFail()->pivot->capacity)->toBe(80);
    }
});

it('refuses to assign a linked catalog space to a venue', function (): void {
    $this->seed(RoleSeeder::class);
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $institution = Institution::factory()->create();
    $venue = Venue::factory()->create();
    $space = Space::factory()->create(['venue_id' => null]);
    $space->institutions()->attach($institution);

    expect(fn () => app(SaveSpaceAction::class)->handle($administrator, ['venue_id' => (string) $venue->getKey()], $space))
        ->toThrow(ValidationException::class)
        ->and($space->fresh()->venue_id)->toBeNull()
        ->and($space->institutions()->whereKey($institution->getKey())->exists())->toBeTrue();
});

it('rejects malformed space replacement keys without detaching existing institutions', function (): void {
    $space = Space::factory()->create(['venue_id' => null]);
    $institution = Institution::factory()->create();
    $space->institutions()->attach($institution);

    expect(fn () => app(SyncInstitutionSpacesAction::class)->handle($space, ['invalid-uuid' => 50]))
        ->toThrow(ValidationException::class)
        ->and($space->institutions()->whereKey($institution->getKey())->exists())->toBeTrue();
});

it('rejects malformed or missing venue identifiers before updating spaces', function (): void {
    $this->seed(RoleSeeder::class);
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $space = Space::factory()->create(['venue_id' => null]);
    $action = app(SaveSpaceAction::class);

    foreach (['invalid', ['invalid'], (string) Str::uuid()] as $venueId) {
        expect(fn () => $action->handle($administrator, ['venue_id' => $venueId], $space))->toThrow(ValidationException::class)
            ->and($space->refresh()->venue_id)->toBeNull();
    }
});

it('authorizes canonical space writes and deletes selected spaces atomically', function (): void {
    $this->seed(RoleSeeder::class);
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');
    $outsider = User::factory()->create();
    $first = Space::factory()->create();
    $second = Space::factory()->create();
    $event = Event::factory()->create();
    $event->syncLocation(null, [(string) $second->getKey()]);
    $workflow = app(SpaceWorkflow::class);
    $firstId = (string) $first->getKey();
    $secondId = (string) $second->getKey();

    expect(fn () => $workflow->saveFromAdmin(['name' => 'Unauthorised'], (string) $outsider->getKey(), $firstId))->toThrow(AuthorizationException::class)
        ->and(fn () => $workflow->delete([$firstId], (string) $outsider->getKey()))->toThrow(AuthorizationException::class)
        ->and(fn () => $workflow->delete([$firstId, $secondId], (string) $administrator->getKey()))->toThrow(AuthorizationException::class)
        ->and(Space::query()->whereKey([$firstId, $secondId])->count())->toBe(2)
        ->and($workflow->delete([$firstId], (string) $administrator->getKey()))->toBe(1)
        ->and(Space::query()->whereKey($firstId)->exists())->toBeFalse();
});

it('restores removed space links and capacities when the canonical replacement finds an invalid target', function (): void {
    $original = Institution::factory()->create();
    $retained = Institution::factory()->create();
    $other = Institution::factory()->create();
    $space = Space::factory()->create(['venue_id' => null]);
    $otherSpace = Space::factory()->create(['venue_id' => null]);
    $spaceId = (string) $space->getKey();
    $otherSpaceId = (string) $otherSpace->getKey();
    $originalId = (string) $original->getKey();
    $retainedId = (string) $retained->getKey();

    $attach = app(AttachInstitutionSpaceAction::class);
    $attach->handleMany($spaceId, [$originalId => 80, $retainedId => 120]);
    $attach->handle((string) $other->getKey(), $otherSpaceId, 200);

    $snapshot = static fn (): array => DB::table('institution_space')
        ->whereIn('space_id', [$spaceId, $otherSpaceId])
        ->orderBy('space_id')
        ->orderBy('institution_id')
        ->get()
        ->map(static fn (object $row): array => (array) $row)
        ->all();

    $before = $snapshot();

    expect(fn () => app(SyncInstitutionSpacesAction::class)->handle($space, [
        $retainedId => 150,
        (string) Str::uuid() => 90,
    ]))->toThrow(ValidationException::class)
        ->and($snapshot())->toBe($before);
});
