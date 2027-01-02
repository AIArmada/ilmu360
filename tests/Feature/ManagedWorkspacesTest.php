<?php

declare(strict_types=1);

use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\Models\Event;
use App\Features\Institutions\EntryPoints\Filament\Urus\Resources\Institutions\InstitutionResource;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MembershipCommands;
use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Persons\EntryPoints\Filament\Urus\Resources\Persons\PersonResource;
use App\Features\Persons\Models\Person;
use App\Models\User;

it('removes legacy person dashboard and advanced builder routes', function (): void {
    foreach ([
        'dashboard.persons',
        'dashboard.events.create-advanced',
        'dashboard.majlis.cipta-lanjutan',
    ] as $routeName) {
        expect(Route::has($routeName))->toBeFalse();
    }

    $this->get('/dashboard/penceramah/'.Illuminate\Support\Str::uuid())->assertNotFound();
    $this->get('/dashboard/majlis/cipta-lanjutan')->assertNotFound();
});

it('scopes person workspace records to attributed members', function (): void {
    $member = User::factory()->create();
    $outside = User::factory()->create();
    $person = Person::factory()->create(['name' => 'Managed Speaker']);
    $outsidePerson = Person::factory()->create(['name' => 'Outside Speaker']);

    addTestMember($person, $member, MemberRole::Admin);
    $tenant = activateUrusTenant($person);

    $this->actingAs($member)
        ->get(PersonResource::getUrl('index', panel: 'urus', tenant: $tenant))
        ->assertSuccessful();

    expect(PersonResource::getEloquentQuery()->pluck('persons.name')->all())->toContain('Managed Speaker')
        ->and(PersonResource::getEloquentQuery()->pluck('persons.name')->all())->not->toContain('Outside Speaker');

    $this->actingAs($outside)
        ->get(PersonResource::getUrl('index', panel: 'urus', tenant: $tenant))
        ->assertForbidden();
});

it('lets speaker admins manage members while keeping viewers read only', function (): void {
    $admin = User::factory()->create();
    $viewer = User::factory()->create();
    $candidate = User::factory()->create();
    $person = Person::factory()->create(['name' => 'Speaker Admin Workspace']);

    addTestMember($person, $admin, MemberRole::Admin);
    addTestMember($person, $viewer, MemberRole::Viewer);
    activateUrusTenant($person);

    expect($admin->can('manageMembers', $person))->toBeTrue()
        ->and($viewer->can('manageMembers', $person))->toBeFalse();

    app(MembershipCommands::class)->changeMemberRole(
        App\Features\Membership\Api\MemberSubjectType::Person,
        (string) $person->getKey(),
        (string) $viewer->getKey(),
        MemberRole::Editor->value,
    );

    expect(app(MembershipDirectory::class)->membershipsFor((string) $viewer->getKey(), App\Features\Membership\Api\MemberSubjectType::Person)[0]->role ?? null)
        ->toBe(MemberRole::Editor->value)
        ->and($candidate->exists)->toBeTrue();
});

it('shows institution and speaker resources inside the urus directory for members', function (): void {
    $member = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Managed Institution']);
    $person = Person::factory()->create(['name' => 'Managed Speaker']);
    addTestMember($institution, $member, MemberRole::Admin);
    addTestMember($person, $member, MemberRole::Admin);

    $institutionTenant = activateUrusTenant($institution);

    $this->actingAs($member)
        ->get(InstitutionResource::getUrl('index', panel: 'urus', tenant: $institutionTenant))
        ->assertSuccessful();

    expect(InstitutionResource::getEloquentQuery()->pluck('institutions.name')->all())->toContain('Managed Institution')
        ->and(PersonResource::getEloquentQuery()->pluck('persons.name')->all())->toBeEmpty();

    $personTenant = activateUrusTenant($person);

    $this->actingAs($member)
        ->get(PersonResource::getUrl('index', panel: 'urus', tenant: $personTenant))
        ->assertSuccessful();

    expect(PersonResource::getEloquentQuery()->pluck('persons.name')->all())->toContain('Managed Speaker')
        ->and(InstitutionResource::getEloquentQuery()->pluck('institutions.name')->all())->toBeEmpty();
});

it('authorizes speaker event editing through the primary organizer membership only', function (): void {
    $speakerAdmin = User::factory()->create();
    $listedOnly = User::factory()->create();
    $organizerPerson = Person::factory()->create(['name' => 'Organizer Speaker']);
    $listedPerson = Person::factory()->create(['name' => 'Listed Speaker']);
    $event = Event::factory()->create([
        'title' => 'Speaker Event Workspace',
        'status' => 'approved',
        'visibility' => 'private',
    ]);
    $event->setPrimaryOrganizer($organizerPerson);
    Illuminate\Support\Facades\DB::table('event_involvements')->insert([
        'id' => (string) Illuminate\Support\Str::uuid(),
        'event_id' => $event->getKey(),
        'involveable_type' => 'person',
        'involveable_id' => $listedPerson->getKey(),
        'role_code' => 'speaker',
        'is_primary' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    addTestMember($organizerPerson, $speakerAdmin, MemberRole::Admin);
    addTestMember($listedPerson, $listedOnly, MemberRole::Admin);

    activateUrusTenant($organizerPerson);

    expect($speakerAdmin->can('update', $event))->toBeTrue()
        ->and($speakerAdmin->can('publishChange', $event))->toBeTrue();

    activateUrusTenant($listedPerson);

    expect($listedOnly->can('update', $event))->toBeTrue()
        ->and($listedOnly->can('publishChange', $event))->toBeFalse();
});
