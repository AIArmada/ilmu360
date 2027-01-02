<?php

declare(strict_types=1);

use AIArmada\Authz\Facades\Authz;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Models\User;
use App\Platform\Admin\EntryPoints\Filament\Pages\UrusDashboard;
use App\Platform\Admin\Filament\UrusTenant;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;

it('enumerates all authorized memberships as ordered workspaces and chooses a deterministic default', function (): void {
    $user = User::factory()->create();
    $beta = Institution::factory()->create(['name' => 'Beta Institution']);
    $alpha = Institution::factory()->create(['name' => 'Alpha Institution']);
    $speakerB = Person::factory()->create(['name' => 'Speaker B']);
    $speakerA = Person::factory()->create(['name' => 'Speaker A']);
    $outside = Institution::factory()->create(['name' => 'Outside Institution']);

    addTestMember($beta, $user, MemberRole::Admin);
    addTestMember($alpha, $user, MemberRole::Viewer);
    addTestMember($speakerB, $user, MemberRole::Editor);
    addTestMember($speakerA, $user, MemberRole::Owner);

    $panel = Filament::getPanel('urus');
    $tenants = $user->getTenants($panel);
    $keys = array_map(static fn (UrusTenant $tenant): string => (string) $tenant->getKey(), $tenants);

    expect($keys)->toBe([
        UrusTenant::routeKey(App\Features\Membership\Api\MemberSubjectType::Institution, (string) $alpha->getKey()),
        UrusTenant::routeKey(App\Features\Membership\Api\MemberSubjectType::Institution, (string) $beta->getKey()),
        UrusTenant::routeKey(App\Features\Membership\Api\MemberSubjectType::Person, (string) $speakerA->getKey()),
        UrusTenant::routeKey(App\Features\Membership\Api\MemberSubjectType::Person, (string) $speakerB->getKey()),
    ])->and($user->getDefaultTenant($panel)?->getKey())->toBe($keys[0])
        ->and($tenants)->toHaveCount(4)
        ->and($keys)->not->toContain(UrusTenant::routeKey(App\Features\Membership\Api\MemberSubjectType::Institution, (string) $outside->getKey()));
});

it('redirects the urus root to the default workspace dashboard and rejects forged tenant keys', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Redirect Institution']);
    addTestMember($institution, $user, MemberRole::Admin);

    $tenant = urusTenantForSubject($institution);
    $homeUrl = route('filament.urus.home', ['tenant' => $tenant]);

    $this->actingAs($user)
        ->get(route('filament.urus.tenant'))
        ->assertRedirect($homeUrl);

    $this->actingAs($user)
        ->get($homeUrl)
        ->assertRedirect();

    $this->actingAs($user)
        ->get('/urus/not-a-tenant/events')
        ->assertNotFound();

    $this->actingAs($user)
        ->get('/urus/institution-'.Illuminate\Support\Str::uuid().'/events')
        ->assertNotFound();
});

it('blocks the selected workspace immediately after membership removal while keeping other workspaces', function (): void {
    $user = User::factory()->create();
    $first = Institution::factory()->create(['name' => 'First Workspace']);
    $second = Institution::factory()->create(['name' => 'Second Workspace']);
    addTestMember($first, $user, MemberRole::Admin);
    addTestMember($second, $user, MemberRole::Viewer);

    $firstTenant = urusTenantForSubject($first);
    $secondTenant = urusTenantForSubject($second);

    $this->actingAs($user)
        ->get(UrusDashboard::getUrl(panel: 'urus', tenant: $firstTenant))
        ->assertSuccessful();

    app(App\Features\Membership\Api\MembershipCommands::class)->removeMember(
        App\Features\Membership\Api\MemberSubjectType::Institution,
        (string) $first->getKey(),
        (string) $user->getKey(),
    );

    $this->actingAs($user)
        ->get(UrusDashboard::getUrl(panel: 'urus', tenant: $firstTenant))
        ->assertNotFound();

    $this->actingAs($user)
        ->get(UrusDashboard::getUrl(panel: 'urus', tenant: $secondTenant))
        ->assertSuccessful();
});

it('keeps global staff in the admin panel unless they have a real membership', function (): void {
    $user = User::factory()->create();
    Authz::withScope(null, function () use ($user): void {
        Role::findOrCreate('admin', 'web');
        $user->syncRoles(['admin']);
    }, $user);

    $institution = Institution::factory()->create();

    expect($user->canAccessPanel(Filament::getPanel('admin')))->toBeTrue()
        ->and($user->canAccessPanel(Filament::getPanel('urus')))->toBeFalse()
        ->and($user->getTenants(Filament::getPanel('urus')))->toBeEmpty();

    addTestMember($institution, $user, MemberRole::Viewer);

    expect($user->canAccessPanel(Filament::getPanel('urus')))->toBeTrue()
        ->and($user->getTenants(Filament::getPanel('urus')))->toHaveCount(1);
});

