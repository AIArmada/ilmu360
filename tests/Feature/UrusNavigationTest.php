<?php

use AIArmada\Authz\Facades\Authz;
use AIArmada\Authz\Features\Authorization\Models\Role;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Institutions\EntryPoints\Filament\Urus\Resources\Institutions\InstitutionResource;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use App\Platform\Admin\EntryPoints\Filament\Pages\UrusDashboard;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationManager;

it('removes the ahli workspace wrapper and makes events the ahli navigation anchor', function () {
    app()->setLocale('en');

    $user = User::factory()->create();
    $institution = Institution::factory()->create();

    $institution->members()->attach($user->id);
    $tenant = activateUrusTenant($institution);

    $this->actingAs($user)
        ->get(UrusDashboard::getUrl(panel: 'urus', tenant: $tenant))
        ->assertSuccessful()
        ->assertDontSee('Ahli Workspace');

    Filament::setCurrentPanel('urus');
    Filament::setTenant($tenant);

    $navigation = app(NavigationManager::class)->get();

    $groupLabels = collect($navigation)
        ->map(fn ($group) => $group->getLabel())
        ->filter()
        ->values()
        ->all();

    expect($groupLabels)->not->toContain('Ahli Workspace');

    $topLevelItems = collect($navigation)
        ->flatMap(function ($group) {
            if (method_exists($group, 'getItems')) {
                return $group->getItems();
            }

            return [$group];
        })
        ->filter(fn ($item) => method_exists($item, 'getLabel'))
        ->values();

    $eventsItem = $topLevelItems->first(
        fn ($item) => $item->getLabel() === 'Events'
    );

    expect($eventsItem)->not->toBeNull()
        ->and(EventResource::getNavigationGroup())->toBe('Events')
        ->and(InstitutionResource::getNavigationGroup())->toBeNull()
        ->and(InstitutionResource::getNavigationParentItem())->toBe('Events')
        ->and($topLevelItems->map(fn ($item) => $item->getLabel())->all())->not->toContain('Ahli Workspace');
});

it('scopes the Urus institution resource to the selected institution and denies unselected members', function () {
    $admin = User::factory()->create();
    Authz::withScope(null, function () use ($admin): void {
        Role::findOrCreate('super_admin', 'web');
        $admin->syncRoles(['super_admin']);
    }, $admin);

    $institution = Institution::factory()->create();
    $other = Institution::factory()->create();
    $member = User::factory()->create();
    addTestMember($institution, $member, \AIArmada\Membership\Enums\MemberRole::Admin);

    $tenant = activateUrusTenant($institution);

    $this->actingAs($member);

    expect(InstitutionResource::getIndexUrl(panel: 'urus', tenant: $tenant))
        ->toEndWith('/institutions')
        ->and(InstitutionResource::getEloquentQuery()->whereKey($institution->getKey())->exists())->toBeTrue()
        ->and(InstitutionResource::getEloquentQuery()->whereKey($other->getKey())->exists())->toBeFalse();

    $this->actingAs(User::factory()->create());

    expect(InstitutionResource::getEloquentQuery()->whereKey($institution->getKey())->exists())->toBeFalse()
        ->and(InstitutionResource::getEloquentQuery()->whereKey($other->getKey())->exists())->toBeFalse();
});
