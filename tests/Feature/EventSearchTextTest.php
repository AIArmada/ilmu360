<?php

use App\Features\Discovery\Services\EventSearchFilterNormalizer;
use App\Features\Discovery\Services\EventSearchService;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\EntryPoints\Livewire\Pages\Index;
use App\Features\Events\Models\Event;
use App\Features\Events\Queries\PostgresEventDiscovery;
use App\Features\Events\Support\PublicScheduleLeaf;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\Prayer\Api\PrayerReference;
use App\Features\References\Models\Reference;
use Livewire\Livewire;

require_once __DIR__.'/../Support/EventSearchFixtures.php';

describe('Event Search Filters', function () {
    beforeEach(function () {
        // Set locale to English for tests
        app()->setLocale('en');
        // Get an actual state for filtering
        $this->state = ensureMalaysiaStateForTests();
    });

    it('searches events by title', function () {
        createVisibleEventForSearch([
            'title' => 'Kuliah Maghrib Special',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        createVisibleEventForSearch([
            'title' => 'Ceramah Subuh',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        $response = $this->get(eventsIndexUrl('search=Maghrib'));

        $response->assertOk()
            ->assertSee('Kuliah Maghrib Special')
            ->assertDontSee('Ceramah Subuh');
    });

    it('preserves token union title membership while eliminating subsumed plain phrase predicates', function (): void {
        $public = [
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(),
        ];
        $first = createVisibleEventForSearch([...$public, 'title' => 'Kuliah sahaja']);
        $second = createVisibleEventForSearch([...$public, 'title' => 'Maghrib sahaja']);
        $both = createVisibleEventForSearch([...$public, 'title' => 'Kuliah Maghrib']);
        createVisibleEventForSearch([...$public, 'title' => 'Ceramah Subuh']);
        $builder = app(App\Features\Events\Queries\Postgres\EventFilterQueryBuilder::class);
        $filters = [
            'time_scope' => 'all',
            'search_include_institutions' => false,
            'search_include_persons' => false,
            'search_include_references' => false,
        ];

        $query = $builder->buildPublicEventQuery('Kuliah Maghrib', $filters);
        expect($query->getBindings())->not->toContain('%Kuliah Maghrib%', '%Kuliah%Maghrib%')
            ->and($query->pluck('events.id')->all())->toEqualCanonicalizing([$first->getKey(), $second->getKey(), $both->getKey()]);

        $short = $builder->buildPublicEventQuery('Al Il', $filters);
        expect($short->getBindings())->toContain('%Al Il%', '%Al%Il%');

        $wildcard = $builder->buildPublicEventQuery('Kuliah _hrib', $filters);
        expect($wildcard->getBindings())->toContain('%Kuliah _hrib%', '%Kuliah%_hrib%');
    });

    it('shows public event containers on the public events index', function () {
        $institution = Institution::factory()->create([
            'name' => 'Masjid Hierarki',
            'status' => 'verified',
        ]);

        Event::factory()->for($institution)->create([
            'title' => 'Public Program On Index',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
            'ends_at' => now()->addDays(5),
        ]);

        Event::factory()->for($institution)->create([
            'title' => 'Public Session Program On Index',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        $this->get(eventsIndexUrl())
            ->assertOk()
            ->assertSee('Public Session Program On Index')
            ->assertSee('Public Program On Index');
    });

    it('does not match institution names in the event keyword search', function () {
        $matchInstitution = Institution::factory()->create([
            'name' => 'Pusat Tarbiah Al Hikmah',
            'status' => 'verified',
        ]);

        $otherInstitution = Institution::factory()->create([
            'name' => 'Kompleks Ilmu An Nur',
            'status' => 'verified',
        ]);

        Event::factory()->for($matchInstitution)->create([
            'title' => 'Kuliah Subuh Institusi A',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        Event::factory()->for($otherInstitution)->create([
            'title' => 'Kuliah Subuh Institusi B',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        $response = $this->get(eventsIndexUrl('search=Al%20Hikmah'));

        $response->assertOk()
            ->assertDontSee('Kuliah Subuh Institusi A')
            ->assertDontSee('Kuliah Subuh Institusi B');
    });

    it('does not match person names in the event keyword search', function () {
        $matchPerson = Person::factory()->create([
            'name' => 'Ustaz Samad Al-Bakri',
            'status' => 'verified',
        ]);

        $otherPerson = Person::factory()->create([
            'name' => 'Ustaz Ahmad Zain',
            'status' => 'verified',
        ]);

        $matchEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Person A',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $matchEvent->persons()->attach($matchPerson->id, ['visibility' => 'public', 'status' => 'active']);

        $otherEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Person B',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $otherEvent->persons()->attach($otherPerson->id, ['visibility' => 'public', 'status' => 'active']);

        $response = $this->get(eventsIndexUrl('search=Samad'));

        $response->assertOk()
            ->assertDontSee('Kuliah Person A')
            ->assertDontSee('Kuliah Person B');
    });

    it('does not match key person names in the event keyword search', function () {
        $matchEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Usul Fiqh',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $matchEvent->keyPeople()->create([
            'visibility' => 'public',
            'status' => 'active',
            'display_name' => 'Ustaz Tarmizi Jamaluddin',
            'role_code' => EventKeyPersonRole::Speaker->value,
            'sort_order' => 1,
        ]);

        $otherEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Tauhid',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $otherEvent->keyPeople()->create([
            'visibility' => 'public',
            'status' => 'active',
            'display_name' => 'Ustaz Hafiz Rahim',
            'role_code' => EventKeyPersonRole::Speaker->value,
            'sort_order' => 1,
        ]);

        $response = $this->get(eventsIndexUrl('search=Tarmizi'));

        $response->assertOk()
            ->assertDontSee('Kuliah Usul Fiqh')
            ->assertDontSee('Kuliah Tauhid');
    });

    it('filters events by attached speaker name using the person name filter', function () {
        $matchPerson = Person::factory()->create([
            'name' => 'Ustaz Samad Al-Bakri',
            'status' => 'verified',
        ]);

        $otherPerson = Person::factory()->create([
            'name' => 'Ustaz Ahmad Zain',
            'status' => 'verified',
        ]);

        $matchEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Nama Penceramah A',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $matchEvent->persons()->attach($matchPerson->id, ['visibility' => 'public', 'status' => 'active']);

        $otherEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Nama Penceramah B',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $otherEvent->persons()->attach($otherPerson->id, ['visibility' => 'public', 'status' => 'active']);

        $response = $this->get(eventsIndexUrl(['person_name_search' => 'Samad']));

        $response->assertOk()
            ->assertSee('Kuliah Nama Penceramah A')
            ->assertDontSee('Kuliah Nama Penceramah B');
    });

    it('matches any key person role with the person name filter', function () {
        $matchEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Nama Bilal',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $matchEvent->keyPeople()->create([
            'visibility' => 'public',
            'status' => 'active',
            'display_name' => 'Bilal Rashid',
            'role_code' => EventKeyPersonRole::Bilal->value,
            'sort_order' => 1,
        ]);

        $otherEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Tanpa Bilal',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $otherEvent->keyPeople()->create([
            'visibility' => 'public',
            'status' => 'active',
            'display_name' => 'Ustaz Halim Yusof',
            'role_code' => EventKeyPersonRole::Speaker->value,
            'sort_order' => 1,
        ]);

        $response = $this->get(eventsIndexUrl(['person_name_search' => 'Rashid']));

        $response->assertOk()
            ->assertSee('Kuliah Nama Bilal')
            ->assertDontSee('Kuliah Tanpa Bilal');
    });

    it('shows the person name filter chip and keeps it in the saved search query', function () {
        Livewire::test(Index::class)
            ->set('filterData.person_name_search', 'Samad')
            ->assertSet('person_name_search', 'Samad')
            ->assertSee('Nama penceramah')
            ->assertSee('Samad');
    });

    it('filters speakers through the penceramah multi-select and shows their chips', function () {
        $firstSpeaker = Person::factory()->create(['status' => 'verified', 'name' => 'Ustaz Pilihan Pertama']);
        $secondSpeaker = Person::factory()->create(['status' => 'verified', 'name' => 'Ustaz Pilihan Kedua']);

        Livewire::test(Index::class)
            ->set('filterData.person_ids', [$firstSpeaker->id, $secondSpeaker->id])
            ->assertSet('person_ids', [$firstSpeaker->id, $secondSpeaker->id])
            ->assertSee(__('Penceramah'))
            ->assertSee('Ustaz Pilihan Pertama')
            ->assertSee('Ustaz Pilihan Kedua');
    });

    it('supports saving a search that only uses the person name filter', function () {
        expect(app(EventSearchFilterNormalizer::class)->normalizeForStorage([
            'person_name_search' => '  Samad  ',
            'unknown_key' => 'ignored',
        ]))->toBe(['person_name_search' => 'Samad']);
    });

    it('applies the imam id filter from an event search query', function () {
        $imam = Person::factory()->create([
            'name' => 'Imam Search Filter',
            'status' => 'verified',
        ]);

        $matchEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Imam Search Filter',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $matchEvent->keyPeople()->create([
            'visibility' => 'public',
            'status' => 'active',
            'display_name' => $imam->name,
            'involveable_type' => 'person',
            'involveable_id' => $imam->id,
            'role_code' => EventKeyPersonRole::Imam->value,
            'sort_order' => 1,
        ]);

        $otherEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Tanpa Imam Search Filter',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        $this->get(eventsIndexUrl(['imam_ids' => [$imam->id]]))
            ->assertOk()
            ->assertSee('Kuliah Imam Search Filter')
            ->assertDontSee('Kuliah Tanpa Imam Search Filter');
    });

    it('does not match reference titles in the event keyword search', function () {
        $matchReference = Reference::factory()->create([
            'title' => 'Kitab Al Fiqh Al Islami',
            'status' => 'verified',
        ]);

        $otherReference = Reference::factory()->create([
            'title' => 'Syarah Matan Ghayah',
            'status' => 'verified',
        ]);

        $matchEvent = createVisibleEventForSearch([
            'title' => 'Halaqah Rujukan A',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $matchEvent->references()->attach($matchReference->id);

        $otherEvent = createVisibleEventForSearch([
            'title' => 'Halaqah Rujukan B',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $otherEvent->references()->attach($otherReference->id);

        $response = $this->get(eventsIndexUrl('search=Al%20Fiqh'));

        $response->assertOk()
            ->assertDontSee('Halaqah Rujukan A')
            ->assertDontSee('Halaqah Rujukan B');
    });

    it('searches events by reference author when the reference is attached', function () {
        $matchAuthor = Person::factory()->create([
            'name' => 'Qudama AlMaqdisi Unique',
            'status' => 'verified',
        ]);

        $otherAuthor = Person::factory()->create([
            'name' => 'Taymiyya AlHanbali Unique',
            'status' => 'verified',
        ]);

        $matchReference = Reference::factory()->withAuthors([(string) $matchAuthor->getKey()])->create([
            'title' => 'Kitab Al Fiqh',
            'status' => 'verified',
        ]);

        $otherReference = Reference::factory()->withAuthors([(string) $otherAuthor->getKey()])->create([
            'title' => 'Kitab Al Aqidah',
            'status' => 'verified',
        ]);

        $matchEvent = createVisibleEventForSearch([
            'title' => 'Halaqah Author A',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $matchEvent->references()->attach($matchReference->id);

        $otherEvent = createVisibleEventForSearch([
            'title' => 'Halaqah Author B',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $otherEvent->references()->attach($otherReference->id);

        $results = app(EventSearchService::class)->search(
            query: 'Qudama AlMaqdisi',
            filters: [],
            perPage: 20,
            sort: 'time',
        );

        expect(collect($results->items())->pluck('title')->all())
            ->toContain('Halaqah Author A')
            ->not->toContain('Halaqah Author B');
    });

    it('filters events by reference_author_search filter', function () {
        $matchAuthor = Person::factory()->create([
            'name' => 'Muhammad Abduh',
            'status' => 'verified',
        ]);

        $otherAuthor = Person::factory()->create([
            'name' => 'Ibn Kathir',
            'status' => 'verified',
        ]);

        $matchReference = Reference::factory()->withAuthors([(string) $matchAuthor->getKey()])->create([
            'title' => 'Risalah Tawhid',
            'status' => 'verified',
        ]);

        $otherReference = Reference::factory()->withAuthors([(string) $otherAuthor->getKey()])->create([
            'title' => 'Al Bidaya Wal Nihaya',
            'status' => 'verified',
        ]);

        $matchEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Abduh Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $matchEvent->references()->attach($matchReference->id);

        $noMatchEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Ibn Kathir No Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $noMatchEvent->references()->attach($otherReference->id);

        $results = app(EventSearchService::class)->search(
            filters: ['reference_author_search' => ['Muhammad Abduh']],
            perPage: 20,
            sort: 'time',
        );

        expect(collect($results->items())->pluck('title')->all())
            ->toContain('Kuliah Abduh Match')
            ->not->toContain('Kuliah Ibn Kathir No Match');

        $scalarResults = app(EventSearchService::class)->search(
            filters: ['reference_author_search' => 'Muhammad Abduh'],
            perPage: 20,
            sort: 'time',
        );

        $noResults = app(EventSearchService::class)->search(
            filters: ['reference_author_search' => ['Author Not Present']],
            perPage: 20,
            sort: 'time',
        );

        expect(collect($scalarResults->items())->pluck('title')->all())
            ->toContain('Kuliah Abduh Match')
            ->not->toContain('Kuliah Ibn Kathir No Match')
            ->and($noResults->total())->toBe(0);
    });

    it('excludes institution name from search expansion when search_include_institutions is false', function () {
        $institution = Institution::factory()->create([
            'name' => 'Markaz Ilmu Sejahtera',
            'status' => 'verified',
        ]);

        $institutionEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Unique Xqrz',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
            'institution_id' => $institution->id,
        ]);

        // With institution scope enabled (default), event surfaces via institution name.
        $withScope = app(EventSearchService::class)->search(
            query: 'Markaz Ilmu Sejahtera',
            filters: ['search_include_institutions' => true],
            perPage: 20,
            sort: 'time',
        );

        expect(collect($withScope->items())->pluck('title')->all())
            ->toContain('Kuliah Unique Xqrz');

        // With institution scope disabled, event must not appear.
        $withoutScope = app(EventSearchService::class)->search(
            query: 'Markaz Ilmu Sejahtera',
            filters: ['search_include_institutions' => false],
            perPage: 20,
            sort: 'time',
        );

        expect(collect($withoutScope->items())->pluck('title')->all())
            ->not->toContain('Kuliah Unique Xqrz');
    });

    it('excludes person name from search expansion when search_include_persons is false', function () {
        $person = Person::factory()->create([
            'name' => 'Ustaz Zakaria Najib',
            'status' => 'verified',
        ]);

        $personEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Person Scope Xqrz',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $personEvent->keyPeople()->create([
            'visibility' => 'public',
            'status' => 'active',
            'involveable_type' => 'person',
            'involveable_id' => $person->id,
            'display_name' => $person->name,
            'role_code' => EventKeyPersonRole::Speaker->value,
        ]);

        // With person scope enabled (default), event surfaces via person name.
        $withScope = app(EventSearchService::class)->search(
            query: 'Zakaria Najib',
            filters: ['search_include_persons' => true],
            perPage: 20,
            sort: 'time',
        );

        expect(collect($withScope->items())->pluck('title')->all())
            ->toContain('Kuliah Person Scope Xqrz');

        // With person scope disabled, event must not appear.
        $withoutScope = app(EventSearchService::class)->search(
            query: 'Zakaria Najib',
            filters: ['search_include_persons' => false],
            perPage: 20,
            sort: 'time',
        );

        expect(collect($withoutScope->items())->pluck('title')->all())
            ->not->toContain('Kuliah Person Scope Xqrz');
    });

    it('excludes reference from search expansion when search_include_references is false', function () {
        $reference = Reference::factory()->create([
            'title' => 'Tafsir Ibn Juzayy',
            'status' => 'verified',
        ]);

        $referenceEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Reference Scope Xqrz',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $referenceEvent->references()->attach($reference->id);

        // With reference scope enabled (default), event surfaces via reference title.
        $withScope = app(EventSearchService::class)->search(
            query: 'Ibn Juzayy',
            filters: ['search_include_references' => true],
            perPage: 20,
            sort: 'time',
        );

        expect(collect($withScope->items())->pluck('title')->all())
            ->toContain('Kuliah Reference Scope Xqrz');

        // With reference scope disabled, event must not appear.
        $withoutScope = app(EventSearchService::class)->search(
            query: 'Ibn Juzayy',
            filters: ['search_include_references' => false],
            perPage: 20,
            sort: 'time',
        );

        expect(collect($withoutScope->items())->pluck('title')->all())
            ->not->toContain('Kuliah Reference Scope Xqrz');
    });

    it('does not search events by venue name when title does not match', function () {
        $matchVenue = Venue::factory()->create([
            'name' => 'Surau Taman Melawati',
            'status' => 'verified',
        ]);

        $otherVenue = Venue::factory()->create([
            'name' => 'Masjid Al Irsyad',
            'status' => 'verified',
        ]);

        Event::factory()->for($matchVenue)->create([
            'title' => 'Kuliah Lokasi A Xyznotmatch',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        Event::factory()->for($otherVenue)->create([
            'title' => 'Kuliah Lokasi B Xyznotmatch',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        $response = $this->get(eventsIndexUrl('search=Melawati'));

        $response->assertOk()
            ->assertDontSee('Kuliah Lokasi A Xyznotmatch')
            ->assertDontSee('Kuliah Lokasi B Xyznotmatch');
    });

    it('supports fuzzy search with minor title typos', function () {
        $matchVenue = Venue::factory()->create([
            'name' => 'Surau Taman Melawati',
            'status' => 'verified',
        ]);

        $otherVenue = Venue::factory()->create([
            'name' => 'Masjid Al Irsyad',
            'status' => 'verified',
        ]);

        Event::factory()->for($matchVenue)->create([
            'title' => 'Kuliah Maghrib Melawati',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        Event::factory()->for($otherVenue)->create([
            'title' => 'Kuliah Maghrib Irsyad',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        $response = $this->get(eventsIndexUrl('search=Melawti'));

        $response->assertOk()
            ->assertSee('Kuliah Maghrib Melawati')
            ->assertDontSee('Kuliah Maghrib Irsyad');
    });

    it('supports fuzzy search with adjacent transposition title typos', function () {
        config()->set('scout.driver', 'collection');

        createVisibleEventForSearch([
            'title' => 'Kuliah Ahmad',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);

        createVisibleEventForSearch([
            'title' => 'Kuliah Aziz',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);

        $events = app(EventSearchService::class)->search(
            query: 'Ahmda',
            filters: [],
            perPage: 20,
            sort: 'time',
        );

        expect(collect($events->items())->pluck('title')->all())
            ->toContain('Kuliah Ahmad')
            ->not->toContain('Kuliah Aziz');
    });

    it('preserves all fuzzy title matches beyond the former candidate cap', function () {
        config()->set('scout.driver', 'collection');

        $institution = Institution::factory()->create();

        foreach (range(1, 251) as $index) {
            createVisibleEventForSearch([
                'title' => "Samadx Alpha {$index}",
                'institution_id' => $institution->id,
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now(),
                'starts_at' => now()->addDay()->addMinutes($index),
            ]);
        }

        createVisibleEventForSearch([
            'title' => 'Samadx',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addYear(),
        ]);

        $events = app(EventSearchService::class)->search(
            query: 'Samdax',
            filters: [],
            perPage: 20,
            sort: 'relevance',
        );

        expect(collect($events->items())->pluck('title')->all())
            ->toContain('Samadx')
            ->and($events->total)->toBe(252);

        $service = app(EventSearchService::class);
        $hits = $service->searchIds('Samdax', [], 20, 'time');
        $chronological = $service->search('Samdax', [], 20, 'time');

        expect($hits->total)->toBe(252)
            ->and($hits->eventIds)->toHaveCount(20)
            ->and(collect($chronological->items())->pluck('title')->all())->not->toContain('Samadx')
            ->and($hits->eventIds)->toBe(collect($chronological->items())->pluck('id')->all());

        $discovery = app(PostgresEventDiscovery::class);
        $directLastPage = $discovery->paginatePublicScheduleOccurrences('Samadx', ['time_scope' => 'all'], 13, 20, 'time');
        $fuzzyLastPage = $discovery->paginatePublicScheduleOccurrences('Samdax', ['time_scope' => 'all'], 13, 20, 'time');

        expect($directLastPage['total'])->toBe(252)
            ->and($directLastPage['rows'])->toHaveCount(12)
            ->and($fuzzyLastPage['total'])->toBe(252)
            ->and($fuzzyLastPage['rows'])->toBe($directLastPage['rows']);
    });

    it('updates event results live when search changes', function () {
        $matchVenue = Venue::factory()->create([
            'name' => 'Surau Taman Melawati',
            'status' => 'verified',
        ]);

        $otherVenue = Venue::factory()->create([
            'name' => 'Masjid Al Irsyad',
            'status' => 'verified',
        ]);

        Event::factory()->for($matchVenue)->create([
            'title' => 'Live Search Melawati',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        Event::factory()->for($otherVenue)->create([
            'title' => 'Live Search Irsyad',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        $component = Livewire::test(Index::class)
            ->set('search', 'Melawti')
            ->assertSet('search', 'Melawti');

        $eventTitles = collect($component->instance()->scheduleItems->items())
            ->map(static fn (PublicScheduleLeaf $leaf): string => $leaf->title())
            ->all();

        expect($eventTitles)
            ->toContain('Live Search Melawati')
            ->not->toContain('Live Search Irsyad');
    });

    it('filters events by multiple prayer_time enum values in advanced filters', function () {
        createVisibleEventForSearch([
            'title' => 'Enum Filter Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
            'timing_mode' => TimingMode::PrayerRelative,
            'prayer_reference' => PrayerReference::Maghrib,
            'prayer_display_text' => 'Selepas Maghrib',
        ]);

        createVisibleEventForSearch([
            'title' => 'Enum Filter Isyak Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
            'timing_mode' => TimingMode::PrayerRelative,
            'prayer_reference' => PrayerReference::Isha,
            'prayer_display_text' => 'Selepas Isyak',
        ]);

        createVisibleEventForSearch([
            'title' => 'Enum Filter No Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
            'timing_mode' => TimingMode::PrayerRelative,
            'prayer_reference' => PrayerReference::Asr,
            'prayer_display_text' => 'Selepas Asar',
        ]);

        $response = $this->get(eventsIndexUrl([
            'prayer_time' => [
                EventPrayerTime::SelepasMaghrib->value,
                EventPrayerTime::SelepasIsyak->value,
            ],
        ]));

        $response->assertOk()
            ->assertSee('Enum Filter Match')
            ->assertSee('Enum Filter Isyak Match')
            ->assertDontSee('Enum Filter No Match');
    });

    it('filters events by institution in advanced filters', function () {
        $includedInstitution = Institution::factory()->create(['status' => 'verified']);
        $excludedInstitution = Institution::factory()->create(['status' => 'verified']);

        Event::factory()->for($includedInstitution)->create([
            'title' => 'Institution Match Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        Event::factory()->for($excludedInstitution)->create([
            'title' => 'Institution Excluded Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        $response = $this->get(eventsIndexUrl([
            'institution_id' => $includedInstitution->id,
        ]));

        $response->assertOk()
            ->assertSee('Institution Match Event')
            ->assertDontSee('Institution Excluded Event');
    });

    it('keeps the selected institution when the new location scope still contains it', function () {
        $country = ensureMalaysiaCountryForTests();
        $geo = createTestPackageGeography('Negeri Kekal '.uniqid(), 'Daerah Kekal '.uniqid());
        $institution = Institution::factory()->create(['status' => 'verified']);
        updatePrimaryAddressForSearch($institution, $geo['address']);

        Livewire::withQueryParams([
            'country_id' => (string) $country->getKey(),
            'institution_id' => (string) $institution->getKey(),
        ])->test(Index::class)
            ->set('filterData.state_id', (string) $geo['state']->getKey())
            ->assertSet('institution_id', (string) $institution->getKey())
            ->assertSet('filterData.institution_id', (string) $institution->getKey());
    });
});