it('registers only the approved administration surfaces on the urus panel', function (): void {
    $urusRouteNames = collect(Route::getRoutes()->getRoutes())
        ->map(static fn ($route): string => (string) $route->getName())
        ->filter(static fn (string $name): bool => str_starts_with($name, 'filament.urus.'))
        ->values()
        ->all();

    expect($urusRouteNames)->toContain('filament.urus.resources.events.index')
        ->and($urusRouteNames)->toContain('filament.urus.resources.institutions.index')
        ->and($urusRouteNames)->toContain('filament.urus.resources.persons.index')
        ->and($urusRouteNames)->toContain('filament.urus.resources.organization.index')
        ->and($urusRouteNames)->toContain('filament.urus.pages.events.approvals')
        ->and($urusRouteNames)->toContain('filament.urus.pages.events.check-in')
        ->and($urusRouteNames)->toContain('filament.urus.pages.events.public-preview.{eventId}')
        ->and(collect($urusRouteNames)->contains(static fn (string $name): bool => str_contains($name, 'moderation-queue')))->toBeFalse()
        ->and(collect($urusRouteNames)->contains(static fn (string $name): bool => str_contains($name, 'event-template')))->toBeFalse()
        ->and(collect($urusRouteNames)->contains(static fn (string $name): bool => str_contains($name, 'event-taxonomy')))->toBeFalse()
        ->and(collect($urusRouteNames)->contains(static fn (string $name): bool => str_contains($name, 'event-term')))->toBeFalse()
        ->and(collect($urusRouteNames)->contains(static fn (string $name): bool => str_contains($name, 'title')))->toBeFalse()
        ->and(collect($urusRouteNames)->contains(static fn (string $name): bool => str_contains($name, 'bookmark')))->toBeFalse();
});

it('forgets workspace access and permissions granted inside a rolled-back transaction', function (): void {
    $actor = User::factory()->create();
    $institution = Institution::factory()->create();
    $tenant = activateUrusTenant($institution);
    $this->actingAs($actor);
    $context = app(App\Platform\Admin\Filament\UrusTenantContext::class);

    Illuminate\Support\Facades\DB::beginTransaction();

    try {
        app(App\Features\Membership\Api\MembershipCommands::class)->addMember(
            $tenant->subjectType(),
            $tenant->subjectId(),
            $actor->getKey(),
            MemberRole::Admin->value,
        );

        expect($context->canAccessTenant())->toBeTrue()
            ->and($context->canSelected('institution.update'))->toBeTrue()
            ->and($actor->getTenants(Filament::getPanel('urus')))->toHaveCount(1);
    } finally {
        Illuminate\Support\Facades\DB::rollBack();
    }

    expect($context->canAccessTenant())->toBeFalse()
        ->and($context->canSelected('institution.update'))->toBeFalse()
        ->and($actor->getTenants(Filament::getPanel('urus')))->toBeEmpty();
});

it('respects a custom organization authorization decision in both the switcher and direct access', function (): void {
    $actor = User::factory()->create();
    $organization = AIArmada\CommerceSupport\Support\OwnerContext::withOwner(null, fn () => AIArmada\Organizations\Actions\CreateOrganizationAction::make()->handle($actor, ['name' => 'Restricted workspace']));

    $this->mock(AIArmada\Organizations\Authorization\OrganizationAuthorization::class)
        ->shouldReceive('authorize')
        ->andThrow(Illuminate\Auth\Access\AuthorizationException::class);
    app()->forgetScopedInstances();

    expect($actor->getTenants(Filament::getPanel('urus')))->toBeEmpty()
        ->and($actor->canAccessTenant(urusTenantForSubject($organization)))->toBeFalse();
});

it('uses configured membership role names for workspace access and permission thresholds', function (): void {
    $institution = Institution::factory()->create();
    $viewer = User::factory()->create();
    $admin = User::factory()->create();
    $unmapped = User::factory()->create();
    addTestMember($institution, $viewer, MemberRole::Admin);
    addTestMember($institution, $admin, MemberRole::Viewer);
    addTestMember($institution, $unmapped, MemberRole::Editor);
    config([
        'membership.role_mapping.viewer' => 'admin',
        'membership.role_mapping.admin' => 'viewer',
        'membership.role_mapping.editor' => 'contributor',
    ]);

    $panel = Filament::getPanel('urus');
    $tenant = activateUrusTenant($institution);

    expect($viewer->canAccessTenant($tenant))->toBeTrue()
        ->and($viewer->can('view', $institution))->toBeTrue()
        ->and($viewer->can('update', $institution))->toBeFalse()
        ->and($admin->can('update', $institution))->toBeTrue()
        ->and($unmapped->canAccessTenant($tenant))->toBeFalse()
        ->and($unmapped->getTenants($panel))->toBeEmpty()
        ->and($unmapped->canAccessPanel($panel))->toBeFalse();
});
