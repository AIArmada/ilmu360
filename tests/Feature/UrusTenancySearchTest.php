<?php

declare(strict_types=1);

use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use Filament\Facades\Filament;

it('scopes filament global search results and links to the selected urus workspace', function (): void {
    $actor = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Search Alpha Institute', 'status' => 'verified']);
    $outsideInstitution = Institution::factory()->create(['name' => 'Search Beta Institute', 'status' => 'verified']);
    addTestMember($institution, $actor, MemberRole::Owner);
    addTestMember($outsideInstitution, $actor, MemberRole::Admin);

    $alphaEvent = Event::factory()->create([
        'title' => 'WorkspaceSearchToken Alpha Event',
        'status' => 'approved',
        'institution_id' => (string) $institution->getKey(),
    ]);
    $betaEvent = Event::factory()->create([
        'title' => 'WorkspaceSearchToken Beta Event',
        'status' => 'approved',
        'institution_id' => (string) $outsideInstitution->getKey(),
    ]);

    $tenant = activateUrusTenant($institution);
    $this->actingAs($actor);

    $results = Filament::getGlobalSearchProvider()->getResults('WorkspaceSearchToken');
    $flattened = $results?->getCategories()->flatten(1)->values()->all() ?? [];
    $titles = array_map(static fn ($result): string => (string) $result->title, $flattened);
    $urls = array_map(static fn ($result): string => $result->url, $flattened);

    expect($titles)->toContain('WorkspaceSearchToken Alpha Event')
        ->and($titles)->not->toContain('WorkspaceSearchToken Beta Event')
        ->and($urls)->not->toBeEmpty()
        ->and(collect($urls)->every(static fn (string $url): bool => str_contains($url, '/urus/'.$tenant->getKey().'/')))->toBeTrue();

    $institutionResults = Filament::getGlobalSearchProvider()->getResults('Search Alpha Institute');
    $institutionTitles = array_map(
        static fn ($result): string => (string) $result->title,
        $institutionResults?->getCategories()->flatten(1)->values()->all() ?? [],
    );

    expect($institutionTitles)->toContain('Search Alpha Institute')
        ->and($institutionTitles)->not->toContain('Search Beta Institute');

    $otherTenant = activateUrusTenant($outsideInstitution);
    $otherResults = Filament::getGlobalSearchProvider()->getResults('WorkspaceSearchToken');
    $otherFlattened = $otherResults?->getCategories()->flatten(1)->values()->all() ?? [];
    $otherTitles = array_map(static fn ($result): string => (string) $result->title, $otherFlattened);
    $otherUrls = array_map(static fn ($result): string => $result->url, $otherFlattened);

    expect($otherTitles)->toContain('WorkspaceSearchToken Beta Event')
        ->and($otherTitles)->not->toContain('WorkspaceSearchToken Alpha Event')
        ->and(collect($otherUrls)->every(static fn (string $url): bool => str_contains($url, '/urus/'.$otherTenant->getKey().'/')))->toBeTrue()
        ->and($alphaEvent->exists)->toBeTrue();
});
