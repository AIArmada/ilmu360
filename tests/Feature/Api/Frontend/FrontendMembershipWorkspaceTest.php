<?php

use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Places\Models\Space;
use App\Features\Places\Models\Venue;
use App\Models\User;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

require_once dirname(__DIR__, 3).'/Support/FrontendApiParityFixtures.php';

beforeEach(function () {
    fakePrayerTimesApi();
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        $this->seed(EventRoleSeeder::class);
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });
});

it('submits and cancels membership claims through the frontend api', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    Sanctum::actingAs($user);

    $storeResponse = $this->post(route('api.client.membership-applications.store', [
        'subjectType' => 'institusi',
        'subject' => $institution->getKey(),
    ]), [
        'justification' => 'I manage this institution.',
        'evidence' => [fakeGeneratedImageUpload('evidence.jpg', 120, 80)],
    ], [
        'Accept' => 'application/json',
    ])->assertCreated();

    $claimId = $storeResponse->json('data.application.id');

    expect(withGlobalOwnerContext(fn (): bool => MembershipApplication::query()->whereKey($claimId)->exists()))->toBeTrue();

    $this->deleteJson(route('api.client.membership-applications.cancel', ['applicationId' => $claimId]))
        ->assertOk()
        ->assertJsonPath('data.application.status', 'cancelled');
});

it('enforces institution workspace member management permissions', function () {
    $institution = Institution::factory()->create();
    $admin = User::factory()->create();
    $viewer = User::factory()->create();
    $newMember = User::factory()->create();

    addTestMember($institution, $admin, 'admin');
    addTestMember($institution, $viewer, 'viewer');

    Sanctum::actingAs($viewer);

    $this->postJson(route('api.client.institution-workspace.members.store', ['institutionId' => $institution->getKey()]), [
        'email' => $newMember->email,
        'role_id' => 'viewer',
    ])->assertForbidden();

    Sanctum::actingAs($admin);

    $this->postJson(route('api.client.institution-workspace.members.store', ['institutionId' => $institution->getKey()]), [
        'email' => $newMember->email,
        'role_id' => 'viewer',
    ])
        ->assertCreated()
        ->assertJsonPath('data.member.email', $newMember->email);

    expect($institution->members()->whereKey($newMember->getKey())->exists())->toBeTrue();
});

it('rejects invalid and protected institution member roles', function () {
    $institution = Institution::factory()->create();
    $admin = User::factory()->create();
    $newMember = User::factory()->create();

    addTestMember($institution, $admin, 'admin');
    Sanctum::actingAs($admin);

    $route = route('api.client.institution-workspace.members.store', ['institutionId' => $institution->getKey()]);

    $this->postJson($route, [
        'email' => $newMember->email,
        'role_id' => 'not-a-role',
    ])->assertUnprocessable()->assertJsonValidationErrors(['role_id']);

    $this->postJson($route, [
        'email' => $newMember->email,
        'role_id' => 'owner',
    ])->assertUnprocessable()->assertJsonValidationErrors(['role_id']);
});

it('forbids institution member management over bearer tokens for viewers even with token abilities', function () {
    $institution = Institution::factory()->create();
    $viewer = User::factory()->create();
    $newMember = User::factory()->create();

    addTestMember($institution, $viewer, 'viewer');

    $viewerToken = $viewer->createToken('viewer-device', ['institution.manage-members'])->plainTextToken;

    $this->withToken($viewerToken)
        ->postJson(route('api.client.institution-workspace.members.store', ['institutionId' => $institution->getKey()]), [
            'email' => $newMember->email,
            'role_id' => 'viewer',
        ])->assertForbidden();
});

it('allows institution member management over bearer tokens for admins without token abilities', function () {
    $institution = Institution::factory()->create();
    $admin = User::factory()->create();
    $newMember = User::factory()->create();

    addTestMember($institution, $admin, 'admin');

    $adminToken = $admin->createToken('admin-device', [])->plainTextToken;

    $this->withToken($adminToken)
        ->postJson(route('api.client.institution-workspace.members.store', ['institutionId' => $institution->getKey()]), [
            'email' => $newMember->email,
            'role_id' => 'viewer',
        ])
        ->assertCreated()
        ->assertJsonPath('data.member.email', $newMember->email);

    expect($institution->members()->whereKey($newMember->getKey())->exists())->toBeTrue();
});

