<?php

use App\Features\Institutions\Models\Institution;
use App\Models\User;
use App\Platform\Admin\EntryPoints\Filament\Pages\UrusDashboard;

it('uses Dashboard as the dashboard label in Malay locale for ahli members', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();

    $institution->members()->syncWithoutDetaching([$user->id]);
    $tenant = urusTenantForSubject($institution);

    $this->actingAs($user)
        ->get(UrusDashboard::getUrl(panel: 'urus', tenant: $tenant))
        ->assertSuccessful()
        ->assertSee('Dashboard')
        ->assertDontSee('Papan pemuka');
});

it('forbids the dashboard for users without any member relationship', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $tenant = urusTenantForSubject($institution);

    $this->actingAs($user)
        ->get(UrusDashboard::getUrl(panel: 'urus', tenant: $tenant))
        ->assertForbidden();
});
