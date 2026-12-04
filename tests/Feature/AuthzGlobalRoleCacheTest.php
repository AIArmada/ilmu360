<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Authz\Features\Authorization\Support\AuthzScopeResolver;
use AIArmada\Authz\Support\UserRoleChecker;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use App\Features\Events\Notifications\EloquentEventEscalationTransport;
use App\Features\Institutions\Models\Institution;
use App\Features\Reports\Services\ReportTriage;
use App\Models\User;
use App\Platform\Addressing\Policies\AddressAreaPolicy;
use App\Platform\Addressing\Policies\AddressCountryPolicy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('memoizes a global role verdict per user instance and invalidates it on role changes', function (): void {
    $user = User::factory()->create();
    Role::findOrCreate('super_admin', 'web');
    $user->assignRole('super_admin');

    DB::flushQueryLog();
    DB::enableQueryLog();

    expect(UserRoleChecker::hasGlobalRole($user, 'super_admin'))->toBeTrue();

    DB::flushQueryLog();

    expect(UserRoleChecker::hasGlobalRole($user, 'super_admin'))->toBeTrue()
        ->and(DB::getQueryLog())->toBeEmpty();

    $user->removeRole('super_admin');

    expect(UserRoleChecker::hasGlobalRole($user, 'super_admin'))->toBeFalse();
});

it('shares the memoized verdict with FilamentPermission', function (): void {
    $user = User::factory()->create();
    Role::findOrCreate('super_admin', 'web');
    $user->assignRole('super_admin');

    Auth::setUser($user);

    expect(FilamentPermission::hasAbility('person.viewAny'))->toBeTrue();

    DB::flushQueryLog();
    DB::enableQueryLog();

    expect(FilamentPermission::hasAbility('person.viewAny'))->toBeTrue()
        ->and(DB::getQueryLog())->toBeEmpty();
});

it('reflects a role revocation made through another user instance', function (): void {
    $first = User::factory()->create();
    $second = User::query()->findOrFail($first->getKey());
    $role = Role::findOrCreate('super_admin', 'web');

    $first->assignRole($role);

    expect($second->can('anything.at.all'))->toBeTrue();

    $first->removeRole($role);

    expect($second->can('anything.at.all'))->toBeFalse()
        ->and($first->can('anything.at.all'))->toBeFalse();
});

it('isolates global geography, rewards and report privileges from an unrelated scope', function (): void {
    setPermissionsTeamId(null);
    $adminRole = Role::findOrCreate('admin', 'web');
    $moderatorRole = Role::findOrCreate('moderator', 'web');
    $superRole = Role::findOrCreate('super_admin', 'web');
    $globalAdmin = User::factory()->create();
    $globalModerator = User::factory()->create();
    $globalSuper = User::factory()->create();
    $scoped = User::factory()->create();
    $globalAdmin->assignRole($adminRole);
    $globalModerator->assignRole($moderatorRole);
    $globalSuper->assignRole($superRole);
    $scopeId = AuthzScopeResolver::resolveId(Institution::factory()->create());

    setPermissionsTeamId($scopeId);

    try {
        $scoped->assignRole($adminRole, $moderatorRole, $superRole);
        $scoped->unsetRelation('roles');
        $globalAdmin->unsetRelation('roles');
        $globalModerator->unsetRelation('roles');
        $globalSuper->unsetRelation('roles');

        expect(app(AddressAreaPolicy::class)->create($scoped))->toBeFalse()
            ->and(app(AddressCountryPolicy::class)->create($scoped))->toBeFalse()
            ->and(Gate::forUser($scoped)->allows('reward-platform'))->toBeFalse()
            ->and(Gate::forUser($scoped)->allows('reward-fraud-steward'))->toBeFalse()
            ->and(app(ReportTriage::class)->canTriage($scoped))->toBeFalse()
            ->and(app(AddressAreaPolicy::class)->create($globalModerator))->toBeTrue()
            ->and(app(AddressCountryPolicy::class)->create($globalSuper))->toBeTrue()
            ->and(Gate::forUser($globalAdmin)->allows('reward-platform'))->toBeTrue()
            ->and(Gate::forUser($globalModerator)->allows('reward-fraud-steward'))->toBeTrue()
            ->and(app(ReportTriage::class)->canTriage($globalModerator))->toBeTrue()
            ->and(app(EloquentEventEscalationTransport::class)->forRole('moderator')->map(fn ($recipient) => $recipient->getAuthIdentifier())->all())->toBe([$globalModerator->getKey()]);
    } finally {
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
});