it('scopes the spaces catalog to catalog rows and institution-linked rows', function () {
    $institution = Institution::factory()->create();
    $otherInstitution = Institution::factory()->create();
    $venue = Venue::factory()->create();

    $globalSpace = Space::factory()->create([
        'name' => 'Global Space Catalog',
        'status' => 'active',
    ]);
    $institutionSpace = Space::factory()->create([
        'name' => 'Institution Space Catalog',
        'status' => 'active',
    ]);
    $otherInstitutionSpace = Space::factory()->create([
        'name' => 'Other Institution Space Catalog',
        'status' => 'active',
    ]);
    $venueOwnedSpace = Space::factory()->create([
        'name' => 'Venue-owned Space',
        'venue_id' => (string) $venue->getKey(),
        'status' => 'active',
    ]);

    $institutionSpace->institutions()->attach($institution);
    $otherInstitutionSpace->institutions()->attach($otherInstitution);

    $globalResponse = $this->getJson(route('api.client.catalogs.spaces'))
        ->assertOk()
        ->json('data');

    expect(collect($globalResponse)->pluck('id')->all())
        ->toContain((string) $globalSpace->getKey())
        ->toContain((string) $institutionSpace->getKey())
        ->toContain((string) $otherInstitutionSpace->getKey())
        ->not->toContain((string) $venueOwnedSpace->getKey());

    $scopedResponse = $this->getJson(route('api.client.catalogs.spaces', [
        'institution_id' => $institution->getKey(),
    ]))
        ->assertOk()
        ->json('data');

    expect(collect($scopedResponse)->pluck('id')->all())
        ->toContain((string) $globalSpace->getKey())
        ->toContain((string) $institutionSpace->getKey())
        ->not->toContain((string) $otherInstitutionSpace->getKey())
        ->not->toContain((string) $venueOwnedSpace->getKey());
});

it('keeps public catalog selectors label-based', function () {
    ensureFrontendApiMalaysiaCountryExists();

    $space = Space::factory()->create([
        'name' => 'Label Contract Space',
        'status' => 'active',
    ]);

    $countries = $this->getJson(route('api.client.catalogs.countries'))
        ->assertOk()
        ->json('data');

    $spaces = $this->getJson(route('api.client.catalogs.spaces'))
        ->assertOk()
        ->json('data');

    $malaysia = collect($countries)->firstWhere('key', 'malaysia');
    $spacePayload = collect($spaces)->firstWhere('id', (string) $space->getKey());

    expect($malaysia)->not->toBeNull()
        ->and(array_keys($malaysia))->toBe(['id', 'label', 'iso2', 'key'])
        ->and($malaysia['label'])->toBe('Malaysia')
        ->and($spacePayload)->not->toBeNull()
        ->and(array_keys($spacePayload))->toBe(['id', 'label'])
        ->and($spacePayload['label'])->toBe('Label Contract Space');
});

it('returns all matching spaces without truncating the catalog payload', function () {
    $spaces = collect(range(1, 105))->map(fn (int $index): Space => Space::factory()->create([
        'name' => sprintf('Catalog Overflow Space %03d', $index),
        'status' => 'active',
    ]));

    $response = $this->getJson(route('api.client.catalogs.spaces'))
        ->assertOk()
        ->json('data');

    $responseIds = collect($response)->pluck('id')->all();

    expect($spaces->map(fn (Space $space): string => (string) $space->getKey())->diff($responseIds)->all())->toBeEmpty();
});

it('returns the institution workspace payload for the selected accessible institution', function () {
    $institution = Institution::factory()->create(['name' => 'Workspace Institution']);
    $secondInstitution = Institution::factory()->create(['name' => 'Second Workspace Institution']);
    $admin = User::factory()->create();
    $viewer = User::factory()->create();

    addTestMember($institution, $admin, 'admin');
    addTestMember($institution, $viewer, 'viewer');
    addTestMember($secondInstitution, $admin, 'admin');

    Event::factory()->create([
        'institution_id' => $institution->getKey(),
        'title' => 'Workspace Event',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDay(),
    ]);

    Sanctum::actingAs($admin);

    $response = $this->getJson(route('api.client.institution-workspace.show', [
        'institution_id' => $institution->getKey(),
    ]))
        ->assertOk();

    expect($response->json('data.selected_institution.id'))->toBe($institution->getKey())
        ->and($response->json('data.events.0.title'))->toBe('Workspace Event')
        ->and($response->json('data.members.0.email'))->not->toBe('')
        ->and($response->json('data.can_manage_members'))->toBeTrue()
        ->and($response->json('meta.members_pagination.total'))->toBe(2);
});
