<?php

use AIArmada\Authz\Facades\Authz;
use AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi;
use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MembershipCommands;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Membership\Api\ScopedMembershipRoleStore;
use App\Features\Membership\Services\MemberRoleCatalog;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

it('assigns and reads membership roles through persisted managed scope identities', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $person = Person::factory()->create();

    addTestMember($institution, $user, MemberRole::Editor);
    addTestMember($person, $user, MemberRole::Viewer);

    $institutionScope = AuthzScope::query()->whereMorphedTo('scopeable', $institution)->sole();
    $personScope = AuthzScope::query()->whereMorphedTo('scopeable', $person)->sole();
    $teamKey = (string) config('permission.column_names.team_foreign_key');
    $modelKey = (string) config('permission.column_names.model_morph_key');
    $rolesTable = (string) config('permission.table_names.model_has_roles');

    expect($institutionScope->getKey())->not->toBe($institution->getKey())
        ->and($personScope->getKey())->not->toBe($person->getKey())
        ->and($institutionScope->getKey())->not->toBe($personScope->getKey())
        ->and(DB::table($rolesTable)->where($modelKey, $user->getKey())->whereIn($teamKey, [$institution->getKey(), $person->getKey()])->count())->toBe(0);

    $catalog = app(MemberRoleCatalog::class);

    expect($catalog->roleNamesFor($user, MemberSubjectType::Institution))->toBe(['editor'])
        ->and($catalog->roleNamesFor($user, MemberSubjectType::Person))->toBe(['viewer'])
        ->and(getPermissionsTeamId())->toBeNull();

    app(MembershipCommands::class)->removeMember(MemberSubjectType::Institution, (string) $institution->getKey(), (string) $user->getKey());

    expect(Authz::withScope($institutionScope, fn (): array => $user->getRoleNames()->all(), $user))->toBe([])
        ->and($catalog->roleNamesFor($user, MemberSubjectType::Person))->toBe(['viewer'])
        ->and(getPermissionsTeamId())->toBeNull();
});

it('restores only assignments with surviving managed scopes and definitions', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $person = Person::factory()->create();

    addTestMember($institution, $user, MemberRole::Editor);
    addTestMember($person, $user, MemberRole::Viewer);

    $removedScope = AuthzScope::query()->whereMorphedTo('scopeable', $institution)->sole();
    $survivingScope = AuthzScope::query()->whereMorphedTo('scopeable', $person)->sole();
    $teamKey = (string) config('permission.column_names.team_foreign_key');
    $modelKey = (string) config('permission.column_names.model_morph_key');
    $rolesTable = (string) config('permission.table_names.model_has_roles');
    $permissionsTable = (string) config('permission.table_names.model_has_permissions');

    $survivingPermission = Permission::findOrCreate('restore-surviving-permission', 'web');
    $removedPermission = Permission::findOrCreate('restore-removed-permission', 'web');

    Authz::withScope($removedScope, function () use ($user, $survivingPermission): void {
        $user->givePermissionTo($survivingPermission);
    }, $user);

    $administration = app(RoleAdministrationApi::class);
    $role = $administration->ensureRole('restore-removed-role', 'web', $survivingScope->id, []);

    Authz::withScope($survivingScope, function () use ($user, $survivingPermission, $removedPermission, $role): void {
        $user->givePermissionTo($survivingPermission, $removedPermission);
        $user->assignRole(Role::query()->findOrFail($role->id));
    }, $user);

    $store = app(ScopedMembershipRoleStore::class);
    $snapshot = $store->snapshot((string) $user->getKey());
    $store->detach((string) $user->getKey());

    $administration->deleteScope($removedScope->id);
    $administration->deleteRoleDefinition($role->id);
    $administration->deletePermissionDefinition((string) $removedPermission->getKey());

    $store->restore((string) $user->getKey(), $snapshot);
    $store->restore((string) $user->getKey(), $snapshot);

    expect(DB::table($rolesTable)->where($modelKey, $user->getKey())->pluck($teamKey)->all())->toBe([$survivingScope->id])
        ->and(DB::table($permissionsTable)->where($modelKey, $user->getKey())->pluck($teamKey)->all())->toBe([$survivingScope->id])
        ->and(DB::table($permissionsTable)->where($modelKey, $user->getKey())->value('permission_id'))->toBe($survivingPermission->getKey())
        ->and(Authz::withScope($survivingScope, fn (): array => $user->getRoleNames()->all(), $user))->toBe(['viewer']);
});


it('rejects a stale mapped membership assignment while preserving current roles', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    addTestMember($institution, $user, MemberRole::Editor);

    $scope = AuthzScope::query()->whereMorphedTo('scopeable', $institution)->sole();
    $store = app(ScopedMembershipRoleStore::class);
    $snapshot = $store->snapshot((string) $user->getKey());
    app(MembershipCommands::class)->removeMember(MemberSubjectType::Institution, (string) $institution->getKey(), (string) $user->getKey());
    addTestMember($institution, $user, MemberRole::Viewer);

    expect(fn () => $store->restore((string) $user->getKey(), $snapshot))->toThrow(AuthorizationException::class)
        ->and(Authz::withScope($scope, fn (): array => $user->getRoleNames()->all(), $user))->toBe(['viewer']);
});
