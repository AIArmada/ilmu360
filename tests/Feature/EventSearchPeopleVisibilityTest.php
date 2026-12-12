<?php

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Events\Data\EventFormat;
use App\Features\Discovery\Services\EventDiscoveryCriteriaFactory;
use App\Features\Discovery\Services\EventSearchService;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\EntryPoints\Livewire\Pages\Index;
use App\Features\Events\Models\Event;
use App\Features\Events\Queries\PostgresEventDiscovery;
use App\Features\Events\Queries\TypesenseEventDiscovery;
use App\Features\Events\Services\PublicScheduleDiscoveryService;
use App\Features\Events\Support\PublicScheduleLeaf;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\PrayerReference;
use App\Features\References\Models\Reference;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Support/EventSearchFixtures.php';

describe('Event Search Filters', function () {
    beforeEach(function () {
        // Set locale to English for tests
        app()->setLocale('en');
        // Get an actual state for filtering
        $this->state = ensureMalaysiaStateForTests();
    });

    it('filters events by PIC linked profile and free-text name', function () {
        $linkedPic = Person::factory()->create([
            'name' => 'Ustaz Linked PIC',
            'status' => 'verified',
        ]);

        $linkedPicEvent = createVisibleEventForSearch([
            'title' => 'Linked PIC Majlis',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);
        $linkedPicEvent->keyPeople()->create([
            'role_code' => EventKeyPersonRole::PersonInCharge->value,
            'involveable_type' => 'person',
            'involveable_id' => $linkedPic->id,
            'sort_order' => 1,
            'visibility' => 'public',
            'status' => 'active',
        ]);

        $freeTextPicEvent = createVisibleEventForSearch([
            'title' => 'Free Text PIC Majlis',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);
        $freeTextPicEvent->keyPeople()->create([
            'role_code' => EventKeyPersonRole::PersonInCharge->value,
            'display_name' => 'Encik Free Text Penyelaras',
            'sort_order' => 1,
            'visibility' => 'public',
            'status' => 'active',
        ]);

        $otherEvent = createVisibleEventForSearch([
            'title' => 'Other Majlis',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(3),
        ]);
        $otherEvent->keyPeople()->create([
            'role_code' => EventKeyPersonRole::Moderator->value,
            'display_name' => 'Encik Free Text Penyelaras',
            'sort_order' => 1,
            'visibility' => 'public',
            'status' => 'active',
        ]);

        $linkedProfileQuery = http_build_query(['person_in_charge_ids' => [$linkedPic->id]]);

        $this->get(eventsIndexUrl($linkedProfileQuery))
            ->assertOk()
            ->assertSee('Linked PIC Majlis')
            ->assertSee('PIC / Coordinator: Ustaz Linked PIC')
            ->assertDontSee('Free Text PIC Majlis')
            ->assertDontSee('Other Majlis');

        $freeTextQuery = http_build_query(['person_in_charge_search' => 'Free Text']);

        $this->get(eventsIndexUrl($freeTextQuery))
            ->assertOk()
            ->assertSee('Free Text PIC Majlis')
            ->assertSee('PIC / Coordinator Name: Free Text')
            ->assertDontSee('Linked PIC Majlis')
            ->assertDontSee('Other Majlis');
    });

    it('filters events by selected kategori (domain tags)', function () {
        $aqidahTag = submitEventTerm('domain');
        $aqidahTag->update(['name' => 'Aqidah']);
        $akhlakTag = submitEventTerm('domain');
        $akhlakTag->update(['name' => 'Akhlak']);

        $aqidahEvent = createVisibleEventForSearch([
            'title' => 'Aqidah Intensive',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        attachTermToEventForTest($aqidahEvent, $aqidahTag);

        $akhlakEvent = createVisibleEventForSearch([
            'title' => 'Akhlak Session',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);
        attachTermToEventForTest($akhlakEvent, $akhlakTag);

        $query = http_build_query(['domain_tag_ids' => [$aqidahTag->id]]);

        $response = $this->get(eventsIndexUrl($query));

        $response->assertOk()
            ->assertSee('Aqidah Intensive')
            ->assertDontSee('Akhlak Session')
            ->assertSee('Aqidah');
    });

    it('filters events by selected sumber rujukan utama tags', function () {
        $quranTag = submitEventTerm('source');
        $quranTag->update(['name' => 'Quran']);
        $hadithTag = submitEventTerm('source');
        $hadithTag->update(['name' => 'Hadith']);

        $quranEvent = createVisibleEventForSearch([
            'title' => 'Quran Study Circle',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        attachTermToEventForTest($quranEvent, $quranTag);

        $hadithEvent = createVisibleEventForSearch([
            'title' => 'Hadith Workshop',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);
        attachTermToEventForTest($hadithEvent, $hadithTag);

        $query = http_build_query(['source_tag_ids' => [$quranTag->id]]);

        $response = $this->get(eventsIndexUrl($query));

        $response->assertOk()
            ->assertSee('Quran Study Circle')
            ->assertDontSee('Hadith Workshop');
    });

    it('filters events by selected tema isu tags', function () {
        $familyTag = submitEventTerm('issue');
        $familyTag->update(['name' => 'Keluarga']);
        $economyTag = submitEventTerm('issue');
        $economyTag->update(['name' => 'Ekonomi']);

        $familyEvent = createVisibleEventForSearch([
            'title' => 'Isu Keluarga Semasa',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        attachTermToEventForTest($familyEvent, $familyTag);

        $economyEvent = createVisibleEventForSearch([
            'title' => 'Perbincangan Isu Ekonomi',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);
        attachTermToEventForTest($economyEvent, $economyTag);

        $query = http_build_query(['issue_tag_ids' => [$familyTag->id]]);

        $response = $this->get(eventsIndexUrl($query));

        $response->assertOk()
            ->assertSee('Isu Keluarga Semasa')
            ->assertDontSee('Perbincangan Isu Ekonomi');
    });

    it('filters events by selected rujukan kitab buku', function () {
        $riyadhRef = Reference::factory()->create([
            'title' => 'Riyadhus Solihin',
            'status' => 'verified',
        ]);

        $bulughRef = Reference::factory()->create([
            'title' => 'Bulughul Maram',
            'status' => 'verified',
        ]);

        $riyadhEvent = createVisibleEventForSearch([
            'title' => 'Riyadh Session',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $riyadhEvent->references()->attach($riyadhRef->id);

        $bulughEvent = createVisibleEventForSearch([
            'title' => 'Bulugh Session',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);
        $bulughEvent->references()->attach($bulughRef->id);

        $query = http_build_query(['reference_ids' => [$riyadhRef->id]]);

        $response = $this->get(eventsIndexUrl($query));

        $response->assertOk()
            ->assertSee('Riyadh Session')
            ->assertDontSee('Bulugh Session');
    });

    it('lists public events by status', function (?string $query) {
        createVisibleEventForSearch([
            'title' => 'Approved Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        createVisibleEventForSearch([
            'title' => 'Pending Event',
            'status' => 'pending',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        createVisibleEventForSearch([
            'title' => 'Cancelled Event',
            'status' => 'cancelled',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        createVisibleEventForSearch([
            'title' => 'Draft Event',
            'status' => 'draft',
            'visibility' => 'public',
            'starts_at' => now()->addDays(3),
        ]);

        createVisibleEventForSearch([
            'title' => 'Private Event',
            'status' => 'approved',
            'visibility' => 'private',
            'published_at' => now(),
            'starts_at' => now()->addDays(4),
        ]);

        $response = $this->get(eventsIndexUrl(['search' => $query]));

        $response->assertOk()
            ->assertSee('Approved Event')
            ->assertSee('Pending Event')
            ->assertSee('Cancelled Event')
            ->assertDontSee('Draft Event')
            ->assertDontSee('Private Event');
    })->with(['browse' => null, 'text search' => 'Event']);

    it('includes public statuses and excludes non-public events from each discovery adapter', function (string $adapter) {
        config()->set('scout.driver', 'database');

        $approved = createVisibleEventForSearch([
            'title' => 'Approved Visibility Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);

        $publicStatusEvents = collect(['pending', 'cancelled'])->map(fn (string $status): Event => createVisibleEventForSearch([
            'title' => ucfirst($status).' Visibility Event',
            'status' => $status,
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]));

        createVisibleEventForSearch([
            'title' => 'Draft Visibility Event',
            'status' => 'draft',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);

        $criteria = app(EventDiscoveryCriteriaFactory::class)->fromSearch(null, [], 20, 'time');
        $results = app($adapter)->search($criteria);

        expect(collect($results->items())->pluck('id')->all())
            ->toEqualCanonicalizing([$approved->id, ...$publicStatusEvents->pluck('id')->all()]);
    })->with([PostgresEventDiscovery::class, TypesenseEventDiscovery::class]);

    it('paginates results', function () {
        foreach (range(1, 13) as $index) {
            Event::factory()->create([
                'institution_id' => Institution::factory(),
                'default_venue_id' => null,
                'delivery_mode' => EventFormat::InPerson,
                'title' => 'Event '.$index,
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now(),
                'starts_at' => now()->addDays($index),
            ]);
        }

        $response = $this->get(eventsIndexUrl());

        $response->assertOk()
            ->assertSee('Event 12')
            ->assertDontSee('Event 13')
            ->assertSee('const targetSelector = &#039;#event-results&#039;;', false);
    });

    it('eager loads event card relationships', function () {
        config(['scout.driver' => 'database']);

        $institution = Institution::factory()->create();
        $venue = Venue::factory()->create();

        Event::factory()
            ->for($institution)
            ->for($venue)
            ->hasPersons(1)
            ->create([
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now(),
                'starts_at' => now()->addDays(1),
                'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
            ]);

        $events = app(EventSearchService::class)->search(
            filters: [],
            perPage: 20,
            sort: 'time'
        );

        $event = collect($events->items())->first();

        expect($event)->not->toBeNull()
            ->and($event->institution)->not->toBeNull()
            ->and($event->venue)->not->toBeNull()
            ->and($event->persons)->not->toBeEmpty()
            ->and($event->card_image_url)->not->toBeEmpty();

        if ($event->institution !== null) {
            expect($event->institution)->toHaveKey('name');
        }

        if ($event->persons !== []) {
            expect($event->persons[0])->toHaveKey('name');
        }
    });

    it('uses cover media for card images in search results when poster is missing', function () {
        config(['scout.driver' => 'database']);
        Storage::fake('public');
        config()->set('media-library.disk_name', 'public');

        $event = createVisibleEventForSearch([
            'title' => 'Cover Only Search Card Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        $event->addMedia(UploadedFile::fake()->image('cover-only.jpg', 1600, 900))
            ->toMediaCollection('cover');

        $results = app(EventSearchService::class)->search(
            query: 'Cover Only Search Card Event',
            filters: [],
            perPage: 20,
            sort: 'time',
        );

        $resultEvent = collect($results->items())->first();

        expect($resultEvent)->not->toBeNull()
            ->and($resultEvent?->card_image_url)->not->toContain('images/placeholders/event.png')
            ->and($resultEvent?->card_image_url)->toContain('cover');
    });

    it('does not display the event count heading', function () {
        Event::factory()->count(5)->create([
            'institution_id' => Institution::factory(),
            'default_venue_id' => null,
            'delivery_mode' => EventFormat::InPerson,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        $response = $this->get(eventsIndexUrl());

        $response->assertOk()
            ->assertDontSee('majlis dijumpai');
    });

    it('ignores prayer time filter when timing mode is absolute', function () {
        createVisibleEventForSearch([
            'title' => 'Absolute Timing Event',
            'status' => 'approved',
            'visibility' => 'public',
            'timing_mode' => TimingMode::Absolute,
            'published_at' => now(),
            'starts_at' => now()->addDays(2)->setTime(20, 0),
        ]);

        createVisibleEventForSearch([
            'title' => 'Prayer Relative Timing Event',
            'status' => 'approved',
            'visibility' => 'public',
            'timing_mode' => TimingMode::PrayerRelative,
            'prayer_display_text' => 'Selepas Maghrib',
            'published_at' => now(),
            'starts_at' => now()->addDays(2)->setTime(20, 0),
        ]);

        $response = $this->get(eventsIndexUrl([
            'timing_mode' => TimingMode::Absolute->value,
            'prayer_time' => 'Selepas Maghrib',
        ]));

        $response->assertOk()
            ->assertSee('Absolute Timing Event')
            ->assertDontSee('Prayer Relative Timing Event');
    });

    it('treats explicit false URL filter as active and keeps active filter chips visible', function () {
        createVisibleEventForSearch([
            'title' => 'No URL Event',
            'status' => 'approved',
            'visibility' => 'public',
            'event_url' => null,
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        createVisibleEventForSearch([
            'title' => 'Has URL Event',
            'status' => 'approved',
            'visibility' => 'public',
            'event_url' => 'https://example.com/event',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        $response = $this->get(eventsIndexUrl('has_event_url=0'));

        $response->assertOk()
            ->assertSee('No URL Event')
            ->assertDontSee('Has URL Event')
            ->assertSee('No Event URL')
            ->assertSee('Clear All Filters')
            ->assertSee('Save This Search');
    });

    it('drops the links section from the sidebar but still honours its filters from a url', function () {
        createVisibleEventForSearch([
            'title' => 'Broadcast Only Event',
            'status' => 'approved',
            'visibility' => 'public',
            'event_url' => null,
            'live_url' => 'https://youtube.com/live/broadcast',
            'ends_at' => now()->addDays(2),
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);

        createVisibleEventForSearch([
            'title' => 'No Broadcast Event',
            'status' => 'approved',
            'visibility' => 'public',
            'event_url' => null,
            'live_url' => null,
            'ends_at' => null,
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);

        Livewire::test(Index::class)
            ->assertDontSee('wire:model.live="filterData.has_event_url"', false)
            ->assertDontSee('wire:model.live="filterData.has_live_url"', false)
            ->assertDontSee('wire:model.live="filterData.has_end_time"', false);

        $this->get(eventsIndexUrl('has_live_url=1'))
            ->assertOk()
            ->assertSee('Broadcast Only Event')
            ->assertDontSee('No Broadcast Event');
    });

    it('filters events by held date overlap range', function () {
        createVisibleEventForSearch([
            'title' => 'Overlap Via End Time',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(4)->setTime(20, 0),
            'ends_at' => now()->addDays(5)->setTime(9, 0),
        ]);

        createVisibleEventForSearch([
            'title' => 'Within Held Range',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(6)->setTime(12, 0),
            'ends_at' => null,
        ]);

        createVisibleEventForSearch([
            'title' => 'Outside Before Range',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2)->setTime(10, 0),
            'ends_at' => now()->addDays(3)->setTime(10, 0),
        ]);

        createVisibleEventForSearch([
            'title' => 'Outside After Range',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(7)->setTime(10, 0),
            'ends_at' => now()->addDays(8)->setTime(10, 0),
        ]);

        $query = http_build_query([
            'starts_after' => now()->addDays(5)->toDateString(),
            'starts_before' => now()->addDays(6)->toDateString(),
        ]);

        $response = $this->get(eventsIndexUrl($query));

        $response->assertOk()
            ->assertSee('Overlap Via End Time')
            ->assertSee('Within Held Range')
            ->assertDontSee('Outside Before Range')
            ->assertDontSee('Outside After Range');
    });

    it('filters events by prayer_time keyword in advanced filters', function () {
        createVisibleEventForSearch([
            'title' => 'Kuliah Selepas Maghrib',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
            'timing_mode' => TimingMode::PrayerRelative,
            'prayer_reference' => PrayerReference::Maghrib,
            'prayer_display_text' => 'Selepas Maghrib',
        ]);

        createVisibleEventForSearch([
            'title' => 'Kuliah Selepas Subuh',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
            'timing_mode' => TimingMode::PrayerRelative,
            'prayer_reference' => PrayerReference::Fajr,
            'prayer_display_text' => 'Selepas Subuh',
        ]);

        $response = $this->get(eventsIndexUrl('prayer_time=Selepas+Maghrib'));

        $response->assertOk()
            ->assertSee('Kuliah Selepas Maghrib')
            ->assertDontSee('Kuliah Selepas Subuh');
    });

    it('interprets starts_after date in the user timezone', function () {
        $userTimezone = 'Asia/Kuala_Lumpur';
        $localFilterDate = now($userTimezone)->addDays(2)->toDateString();

        $includedStartUtc = Carbon::parse($localFilterDate.' 01:00:00', $userTimezone)->setTimezone('UTC');
        $excludedStartUtc = Carbon::parse($localFilterDate.' 23:30:00', $userTimezone)
            ->subDay()
            ->setTimezone('UTC');

        createVisibleEventForSearch([
            'title' => 'Timezone Included Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => $includedStartUtc,
            'ends_at' => null,
        ]);

        createVisibleEventForSearch([
            'title' => 'Timezone Excluded Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => $excludedStartUtc,
            'ends_at' => null,
        ]);

        $component = Livewire::withCookie('user_timezone', $userTimezone)
            ->test(Index::class)
            ->set('starts_after', $localFilterDate);

        $eventTitles = collect($component->instance()->scheduleItems->items())
            ->map(static fn (PublicScheduleLeaf $leaf): string => $leaf->title())
            ->all();

        expect($eventTitles)
            ->toContain('Timezone Included Event')
            ->not->toContain('Timezone Excluded Event');
    });

    it('hydrates canonical date range query params into public filters and form state', function () {
        $userTimezone = 'Asia/Kuala_Lumpur';
        $expectedDate = '2026-04-17';

        createVisibleEventForSearch([
            'title' => 'Date Query Included Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => Carbon::parse('2026-04-16 17:00:00', 'UTC'),
            'ends_at' => null,
        ]);

        createVisibleEventForSearch([
            'title' => 'Date Query Previous Day Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => Carbon::parse('2026-04-16 15:30:00', 'UTC'),
            'ends_at' => null,
        ]);

        createVisibleEventForSearch([
            'title' => 'Date Query Next Day Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => Carbon::parse('2026-04-17 16:30:00', 'UTC'),
            'ends_at' => null,
        ]);

        $component = Livewire::withCookie('user_timezone', $userTimezone)
            ->withQueryParams([
                'starts_after' => $expectedDate,
                'starts_before' => $expectedDate,
                'time_scope' => 'all',
            ])
            ->test(Index::class);

        $eventTitles = collect($component->instance()->scheduleItems->items())
            ->map(static fn (PublicScheduleLeaf $leaf): string => $leaf->title())
            ->all();

        expect($eventTitles)
            ->toContain('Date Query Included Event')
            ->not->toContain('Date Query Previous Day Event')
            ->not->toContain('Date Query Next Day Event');

        $component
            ->assertSet('starts_after', $expectedDate)
            ->assertSet('starts_before', $expectedDate)
            ->assertSet('time_scope', 'all')
            ->assertSet('filterData.starts_after', $expectedDate)
            ->assertSet('filterData.starts_before', $expectedDate)
            ->assertSet('filterData.time_scope', 'all');
    });

    it('filters events to past only when time scope is past', function () {
        createVisibleEventForSearch([
            'title' => 'Past Scope Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDays(2)->addHour(),
        ]);

        createVisibleEventForSearch([
            'title' => 'Past Scope Non Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(),
        ]);

        $response = $this->get(eventsIndexUrl('time_scope=past'));

        $response->assertOk()
            ->assertSee('Past Scope Match')
            ->assertDontSee('Past Scope Non Match');
    });

    it('sorts past events newest first', function () {
        createVisibleEventForSearch([
            'title' => 'Past Older Majlis',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->subDays(10),
            'ends_at' => now()->subDays(10)->addHour(),
        ]);

        createVisibleEventForSearch([
            'title' => 'Past Newer Majlis',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDays(2)->addHour(),
        ]);

        $leaves = collect(app(PublicScheduleDiscoveryService::class)->search(
            filters: ['time_scope' => 'past'],
            perPage: 10,
        )->items());

        expect($leaves->map(fn (PublicScheduleLeaf $leaf): string => $leaf->title())->take(2)->all())
            ->toBe(['Past Newer Majlis', 'Past Older Majlis']);
    });

    it('shows both past and upcoming events when time scope is all', function () {
        createVisibleEventForSearch([
            'title' => 'All Scope Past',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->subDays(2),
        ]);

        createVisibleEventForSearch([
            'title' => 'All Scope Upcoming',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        $response = $this->get(eventsIndexUrl('time_scope=all'));

        $response->assertOk()
            ->assertSee('All Scope Past')
            ->assertSee('All Scope Upcoming');
    });

    it('returns distance in database nearby search fallback', function () {
        config(['scout.driver' => 'database']);

        $nearInstitution = Institution::factory()->create();
        $nearVenue = Venue::factory()->create();
        updatePrimaryAddressForSearch($nearVenue, [
            'latitude' => 3.1390,
            'longitude' => 101.6869,
        ]);

        $farInstitution = Institution::factory()->create();
        $farVenue = Venue::factory()->create();
        updatePrimaryAddressForSearch($farVenue, [
            'latitude' => 3.2600,
            'longitude' => 101.8600,
        ]);

        Event::factory()->for($nearVenue)->create([
            'title' => 'Nearby Event',
            'institution_id' => null,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(4),
        ]);

        Event::factory()->for($farVenue)->create([
            'title' => 'Far Event',
            'institution_id' => null,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(4),
        ]);

        $events = app(EventSearchService::class)->searchNearby(
            lat: 3.1390,
            lng: 101.6869,
            radiusKm: 12,
            filters: [],
            perPage: 20
        );

        $eventTitles = collect($events->items())->pluck('title')->all();

        expect($eventTitles)->toContain('Nearby Event')->not->toContain('Far Event');

        $nearest = collect($events->items())->first();

        expect($nearest)->not->toBeNull()
            ->and($events->distances[$nearest->id] ?? null)->not->toBeNull();
    });

    it('returns institution-based events in nearby search when venue is not set', function () {
        config(['scout.driver' => 'database']);

        $nearInstitution = Institution::factory()->create();
        updatePrimaryAddressForSearch($nearInstitution, [
            'latitude' => 3.1390,
            'longitude' => 101.6869,
        ]);

        $farInstitution = Institution::factory()->create();
        updatePrimaryAddressForSearch($farInstitution, [
            'latitude' => 3.2600,
            'longitude' => 101.8600,
        ]);

        Event::factory()->for($nearInstitution)->create([
            'title' => 'Nearby Institution Event',
            'default_venue_id' => null,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(4),
        ]);

        Event::factory()->for($farInstitution)->create([
            'title' => 'Far Institution Event',
            'default_venue_id' => null,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(4),
        ]);

        $events = app(EventSearchService::class)->searchNearby(
            lat: 3.1390,
            lng: 101.6869,
            radiusKm: 15,
            filters: [],
            perPage: 20
        );

        $eventTitles = collect($events->items())->pluck('title')->all();

        expect($eventTitles)->toContain('Nearby Institution Event')->not->toContain('Far Institution Event');

        $nearest = collect($events->items())->firstWhere('title', 'Nearby Institution Event');

        expect($nearest)->not->toBeNull()
            ->and($events->distances[$nearest->id] ?? null)->not->toBeNull();
    });

    it('ignores event-level address records in nearby search', function () {
        config(['scout.driver' => 'database']);

        $institution = Institution::factory()->create();

        $event = Event::factory()->for($institution)->create([
            'title' => 'Event Address Should Be Ignored',
            'delivery_mode' => EventFormat::Online,
            'institution_id' => null,
            'default_venue_id' => null,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(4),
        ]);

        $eventAddress = new Address;
        $eventAddress->forceFill([
            'latitude' => 3.1390,
            'longitude' => 101.6869,
        ])->save();
        $event->attachAddress($eventAddress, 'primary', true);

        $events = app(EventSearchService::class)->searchNearby(
            lat: 3.1390,
            lng: 101.6869,
            radiusKm: 15,
            filters: [],
            perPage: 20
        );

        $eventTitles = collect($events->items())->pluck('title')->all();

        expect($eventTitles)->not->toContain('Event Address Should Be Ignored');
    });
});

it('does not match a public event through a replaced key-person involvement', function (): void {
    $person = Person::factory()->create(['name' => 'Quthub Replaced Participant', 'status' => 'verified']);
    $event = createVisibleEventForSearch([
        'title' => 'Current Participant Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);

    $involvement = $event->keyPeople()->create([
        'role_code' => EventKeyPersonRole::PersonInCharge->value,
        'involveable_type' => 'person',
        'involveable_id' => $person->getKey(),
        'visibility' => 'public',
        'status' => 'active',
    ]);
    $criteria = app(EventDiscoveryCriteriaFactory::class)->fromSearch(null, ['person_in_charge_ids' => [(string) $person->getKey()]], 20, 'time');
    $discovery = app(PostgresEventDiscovery::class);

    expect(collect($discovery->search($criteria)->items())->pluck('id')->all())->toContain((string) $event->getKey());

    $involvement->update(['status' => 'replaced']);

    expect(collect($discovery->search($criteria)->items())->pluck('id')->all())->not->toContain((string) $event->getKey());
});
