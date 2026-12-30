<?php

declare(strict_types=1);

use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Organizations\Actions\MakeOrganizationPublicAction;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\Series;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;
use App\Models\User;

it('serves public detail pages without Filament workspace assets', function (): void {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    $institution = Institution::factory()->create(['status' => 'verified']);
    $person = Person::factory()->create(['status' => 'verified']);
    $venue = Venue::factory()->create(['status' => 'verified', 'visibility' => 'public']);
    $series = Series::factory()->create(['visibility' => 'public']);
    $reference = Reference::factory()->create();

    $owner = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Rumah Amal Layout Ujian']);
    MakeOrganizationPublicAction::make()->handle($organization, $owner);

    $urls = [
        route('events.show', $event),
        route('institutions.show', $institution),
        route('persons.show', $person),
        route('venues.show', $venue),
        route('series.show', $series),
        route('references.show', $reference),
        route('organizations.show', ['organization' => $organization->slug]),
        '/tentang-kami',
    ];

    foreach ($urls as $url) {
        $this->get($url)
            ->assertSuccessful()
            ->assertDontSee(route('submit-event.create').'" wire:navigate', false)
            ->assertDontSee('/css/filament/filament/app.css', false)
            ->assertDontSee('filament-actions::modals', false);
    }

    $claimUrl = route('membership-applications.create', [
        'subjectType' => App\Features\Membership\Api\MemberSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->getKey(),
    ]);

    $institutionResponse = $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('href="'.$claimUrl.'"', false);

    expect(preg_match('/'.preg_quote($claimUrl, '/').'"[^>]*wire:navigate/s', $institutionResponse->getContent()))->toBe(0);

    $this->actingAs($owner)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee('/js/filament/support/support.js', false)
        ->assertSee(route('submit-event.create').'" wire:navigate', false);
});
