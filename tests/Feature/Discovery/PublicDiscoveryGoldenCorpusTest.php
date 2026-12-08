<?php

declare(strict_types=1);

use AIArmada\Events\Data\EventFormat;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Models\Event;
use App\Features\Events\Queries\Postgres\EventFilterQueryBuilder;
use App\Features\Events\Services\PublicScheduleDiscoveryService;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Queries\InstitutionDirectoryQuery;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Services\PersonSearchService;
use App\Features\Places\Models\Venue;
use App\Features\Places\Queries\VenueDirectoryQuery;
use App\Features\References\Models\Reference;
use App\Features\References\Queries\ReferenceDirectoryQuery;

beforeEach(function (): void {
    config()->set('discovery.search.driver', 'database');
    config()->set('scout.driver', 'database');
});

it('recalls Malay, Arabic and Jawi event titles without returning a private parent', function (string $title, string $term): void {
    $attributes = [
        'title' => $title,
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
        'delivery_mode' => EventFormat::InPerson->value,
    ];
    $event = Event::factory()->create($attributes);
    $hidden = Event::factory()->create([...$attributes, 'visibility' => 'private']);

    $page = app(PublicScheduleDiscoveryService::class)->search(
        query: $term,
        filters: ['time_scope' => 'upcoming'],
        sort: 'relevance',
    );

    $ids = collect($page->items())->map(static fn ($leaf): string => (string) $leaf->event()->getKey());

    expect($ids)->toContain((string) $event->getKey())
        ->not->toContain((string) $hidden->getKey());
})->with([
    ['Kuliah Maghrib', 'kuliah maghrib'],
    ['Kuliah Maghrib', 'magrib'],
    ['تفسير القرآن', 'تفسير'],
    ['مجليس علمو', 'مجليس علمو'],
]);

it('recalls the approved partial speaker and institution names in PostgreSQL', function (): void {
    $speaker = Person::factory()->create(['name' => 'Ustaz Azhar Sintetik', 'status' => 'verified']);
    app(PersonSearchService::class)->syncPersonRecord($speaker);
    $institution = Institution::factory()->create(['name' => 'Masjid Seksyen 7', 'status' => 'verified']);

    $people = app(PersonSearchService::class)->applyPublicSearch(Person::query()->active(), 'ust azhar')->pluck('persons.id')->all();
    $page = app(InstitutionDirectoryQuery::class)->paginate(
        search: 'masjid seksyen 7',
        locationIds: [],
        followedOnly: false,
        followingInstitutionIds: [],
        page: 1,
        paginationMeta: ['path' => '/institusi', 'query' => []],
    );

    expect($people)->toContain((string) $speaker->getKey())
        ->and(collect($page->items())->pluck('id')->all())->toContain((string) $institution->getKey());
});

it('recalls transliterated book titles and misspelled venues through their directory readers', function (): void {
    $reference = Reference::factory()->create(['title' => 'Riyadhus Salihin', 'status' => 'verified', 'published_at' => now()->subDay()]);
    $venue = Venue::factory()->create(['name' => 'Dewan Riyadhus Solihin', 'status' => 'verified', 'visibility' => 'public']);

    foreach (['Riyadhus Salihin', 'Riyad al-Salihin'] as $term) {
        $page = app(ReferenceDirectoryQuery::class)->paginate(
            search: $term,
            followedOnly: false,
            followingReferenceIds: [],
            page: 1,
            paginationMeta: ['path' => '/rujukan', 'query' => []],
        );

        expect(collect($page->items())->pluck('id')->all())->toContain((string) $reference->getKey());
    }

    $page = app(VenueDirectoryQuery::class)->paginate(search: 'Riyadhsu', countryId: null, stateId: null);

    expect(collect($page->items())->pluck('id')->all())->toContain((string) $venue->getKey());
});

it('requires public involvement and eligible linked profiles before matching event people', function (): void {
    $publicPerson = Person::factory()->create(['name' => 'Zalnuvik Public', 'status' => 'verified']);
    $rejectedPerson = Person::factory()->create(['name' => 'Zalnuvik Rejected', 'status' => 'rejected']);
    $attributes = [
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
        'delivery_mode' => EventFormat::InPerson->value,
    ];
    $publicLinked = Event::factory()->create([...$attributes, 'title' => 'Public linked lecture']);
    $publicFreeText = Event::factory()->create([...$attributes, 'title' => 'Public guest lecture']);
    $privateInvolvement = Event::factory()->create([...$attributes, 'title' => 'Private involvement lecture']);
    $rejectedLinked = Event::factory()->create([...$attributes, 'title' => 'Rejected profile lecture']);
    $unspecifiedInvolvement = Event::factory()->create([...$attributes, 'title' => 'Unspecified involvement lecture']);

    foreach ([
        [$publicLinked, $publicPerson, 'public'],
        [$publicFreeText, null, 'public'],
        [$privateInvolvement, $publicPerson, 'private'],
        [$rejectedLinked, $rejectedPerson, 'public'],
        [$unspecifiedInvolvement, $publicPerson, null],
    ] as [$event, $person, $visibility]) {
        $event->keyPeople()->create([
            'role_code' => EventKeyPersonRole::PersonInCharge->value,
            'involveable_type' => $person === null ? null : 'person',
            'involveable_id' => $person?->getKey(),
            'display_name' => 'Zalnuvik Guest',
            'status' => 'active',
            'visibility' => $visibility,
        ]);
    }

    $reader = app(EventFilterQueryBuilder::class);
    $expected = [(string) $publicLinked->getKey(), (string) $publicFreeText->getKey()];

    expect($reader->buildPublicEventQuery('Zalnuvik', [])->pluck('events.id')->all())->toEqualCanonicalizing($expected)
        ->and($reader->buildPublicEventQuery(null, ['person_name_search' => 'Zalnuvik'])->pluck('events.id')->all())->toEqualCanonicalizing($expected)
        ->and($reader->buildPublicEventQuery(null, ['person_in_charge_search' => 'Zalnuvik'])->pluck('events.id')->all())->toEqualCanonicalizing($expected)
        ->and($reader->buildPublicEventQuery(null, ['person_in_charge_ids' => [(string) $publicPerson->getKey(), (string) $rejectedPerson->getKey()]])->pluck('events.id')->all())->toBe([(string) $publicLinked->getKey()]);
});
