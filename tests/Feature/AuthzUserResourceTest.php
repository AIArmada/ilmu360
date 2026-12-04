<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource;
use App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource\Pages\CreateUser;
use App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource\Pages\EditUser;
use App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource\Pages\ListUsers;
use App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource\Pages\ViewUser;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Features\SavedSearches\Models\SavedSearch;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

it('shows timezone and verification timestamps on the authz user edit page', function () {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    if (! Role::where('name', 'super_admin')->whereNull(app(PermissionRegistrar::class)->teamsKey)->exists()) {
        Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $targetUser = User::factory()->create([
        'email_verified_at' => now(),
        'phone_verified_at' => now(),
    ]);

    $this->actingAs($administrator)
        ->get(UserResource::getUrl('edit', ['record' => $targetUser], panel: 'admin'))
        ->assertSuccessful()
        ->assertSee('Timezone')
        ->assertSee('Email Verified At')
        ->assertSee('Phone Verified At');
});

it('allows admins to create and revoke api tokens for dedicated service users from the authz user view page', function () {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    config()->set('scramble.api_domain', 'api.ilmu360.com');
    config()->set('app.url', 'https://admin.ilmu360.com');

    if (! Role::where('name', 'super_admin')->whereNull(app(PermissionRegistrar::class)->teamsKey)->exists()) {
        Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $serviceUser = User::factory()->create([
        'name' => 'Copilot Service',
        'email' => 'copilot-service@example.test',
    ]);

    $this->actingAs($administrator)
        ->get(UserResource::getUrl('view', ['record' => $serviceUser], panel: 'admin'))
        ->assertSuccessful()
        ->assertSee('API Access')
        ->assertSee('https://api.ilmu360.com/docs')
        ->assertSee('Create Token')
        ->assertSee('No API tokens issued yet.');

    $component = Livewire::actingAs($administrator)
        ->test(ViewUser::class, ['record' => $serviceUser->getKey()])
        ->set('apiTokenName', 'copilot-prod')
        ->call('createApiToken')
        ->assertHasNoErrors()
        ->assertSet('apiTokenName', '')
        ->assertSet('newApiToken', fn (?string $token): bool => is_string($token) && $token !== '');

    $tokenId = $serviceUser->fresh()->tokens()->value('id');

    expect($serviceUser->fresh()->tokens()->pluck('name')->all())->toBe(['copilot-prod']);

    $component
        ->call('revokeApiToken', $tokenId)
        ->assertHasNoErrors();

    expect($serviceUser->fresh()->tokens()->count())->toBe(0);
});

it('shows read only membership summaries on the authz user edit page', function () {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    if (! Role::where('name', 'super_admin')->whereNull(app(PermissionRegistrar::class)->teamsKey)->exists()) {
        Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $targetUser = User::factory()->create();

    $institution = Institution::factory()->create(['name' => 'Edit Membership Institution']);
    $person = Person::factory()->create(['name' => 'Edit Membership Person']);
    $event = Event::factory()->create(['title' => 'Edit Membership Event']);
    $reference = Reference::factory()->create(['title' => 'Edit Membership Reference']);

    $institution->members()->syncWithoutDetaching([$targetUser->id => ['role' => 'owner']]);
    $person->members()->syncWithoutDetaching([$targetUser->id]);
    $event->members()->syncWithoutDetaching([$targetUser->id => ['joined_at' => now()]]);
    $reference->members()->syncWithoutDetaching([$targetUser->id]);

    $this->actingAs($administrator)
        ->get(UserResource::getUrl('edit', ['record' => $targetUser], panel: 'admin'))
        ->assertSuccessful()
        ->assertSee('Memberships')
        ->assertSee('Edit Membership Institution')
        ->assertSee('Edit Membership Person')
        ->assertSee('Edit Membership Event')
        ->assertSee('Edit Membership Reference')
        ->assertSee('read-only', false);
});

it('shows and applies protected scoped role overrides from the authz user edit page', function () {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    if (! Role::where('name', 'super_admin')->whereNull(app(PermissionRegistrar::class)->teamsKey)->exists()) {
        Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $targetUser = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Protected Role Institution']);

    addTestMember($institution, $targetUser, MemberRole::Owner);
    $other = Institution::factory()->create();
    addTestMember($other, $targetUser, MemberRole::Owner);

    $this->actingAs($administrator)
        ->get(UserResource::getUrl('edit', ['record' => $targetUser], panel: 'admin'))
        ->assertSuccessful()
        ->assertSee('Protected Scoped Roles')
        ->assertSee('Protected Role Institution');

    $directory = app(App\Features\Membership\Api\MembershipDirectory::class);
    $component = Livewire::actingAs($administrator)
        ->test(EditUser::class, ['record' => $targetUser->getKey()])
        ->call('applyProtectedScopedRole', 'institution', (string) $institution->getKey())
        ->assertNotified('Select a different role for an owned subject.');

    expect($directory->hasRole((string) $targetUser->getKey(), MemberSubjectType::Institution, (string) $institution->getKey(), 'owner'))->toBeTrue();

    $component
        ->set('protectedRoleSelections.institution.'.$institution->getKey(), 'editor')
        ->call('applyProtectedScopedRole', 'institution', (string) $institution->getKey())
        ->assertHasNoErrors();

    expect($directory->hasRole((string) $targetUser->getKey(), MemberSubjectType::Institution, (string) $institution->getKey(), 'editor'))->toBeTrue()
        ->and($directory->hasRole((string) $targetUser->getKey(), MemberSubjectType::Institution, (string) $other->getKey(), 'owner'))->toBeTrue();
});

it('saves authz user edits without mass assigning roles', function () {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    if (! Role::where('name', 'super_admin')->whereNull(app(PermissionRegistrar::class)->teamsKey)->exists()) {
        Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $targetUser = User::factory()->create([
        'name' => 'Original Name',
        'email' => 'original@example.com',
        'timezone' => null,
        'email_verified_at' => null,
        'phone_verified_at' => null,
    ]);

    $roleId = (string) Role::query()
        ->where('name', 'super_admin')
        ->whereNull(app(PermissionRegistrar::class)->teamsKey)
        ->value('id');

    Livewire::actingAs($administrator)
        ->test(EditUser::class, ['record' => $targetUser->getKey()])
        ->fillForm([
            'name' => 'Updated Name',
            'email' => 'updated@example.com',
            'timezone' => 'Asia/Kuala_Lumpur',
            'email_verified_at' => now()->format('Y-m-d H:i:s'),
            'phone_verified_at' => now()->format('Y-m-d H:i:s'),
            'roles' => [$roleId],
            'permissions' => [],
        ])
        ->call('save')
        ->assertHasNoErrors();

    $targetUser->refresh();

    expect($targetUser->name)->toBe('Updated Name')
        ->and($targetUser->email)->toBe('updated@example.com')
        ->and($targetUser->timezone)->toBe('Asia/Kuala_Lumpur')
        ->and($targetUser->email_verified_at)->not->toBeNull()
        ->and($targetUser->phone_verified_at)->not->toBeNull()
        ->and($targetUser->hasRole('super_admin'))->toBeTrue();
});

it('opens authz user records on the view page from the users index', function () {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    if (! Role::where('name', 'super_admin')->whereNull(app(PermissionRegistrar::class)->teamsKey)->exists()) {
        Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $targetUser = User::factory()->create([
        'name' => 'Viewed User',
    ]);

    Livewire::actingAs($administrator)
        ->test(ListUsers::class)
        ->assertCanSeeTableRecords([$targetUser])
        ->assertTableActionExists(
            'view',
            fn ($action): bool => $action->getUrl() === UserResource::getUrl('view', ['record' => $targetUser], panel: 'admin'),
            $targetUser,
        );
});

it('allows searching the authz user index by global role name', function () {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    if (! Role::where('name', 'super_admin')->whereNull(app(PermissionRegistrar::class)->teamsKey)->exists()) {
        Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $targetUser = User::factory()->create([
        'name' => 'Global Role Search Target',
    ]);
    $plainUser = User::factory()->create([
        'name' => 'Plain User',
    ]);

    $targetUser->assignRole('super_admin');

    Livewire::actingAs($administrator)
        ->test(ListUsers::class)
        ->searchTable('super_admin')
        ->assertCanSeeTableRecords([$targetUser])
        ->assertCanNotSeeTableRecords([$plainUser]);
});

it('shows authz user activity memberships follows submissions and saved searches on the view page', function () {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    if (! Role::where('name', 'super_admin')->whereNull(app(PermissionRegistrar::class)->teamsKey)->exists()) {
        Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $targetUser = User::factory()->create([
        'name' => 'Activity User',
        'email' => 'activity@example.com',
        'phone' => '+60112223344',
        'timezone' => 'Asia/Kuala_Lumpur',
        'email_verified_at' => now(),
        'phone_verified_at' => now(),
    ]);

    $savedEvent = Event::factory()->create(['title' => 'Saved Event']);
    $goingEvent = Event::factory()->create(['title' => 'Going Event']);
    $registeredEvent = Event::factory()->create(['title' => 'Registered Event']);
    $checkedInEvent = Event::factory()->create(['title' => 'Checked In Event']);
    $submittedEvent = Event::factory()->create(['title' => 'Submitted Event']);
    $memberEvent = Event::factory()->create(['title' => 'Member Event']);

    $followedInstitution = Institution::factory()->create(['name' => 'Followed Institution']);
    $memberInstitution = Institution::factory()->create(['name' => 'Member Institution']);
    $followedPerson = Person::factory()->create(['name' => 'Followed Person']);
    $memberPerson = Person::factory()->create(['name' => 'Member Person']);
    $followedReference = Reference::factory()->create(['title' => 'Followed Reference']);

    app(ManageInteractionsAction::class)->bookmark($targetUser, $savedEvent);
    $targetUser->respond($goingEvent, 'going');
    $memberEvent->members()->attach($targetUser->id, ['joined_at' => now()]);
    $memberInstitution->members()->syncWithoutDetaching([$targetUser->id]);
    $memberPerson->members()->syncWithoutDetaching([$targetUser->id]);

    $targetUser->follow($followedInstitution);
    $targetUser->follow($followedPerson);
    $targetUser->follow($followedReference);

    Registration::factory()
        ->forRegistrant($targetUser)
        ->create([
            'event_id' => $registeredEvent->id,
            'status' => 'confirmed',
        ]);

    EventCheckin::factory()->create([
        'event_id' => $checkedInEvent->id,
        'attendee_type' => $targetUser->getMorphClass(),
        'attendee_id' => $targetUser->id,
    ]);

    EventSubmission::factory()->create([
        'event_id' => $submittedEvent->id,
        'submitter_type' => $targetUser->getMorphClass(),
        'submitter_id' => $targetUser->id,
        'submission_data' => [
            'submitter_name' => $targetUser->name,
            'notes' => 'Submitted from public form.',
        ],
    ]);

    SavedSearch::factory()->create([
        'user_id' => $targetUser->id,
        'name' => 'My Saved Search',
        'query' => 'tafsir',
        'filters' => ['time_scope' => 'upcoming', 'state' => 'selangor'],
        'notify' => 'weekly',
    ]);

    Livewire::actingAs($administrator)
        ->test(ViewUser::class, ['record' => $targetUser->getKey()])
        ->assertSee('Activity User')
        ->assertSee('Saved Event')
        ->assertSee('Going Event')
        ->assertSee('Registered Event')
        ->assertSee('Checked In Event')
        ->assertSee('Followed Institution')
        ->assertSee('Followed Person')
        ->assertSee('Followed Reference')
        ->assertSee('Submitted Event')
        ->assertSee('Submitted from public form.')
        ->assertSee('Member Institution')
        ->assertSee('Member Person')
        ->assertSee('Member Event')
        ->assertSee('My Saved Search')
        ->assertSee('tafsir');
});

it('denies admin token and account mutations targeting a super admin', function (): void {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Role::findOrCreate('admin', 'web');
    Role::findOrCreate('super_admin', 'web');
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $target = User::factory()->create();
    $target->assignRole('super_admin');
    $existing = $target->createToken('Existing token')->accessToken;

    $this->actingAs($admin);
    expect(UserResource::canEdit($target))->toBeFalse()
        ->and(UserResource::canDelete($target))->toBeFalse()
        ->and($target->canBeImpersonated())->toBeFalse();

    $this->get(UserResource::getUrl('edit', ['record' => $target], panel: 'admin'))->assertForbidden();
    Livewire::actingAs($admin)->test(ViewUser::class, ['record' => $target->getKey()])
        ->assertDontSee('Create Token')
        ->set('apiTokenName', 'Forbidden token')
        ->call('createApiToken')
        ->assertForbidden();
    Livewire::actingAs($admin)->test(ViewUser::class, ['record' => $target->getKey()])
        ->call('revokeApiToken', $existing->getKey())
        ->assertForbidden();

    expect($target->fresh()->tokens()->pluck('name')->all())->toBe(['Existing token']);
});

it('denies token mutations for a view-only user directory actor', function (): void {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('viewer', 'web'));
    $actor->givePermissionTo(AIArmada\Authz\Features\Authorization\Models\Permission::findOrCreate('role.viewAny', 'web'));
    $actor->givePermissionTo(AIArmada\Authz\Features\Authorization\Models\Permission::findOrCreate(AIArmada\FilamentAuthz\Facades\FilamentAuthz::buildPermissionKey('User', 'view'), 'web'));
    $actor->givePermissionTo(AIArmada\Authz\Features\Authorization\Models\Permission::findOrCreate(AIArmada\FilamentAuthz\Facades\FilamentAuthz::buildPermissionKey('User', 'viewAny'), 'web'));
    $target = User::factory()->create();
    $target->assignRole(Role::findOrCreate('viewer', 'web'));
    $existing = $target->createToken('Existing token')->accessToken;

    $this->actingAs($actor);
    expect(UserResource::canView($target))->toBeTrue()
        ->and(UserResource::canEdit($target))->toBeFalse();

    Livewire::actingAs($actor)->test(ViewUser::class, ['record' => $target->getKey()])
        ->assertSuccessful()
        ->assertDontSee('Create Token')
        ->set('apiTokenName', 'Forbidden token')
        ->call('createApiToken')
        ->assertForbidden();
    Livewire::actingAs($actor)->test(ViewUser::class, ['record' => $target->getKey()])
        ->call('revokeApiToken', $existing->getKey())
        ->assertForbidden();

    expect($target->fresh()->tokens()->pluck('name')->all())->toBe(['Existing token']);
});

it('denies protected role updates when the actor loses directory write access after mounting', function (): void {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $admin = User::factory()->create();
    $role = Role::findOrCreate('super_admin', 'web');
    $admin->assignRole($role);
    $target = User::factory()->create();
    $institution = Institution::factory()->create();
    addTestMember($institution, $target, MemberRole::Owner);

    $component = Livewire::actingAs($admin)
        ->test(EditUser::class, ['record' => $target->getKey()])
        ->set('protectedRoleSelections.institution.'.$institution->getKey(), 'editor');

    $admin->removeRole($role);
    $this->actingAs($admin->fresh());
    $component->call('applyProtectedScopedRole', 'institution', (string) $institution->getKey())->assertForbidden();

    expect(app(App\Features\Membership\Api\MembershipDirectory::class)->hasRole(
        (string) $target->getKey(),
        MemberSubjectType::Institution,
        (string) $institution->getKey(),
        'owner',
    ))->toBeTrue();
});

it('prevents ordinary administrators from assigning the reserved global super admin role', function (): void {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $reserved = Role::findOrCreate('super_admin', 'web');
    $administrator = User::factory()->create();
    $administrator->assignRole(Role::findOrCreate('admin', 'web'));
    $target = User::factory()->create();

    Livewire::actingAs($administrator)->test(EditUser::class, ['record' => $target->getKey()])
        ->fillForm(['roles' => [(string) $reserved->getKey()]])
        ->call('save');

    expect($target->globalRoles()->where('name', 'super_admin')->exists())->toBeFalse();

    Livewire::actingAs($administrator)->test(CreateUser::class)
        ->fillForm([
            'name' => 'Attempted elevated user',
            'email' => 'attempted-elevation@example.test',
            'password' => 'TestPassword123!',
            'roles' => [(string) $reserved->getKey()],
        ])
        ->call('create');

    expect(User::query()->where('email', 'attempted-elevation@example.test')->get()->contains(
        fn (User $user): bool => $user->globalRoles()->where('name', 'super_admin')->exists(),
    ))->toBeFalse();
});

it('does not bulk delete a protected super admin alongside ordinary records', function (): void {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $administrator = User::factory()->create();
    $administrator->assignRole(Role::findOrCreate('admin', 'web'));
    $protected = User::factory()->create();
    $protected->assignRole(Role::findOrCreate('super_admin', 'web'));
    $ordinary = User::factory()->create();

    Livewire::actingAs($administrator)->test(ListUsers::class)
        ->callTableBulkAction('delete', [$protected, $ordinary])
        ->assertForbidden();

    $this->assertModelExists($protected);
    $this->assertModelExists($ordinary);
});
