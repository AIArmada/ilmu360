<?php

use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Features\Catalog\Actions\CreateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventReference;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use App\Features\Discovery\Api\EventSearchReader;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Api\EventScheduleFact;
use App\Features\Events\Api\EventScheduleReads;
use App\Features\Events\EntryPoints\Livewire\Pages\Index;
use App\Features\Events\EntryPoints\Livewire\Pages\Occurrence;
use App\Features\Events\EntryPoints\Livewire\Pages\Session;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventKeyPerson;
use App\Features\Events\Queries\Postgres\EventHomepageAndCollectionQueries;
use App\Features\Events\Queries\PostgresEventDiscovery;
use App\Features\Events\Queries\PrimaryOccurrenceSql;
use App\Features\Events\Services\PublicScheduleDiscoveryService;
use App\Features\Events\Support\PublicScheduleLeaf;
use App\Features\Institutions\EntryPoints\Livewire\Pages\Show;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\PrayerOffset;
use App\Features\Prayer\Api\PrayerReference;
use App\Features\References\Models\Reference;
use App\Models\User;
use App\Platform\Location\VisitorCountryResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Mockery\MockInterface;

beforeEach(function (): void {
    app(VisitorCountryResolver::class)->forget();
});

it('lists occurrences with meaningful sessions nested under their occurrence', function (): void {
    $event = Event::factory()->create([
        'title' => 'Programme Parent',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'delivery_mode' => EventFormat::InPerson->value,
    ]);

    $occurrenceWithoutSessions = $event->occurrences()->firstOrFail();
    $occurrenceWithoutSessions->update([
        'title' => 'Occurrence Without Sessions',
        'slug' => 'occurrence-without-sessions',
    ]);

    $occurrenceWithSessions = app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Occurrence With Sessions',
        'slug' => 'occurrence-with-sessions',
        'starts_at' => now()->addDays(3),
        'ends_at' => now()->addDays(3)->addHours(2),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    app(CreateEventSessionAction::class)->handle($occurrenceWithSessions, [
        'title' => 'Session One',
        'slug' => 'session-one',
        'starts_at' => now()->addDays(3)->addMinutes(15),
        'ends_at' => now()->addDays(3)->addHour(),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    app(CreateEventSessionAction::class)->handle($occurrenceWithSessions, [
        'title' => 'Session Two',
        'slug' => 'session-two',
        'starts_at' => now()->addDays(3)->addHours(2),
        'ends_at' => now()->addDays(3)->addHours(3),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    $response = $this->get(route('events.index'));

    $response->assertOk()
        ->assertSee('Session One')
        ->assertSee('Session Two')
        ->assertSee('Occurrence Without Sessions')
        ->assertSee('Occurrence With Sessions')
        ->assertSee(route('events.occurrence', [
            'event' => $event,
            'occurrenceSlug' => 'occurrence-without-sessions',
        ]), false)
        ->assertSee(route('events.session', [
            'event' => $event,
            'occurrenceSlug' => 'occurrence-with-sessions',
            'sessionSlug' => 'session-one',
        ]), false);

    $component = Livewire::test(Index::class);

    expect($component->instance()->scheduleItems->total())->toBe(2);
});

it('filters immutable schedule facts before hydrating the selected page leaves', function (): void {
    $event = Event::factory()->create([
        'title' => 'Immutable Fact Schedule',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $publicOccurrence = $event->occurrences()->firstOrFail();
    $session = app(CreateEventSessionAction::class)->handle($publicOccurrence, [
        'title' => 'Fact Session',
        'slug' => 'fact-session',
        'starts_at' => now()->addDays(2)->addHour(),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Hidden Draft Occurrence',
        'slug' => 'hidden-draft-occurrence',
        'starts_at' => now()->addDays(3),
        'status' => 'draft',
        'visibility' => 'private',
    ]);
    Event::factory()->create([
        'title' => 'Private Parent Event',
        'status' => 'approved',
        'visibility' => 'private',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);

    $factSet = app(EventScheduleReads::class)->scheduleFactsForEventIds([(string) $event->getKey()]);
    $eventFacts = collect($factSet->leaves)
        ->where('eventId', (string) $event->getKey())
        ->values();
    $page = app(PublicScheduleDiscoveryService::class)->search(
        query: 'Immutable Fact Schedule',
        filters: ['time_scope' => 'all'],
        perPage: 1,
    );
    $leaf = $page->items()[0];

    expect($eventFacts)->toHaveCount(1)
        ->and($eventFacts->first())->toBeInstanceOf(EventScheduleFact::class)
        ->and(new ReflectionClass(EventScheduleFact::class)->isReadOnly())->toBeTrue()
        ->and($eventFacts->first()->sessionIds)->toBe([(string) $session->getKey()])
        ->and($page->total())->toBe(1)
        ->and($leaf)->toBeInstanceOf(PublicScheduleLeaf::class)
        ->and($leaf->event()->getKey())->toBe($event->getKey())
        ->and($leaf->occurrence()->getKey())->toBe($publicOccurrence->getKey());
});

it('renders schedule locations whose venue is the package model', function (): void {
    $venue = Venue::factory()->create([
        'name' => 'Package Venue Card',
        'status' => 'verified',
    ]);
    $venue->primaryAddress()?->update([
        'city' => 'Package Venue City',
        'state' => 'Package Venue State',
    ]);
    $event = Event::factory()->create([
        'title' => 'Package Venue Programme',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'delivery_mode' => EventFormat::InPerson->value,
        'institution_id' => null,
        'default_venue_id' => null,
    ]);
    $event->syncLocation($venue->getKey());

    $this->get(route('events.index', ['search' => 'Package Venue Programme']))
        ->assertOk()
        ->assertSee('Package Venue Programme')
        ->assertSee('Package Venue Card')
        ->assertSee('Package Venue City');
});

it('renders scoped occurrence and session pages while preserving the programme hub', function (): void {
    $event = Event::factory()->create([
        'title' => 'Programme Hub',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $occurrence = $event->occurrences()->firstOrFail();
    $occurrence->update([
        'title' => 'Programme Day One',
        'slug' => 'day-one',
    ]);

    // A second date makes the event URL a real programme hub, distinct from
    // the date page; a single-date event renders the date page at both URLs.
    app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Programme Day Two',
        'slug' => 'day-two',
        'starts_at' => now()->addDays(3),
        'ends_at' => now()->addDays(3)->addHours(2),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    $session = app(CreateEventSessionAction::class)->handle($occurrence, [
        'title' => 'Tafsir Al-Kahfi',
        'slug' => 'tafsir-al-kahfi',
        'starts_at' => now()->addDays(2)->addHour(),
        'ends_at' => now()->addDays(2)->addHours(2),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    $this->get(route('events.occurrence', [
        'event' => $event,
        'occurrenceSlug' => 'day-one',
    ]))
        ->assertOk()
        ->assertSee('Programme Day One')
        ->assertSee('Tafsir Al-Kahfi')
        ->assertSee('Program penuh')
        ->assertSee('Semua tarikh dan sesi');

    $this->get(route('events.session', [
        'event' => $event,
        'occurrenceSlug' => 'day-one',
        'sessionSlug' => 'tafsir-al-kahfi',
    ]))
        ->assertOk()
        ->assertSee('Tafsir Al-Kahfi')
        ->assertSee('Programme Day One')
        ->assertSee('Lihat tarikh')
        ->assertSee('Buka halaman majlis');

    $this->get(route('events.show', $event))
        ->assertOk()
        ->assertSee('Programme Day One')
        ->assertSee($session->title);
});

it('renders occurrence and session pages when the location points at a venue', function (): void {
    $venue = Venue::factory()->create([
        'name' => 'Venue With Address',
        'status' => 'verified',
    ]);
    $venue->primaryAddress()?->update([
        'city' => 'Location Venue City',
        'state' => 'Location Venue State',
    ]);
    $event = Event::factory()->create([
        'title' => 'Venue Location Programme',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'institution_id' => null,
        'default_venue_id' => null,
    ]);
    $event->syncLocation($venue->getKey());
    $occurrence = $event->occurrences()->firstOrFail();
    $occurrence->update([
        'slug' => 'venue-location-day',
    ]);
    $session = app(CreateEventSessionAction::class)->handle($occurrence, [
        'title' => 'Venue Location Session',
        'slug' => 'venue-location-session',
        'starts_at' => now()->addDays(2)->addHour(),
        'ends_at' => now()->addDays(2)->addHours(2),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    $this->get(route('events.occurrence', [
        'event' => $event,
        'occurrenceSlug' => 'venue-location-day',
    ]))
        ->assertOk()
        ->assertSee('Venue With Address')
        ->assertSee('Location Venue City');

    $this->get(route('events.session', [
        'event' => $event,
        'occurrenceSlug' => 'venue-location-day',
        'sessionSlug' => $session->slug,
    ]))
        ->assertOk()
        ->assertSee('Venue With Address')
        ->assertSee('Location Venue City');
});

it('renders occurrence and session pages from their own scoped location venues', function (): void {
    $occurrenceVenue = Venue::factory()->create(['name' => 'Dewan Occurrence Own']);
    $occurrenceVenue->primaryAddress()?->update([
        'city' => 'Occurrence Own City',
        'state' => 'Occurrence Own State',
    ]);
    $sessionVenue = Venue::factory()->create(['name' => 'Dewan Session Own']);
    $sessionVenue->primaryAddress()?->update([
        'city' => 'Session Own City',
        'state' => 'Session Own State',
    ]);

    $event = Event::factory()->create([
        'title' => 'Scoped Venue Programme',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'institution_id' => null,
        'default_venue_id' => null,
    ]);
    $occurrence = $event->occurrences()->firstOrFail();
    $occurrence->update(['slug' => 'scoped-venue-day']);

    EventLocation::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'event_session_id' => null,
        'location_role' => 'primary',
        'venue_id' => $occurrenceVenue->getKey(),
        'visibility' => 'public',
        'status' => 'active',
        'sort_order' => 0,
    ]);

    $session = app(CreateEventSessionAction::class)->handle($occurrence, [
        'title' => 'Scoped Venue Session',
        'slug' => 'scoped-venue-session',
        'starts_at' => now()->addDays(2)->addHour(),
        'ends_at' => now()->addDays(2)->addHours(2),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    EventLocation::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'event_session_id' => $session->getKey(),
        'location_role' => 'primary',
        'venue_id' => $sessionVenue->getKey(),
        'visibility' => 'public',
        'status' => 'active',
        'sort_order' => 0,
    ]);

    // Scoped location names use package venue identity; primary addresses
    // resolve through the Places scalar catalog, never an ORM transport port.
    $this->get(route('events.occurrence', [
        'event' => $event,
        'occurrenceSlug' => 'scoped-venue-day',
    ]))
        ->assertOk()
        ->assertSee('Dewan Occurrence Own')
        ->assertSee('Occurrence Own City');

    $this->get(route('events.session', [
        'event' => $event,
        'occurrenceSlug' => 'scoped-venue-day',
        'sessionSlug' => 'scoped-venue-session',
    ]))
        ->assertOk()
        ->assertSee('Dewan Session Own')
        ->assertSee('Session Own City');
});

it('does not expose private child schedules or allow cross-parent slug traversal', function (): void {
    $event = Event::factory()->create([
        'title' => 'Public Programme',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        // Pin physical so the event carries an institution address and stays
        // inside the default country scope; online events have no location
        // signal and fall outside it.
        'delivery_mode' => EventFormat::InPerson->value,
    ]);
    $occurrence = $event->occurrences()->firstOrFail();
    $occurrence->update([
        'title' => 'Public Occurrence',
        'slug' => 'public-occurrence',
    ]);
    $session = app(CreateEventSessionAction::class)->handle($occurrence, [
        'title' => 'Private Session',
        'slug' => 'private-session',
        'starts_at' => now()->addDays(2)->addHour(),
        'ends_at' => now()->addDays(2)->addHours(2),
        'status' => 'draft',
        'visibility' => 'public',
    ]);

    $this->get(route('events.index', ['search' => 'Public Programme']))
        ->assertOk()
        ->assertDontSee(route('events.session', [
            'event' => $event,
            'occurrenceSlug' => 'public-occurrence',
            'sessionSlug' => 'private-session',
        ]), false)
        ->assertSee($occurrence->title);

    $otherEvent = Event::factory()->create([
        'title' => 'Other Programme',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);

    $this->get(route('events.occurrence', [
        'event' => $otherEvent,
        'occurrenceSlug' => 'public-occurrence',
    ]))->assertNotFound();
});

it('lists scoped schedule leaves on institution, reference and speaker pages', function (): void {
    $this->travelTo(now()->startOfDay());
    $institution = Institution::factory()->create(['status' => 'verified']);
    $reference = Reference::factory()->create(['status' => 'verified']);
    $speaker = Person::factory()->create(['status' => 'verified']);
    $otherSpeaker = Person::factory()->create(['status' => 'verified']);
    $event = Event::factory()->create([
        'title' => 'Scoped Parent Programme',
        'institution_id' => $institution->getKey(),
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $occurrence = $event->occurrences()->firstOrFail();
    $occurrence->update(['title' => 'Parent Occurrence', 'slug' => 'scoped-profile-day']);
    $first = app(CreateEventSessionAction::class)->handle($occurrence, [
        'title' => 'Matching Profile Session',
        'slug' => 'matching-profile-session',
        'starts_at' => now()->addDays(2)->addHour(),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    $second = app(CreateEventSessionAction::class)->handle($occurrence, [
        'title' => 'Different Profile Session',
        'slug' => 'different-profile-session',
        'starts_at' => now()->addDays(3),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    foreach ([[$first, $speaker], [$second, $otherSpeaker]] as [$session, $person]) {
        EventKeyPerson::query()->create([
            'event_id' => $event->getKey(),
            'event_occurrence_id' => $occurrence->getKey(),
            'event_session_id' => $session->getKey(),
            'involveable_type' => $person->getMorphClass(),
            'involveable_id' => $person->getKey(),
            'role_code' => 'speaker',
            'status' => 'active',
            'visibility' => 'public',
        ]);
    }
    EventReference::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'event_session_id' => $first->getKey(),
        'referenceable_type' => $reference->getMorphClass(),
        'referenceable_id' => $reference->getKey(),
        'reference_type' => 'book',
        'title' => $reference->title,
        'visibility' => 'public',
    ]);

    $this->get(route('institutions.show', $institution))->assertOk()
        ->assertSee('Parent Occurrence')
        ->assertSee('Matching Profile Session')
        ->assertSee('Different Profile Session');
    $this->get(route('references.show', $reference))->assertOk()
        ->assertSee('Parent Occurrence')
        ->assertSee('Matching Profile Session')
        ->assertDontSee('Different Profile Session');
    $this->get(route('persons.show', $speaker))->assertOk()
        ->assertSee('Parent Occurrence')
        ->assertSee('Matching Profile Session')
        ->assertDontSee('Different Profile Session');

    $component = Livewire::withCookie('user_timezone', 'UTC')
        ->test(Show::class, ['institution' => $institution]);
    expect($component->instance()->getUpcomingTotalProperty())->toBe(1);
    $component->set('customStartDate', now()->addDays(2)->toDateString())
        ->set('customEndDate', now()->addDays(2)->toDateString())
        ->call('applyCustomDateRange')
        ->assertSee('Parent Occurrence')
        ->assertSee('Matching Profile Session')
        ->assertSee('Different Profile Session');
    expect($component->instance()->getUpcomingTotalProperty())->toBe(1);
});

it('renders localized inherited prayer timing and keeps session-specific labels scoped', function (): void {
    $previousLocale = app()->getLocale();
    app()->setLocale('en');

    try {
        $institution = Institution::factory()->create(['status' => 'verified']);
        $event = Event::factory()->create([
            'title' => 'Prayer Timing Programme',
            'institution_id' => $institution->getKey(),
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDays(2),
            'timing_mode' => TimingMode::PrayerRelative,
            'prayer_reference' => PrayerReference::Isha,
            'prayer_offset' => PrayerOffset::After60,
            'prayer_display_text' => 'Selepas Tarawih',
        ]);
        $occurrence = $event->occurrences()->firstOrFail();
        $sessionOne = app(CreateEventSessionAction::class)->handle($occurrence, [
            'title' => 'Session Specific Prayer',
            'slug' => 'session-specific-prayer',
            'starts_at' => now()->addDays(2)->addHour(),
            'status' => 'published',
            'visibility' => 'public',
        ]);
        $sessionTwo = app(CreateEventSessionAction::class)->handle($occurrence, [
            'title' => 'Session Inherited Prayer',
            'slug' => 'session-inherited-prayer',
            'starts_at' => now()->addDays(2)->addHours(2),
            'status' => 'published',
            'visibility' => 'public',
        ]);
        $sessionOne->timeExpressions()->create([
            'event_id' => $event->getKey(),
            'event_occurrence_id' => $occurrence->getKey(),
            'time_mode' => 'prayer_relative',
            'anchor_type' => 'prayer',
            'display_label' => 'Waktu Sesi Khas',
        ]);

        $html = (string) $this->get(route('institutions.show', $institution))->assertOk()->getContent();
        preg_match('/<article[^>]*wire:key="upcoming-occurrence-'.preg_quote((string) $occurrence->getKey(), '/').'"[^>]*>.*?<\/article>/s', $html, $card);

        expect($card[0] ?? null)->not->toBeNull()
            ->toContain('Waktu Sesi Khas')
            ->toContain('After Tarawih')
            ->toContain('Session Specific Prayer')
            ->toContain('Session Inherited Prayer');
    } finally {
        app()->setLocale($previousLocale);
    }
});

it('rejects rehydrated search ids whose events are no longer publicly visible', function (): void {
    $private = Event::factory()->create([
        'title' => 'Stale Private Rehydration Programme',
        'status' => 'approved',
        'visibility' => 'private',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $unpublished = Event::factory()->create([
        'title' => 'Stale Unpublished Rehydration Programme',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
    ]);
    $unpublished->updateQuietly(['published_at' => null]);
    $public = Event::factory()->create([
        'title' => 'Current Public Rehydration Programme',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(3),
    ]);

    $factSet = app(EventScheduleReads::class)->scheduleFactsForEventIds([
        (string) $private->getKey(),
        (string) $unpublished->getKey(),
        (string) $public->getKey(),
    ]);

    expect($factSet->eventIds)->toBe([(string) $public->getKey()])
        ->and(collect($factSet->leaves)->pluck('eventId')->unique()->values()->all())
        ->toBe([(string) $public->getKey()]);
});

it('uses PostgreSQL for public schedule discovery without accepting remote candidate ids', function (): void {
    Event::factory()->create([
        'title' => 'Stale Fallback Private Programme',
        'status' => 'approved',
        'visibility' => 'private',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $this->mock(EventSearchReader::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('searchIds');
        $mock->shouldNotReceive('searchNearbyIds');
    });

    $service = app(PublicScheduleDiscoveryService::class);

    $fallback = $service->search(
        query: 'Stale Fallback Private Programme',
        filters: ['time_scope' => 'all'],
    );

    expect($fallback->total())->toBe(0);

    $nearby = $service->search(
        query: 'Stale Fallback Private Programme',
        filters: ['time_scope' => 'all'],
        latitude: 3.139,
        longitude: 101.6869,
        radiusKm: 15,
    );

    expect($nearby->total())->toBe(0);
});

it('drops current non-public ids at final schedule hydration', function (): void {
    $public = Event::factory()->create([
        'title' => 'Current Public Hydration Programme',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $private = Event::factory()->create([
        'title' => 'Private Hydration Programme',
        'status' => 'approved',
        'visibility' => 'private',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $unpublished = Event::factory()->create([
        'title' => 'Unpublished Hydration Programme',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
    ]);
    $unpublished->updateQuietly(['published_at' => null]);

    $hydrated = app(PostgresEventDiscovery::class)->hydrateScheduleEvents([
        (string) $private->getKey(),
        (string) $unpublished->getKey(),
        (string) $public->getKey(),
    ]);

    expect($hydrated->pluck('id')->all())->toBe([(string) $public->getKey()]);
});

it('revalidates public state between fact selection and final hydration', function (): void {
    $event = Event::factory()->create([
        'title' => 'Hydration Race Programme',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $readers = app(EventScheduleReads::class);
    $selection = $readers->paginatePublicScheduleOccurrences('Hydration Race Programme', ['time_scope' => 'all'], 1, 12);
    $eventIds = array_column($selection['rows'], 'event_id');

    expect($eventIds)->toContain((string) $event->getKey());

    $event->updateQuietly(['visibility' => 'private']);

    expect(app(PostgresEventDiscovery::class)->hydrateScheduleEvents($eventIds))->toBeEmpty();
});

it('revalidates only selected occurrences during page hydration without dropping the general parent scope', function (): void {
    $event = Event::factory()->create([
        'title' => 'Selected Occurrence Hydration',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $selected = $event->occurrences()->firstOrFail();
    $other = app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Other Public Occurrence',
        'slug' => 'other-public-occurrence',
        'starts_at' => now()->addDays(3),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    $eventIds = [(string) $event->getKey()];
    $selectedIds = [(string) $selected->getKey()];
    $discovery = app(PostgresEventDiscovery::class);

    DB::enableQueryLog();

    try {
        DB::flushQueryLog();
        $hydrated = $discovery->hydrateScheduleEvents($eventIds, occurrenceIds: $selectedIds);
        $parentQuery = collect(DB::getQueryLog())->first(static fn (array $query): bool => str_starts_with($query['query'], 'select * from "events"') && str_contains($query['query'], 'exists (select * from "event_occurrences"'));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($hydrated->pluck('id')->all())->toBe($eventIds)
        ->and($hydrated->first()->occurrences->pluck('id')->all())->toBe($selectedIds)
        ->and($parentQuery)->not->toBeNull()
        ->and($parentQuery['query'])->toContain('"event_occurrences"."id" in (')
        ->and($parentQuery['bindings'])->toContain($selectedIds[0]);

    $selected->updateQuietly(['visibility' => 'private']);

    expect($discovery->hydrateScheduleEvents($eventIds, occurrenceIds: $selectedIds))->toBeEmpty()
        ->and($discovery->hydrateScheduleEvents($eventIds)->first()->occurrences->pluck('id')->all())->toBe([(string) $other->getKey()]);
});

it('paginates fuzzy occurrences in PostgreSQL after applying temporal and visibility filters', function (): void {
    $early = Event::factory()->create([
        'title' => 'Melawati',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
    ]);
    $late = Event::factory()->create([
        'title' => 'Melawati',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    Event::factory()->create([
        'title' => 'Melawati',
        'status' => 'approved',
        'visibility' => 'private',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addHours(2),
    ]);
    Event::factory()->create([
        'title' => 'Melawati',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDays(3),
        'starts_at' => now()->subDays(2),
        'ends_at' => now()->subDay(),
    ]);

    $this->mock(EventSearchReader::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('searchIds');
    });

    $reader = app(EventScheduleReads::class);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $first = $reader->paginatePublicScheduleOccurrences('Melawti', ['time_scope' => 'upcoming'], 1, 1);
        $fuzzyQueries = collect(DB::getQueryLog())->pluck('query')
            ->filter(static fn (string $sql): bool => str_contains($sql, 'strict_word_similarity') && str_contains($sql, 'from "event_occurrences" as "occ"'));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($fuzzyQueries)->toHaveCount(1)
        ->and($fuzzyQueries->first())->toContain('with matching as materialized')
        ->and($fuzzyQueries->first())->toContain('count(*) as matching_total');

    $second = $reader->paginatePublicScheduleOccurrences('Melawti', ['time_scope' => 'upcoming'], 2, 1);
    $empty = $reader->paginatePublicScheduleOccurrences('Melawti', ['time_scope' => 'upcoming'], 3, 1);

    expect($first['total'])->toBe(2)
        ->and(array_column($first['rows'], 'event_id'))->toBe([(string) $early->getKey()])
        ->and(array_column($second['rows'], 'event_id'))->toBe([(string) $late->getKey()])
        ->and($empty['total'])->toBe(2)
        ->and($empty['rows'])->toBeEmpty();

    request()->query->set('page', 2);
    $page = app(PublicScheduleDiscoveryService::class)->search('Melawti', ['time_scope' => 'upcoming'], 1);

    expect($page->total())->toBe(2)
        ->and($page->currentPage())->toBe(2)
        ->and($page->items()[0]->eventId())->toBe((string) $late->getKey());
});

it('denies occurrence and session Livewire actions when the selected public schedule becomes private', function (): void {
    $event = Event::factory()->create([
        'title' => 'Schedule Visibility Revocation',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $occurrence = $event->occurrences()->firstOrFail();
    $occurrence->update(['slug' => 'revoked-date']);
    $session = app(CreateEventSessionAction::class)->handle($occurrence, [
        'title' => 'Revoked Session',
        'slug' => 'revoked-session',
        'starts_at' => now()->addDays(2)->addHour(),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    $datePage = Livewire::test(Occurrence::class, [
        'event' => $event,
        'occurrenceSlug' => 'revoked-date',
    ])->assertStatus(200);
    $sessionPage = Livewire::test(Session::class, [
        'event' => $event,
        'occurrenceSlug' => 'revoked-date',
        'sessionSlug' => 'revoked-session',
    ])->assertStatus(200);

    $session->updateQuietly(['visibility' => 'private']);
    $sessionPage->call('toggleGoing')->assertStatus(404);

    $occurrence->updateQuietly(['visibility' => 'private']);
    $datePage->call('toggleGoing')->assertStatus(404);
});

it('uses public occurrences for public end instants and institution counts', function (): void {
    $institution = Institution::factory()->create();
    $public = Event::factory()->create([
        'institution_id' => $institution->getKey(),
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    EventOccurrence::factory()->create([
        'event_id' => $public->getKey(),
        'starts_at' => now()->subDays(2),
        'ends_at' => now()->subDay(),
        'status' => 'draft',
        'visibility' => 'private',
    ]);
    $hidden = Event::factory()->create([
        'institution_id' => $institution->getKey(),
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
    ]);
    $hidden->occurrences()->update(['visibility' => 'private']);
    $queries = app(EventHomepageAndCollectionQueries::class);

    expect(Event::query()->whereKey([$public->getKey(), $hidden->getKey()])->where(PrimaryOccurrenceSql::forEndInstant(publicOnly: true), '>=', now())->pluck('id')->all())->toBe([$public->getKey()])
        ->and($queries->institutionEventStats([(string) $institution->getKey()])[(string) $institution->getKey()]['public'])->toBe(1);
});

it('orders direct public occurrence pages by popularity before applying the page limit', function (): void {
    $earlier = Event::factory()->create([
        'title' => 'Earlier Direct Popularity Fixture',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $saved = Event::factory()->create([
        'title' => 'Later Direct Popularity Fixture',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(3),
    ]);
    app(ManageInteractionsAction::class)->bookmark(User::factory()->create(), $saved);

    $reader = app(EventScheduleReads::class);
    $first = $reader->paginatePublicScheduleOccurrences('Direct Popularity Fixture', [], 1, 1, 'popular');
    $second = $reader->paginatePublicScheduleOccurrences('Direct Popularity Fixture', [], 2, 1, 'popular');
    $chronological = $reader->paginatePublicScheduleOccurrences('Direct Popularity Fixture', [], 1, 1, 'time');

    expect($first['total'])->toBe(2)
        ->and(array_column($first['rows'], 'event_id'))->toBe([(string) $saved->getKey()])
        ->and(array_column($second['rows'], 'event_id'))->toBe([(string) $earlier->getKey()])
        ->and(array_column($chronological['rows'], 'event_id'))->toBe([(string) $earlier->getKey()]);
});

it('characterizes effective-end boundaries, viewer dates and overnight ordering at a fixed clock', function (): void {
    $this->travelTo(Carbon::parse('2026-12-08 16:00:00', 'UTC'));
    request()->headers->set('X-Timezone', 'Asia/Kuala_Lumpur');

    try {
        $ids = [];

        foreach ([
            ['Earlier', '2026-12-08 13:00:00', '2026-12-08 14:00:00'],
            ['Past', '2026-12-08 15:00:00', '2026-12-08 15:15:00'],
            ['Boundary', '2026-12-08 15:30:00', '2026-12-08 16:00:00'],
            ['No end', '2026-12-08 16:30:00', null],
            ['Noon', '2026-12-09 04:00:00', '2026-12-09 05:00:00'],
        ] as [$title, $startsAt, $endsAt]) {
            $event = Event::factory()->create([
                'title' => 'Temporal Contract '.$title,
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now()->subDay(),
                'starts_at' => Carbon::parse($startsAt, 'UTC'),
                'ends_at' => $endsAt === null ? null : Carbon::parse($endsAt, 'UTC'),
                'timing_mode' => TimingMode::Absolute->value,
                'delivery_mode' => EventFormat::Online->value,
            ]);

            $ids[] = (string) $event->getKey();
        }

        $reader = app(EventScheduleReads::class);
        $read = static fn (array $filters, string $sort = 'time'): array => array_column(
            $reader->paginatePublicScheduleOccurrences(null, ['matching_event_id' => $ids, ...$filters], 1, 12, $sort)['rows'],
            'event_id',
        );

        expect($read(['time_scope' => 'all']))->toBe($ids)
            ->and($read(['time_scope' => 'past']))->toBe([$ids[1], $ids[0]])
            ->and($read(['time_scope' => 'upcoming']))->toBe([$ids[2], $ids[3], $ids[4]])
            ->and($read(['time_scope' => 'all'], 'relevance'))->toBe($ids)
            ->and($read(['time_scope' => 'all', 'has_end_time' => false]))->toBe([$ids[3]])
            ->and($read(['time_scope' => 'all', 'starts_on_local_date' => '2026-12-09']))->toBe([$ids[3], $ids[4]])
            ->and($read(['time_scope' => 'all', 'starts_after' => '2026-12-09']))->toBe([$ids[2], $ids[3], $ids[4]])
            ->and($read(['time_scope' => 'all', 'starts_before' => '2026-12-08']))->toBe([$ids[0], $ids[1], $ids[2]])
            ->and($read([
                'time_scope' => 'all',
                'timing_mode' => TimingMode::Absolute->value,
                'starts_time_from' => '23:00',
                'starts_time_until' => '01:00',
            ]))->toBe([$ids[1], $ids[2], $ids[3]]);

        request()->headers->set('X-Timezone', 'UTC');

        expect($read(['time_scope' => 'all', 'starts_on_local_date' => '2026-12-08']))->toBe([$ids[0], $ids[1], $ids[2], $ids[3]])
            ->and($read(['time_scope' => 'upcoming']))->toBe([$ids[2], $ids[3], $ids[4]]);
    } finally {
        request()->headers->remove('X-Timezone');
        $this->travelBack();
    }
});

it('ranks direct title matches before related occurrence matches and chronological ties', function (): void {
    $earlier = Event::factory()->create([
        'title' => 'Earlier Related Search Fixture',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $earlier->occurrences()->firstOrFail()->update(['title' => 'Other Occurrence Title']);
    app(CreateEventSessionAction::class)->handle($earlier->occurrences()->firstOrFail(), [
        'title' => 'Unique Relevance Phrase',
        'slug' => 'unique-relevance-phrase',
        'starts_at' => now()->addDays(2)->addHour(),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    $later = Event::factory()->create([
        'title' => 'Unique Relevance Phrase',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(3),
    ]);

    $reader = app(EventScheduleReads::class);
    $ranked = $reader->paginatePublicScheduleOccurrences('Unique Relevance Phrase', [], 1, 1, 'relevance');
    $chronological = $reader->paginatePublicScheduleOccurrences('Unique Relevance Phrase', [], 1, 1, 'time');

    expect($ranked['total'])->toBe(2)
        ->and(array_column($ranked['rows'], 'event_id'))->toBe([(string) $later->getKey()])
        ->and(array_column($chronological['rows'], 'event_id'))->toBe([(string) $earlier->getKey()]);
});

it('records bounded performance metrics without exposing public search terms', function (): void {
    config()->set('discovery.performance_logging', true);

    Event::factory()->create([
        'title' => 'Private Search Term Fixture',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
    ]);

    Log::spy();

    $result = app(PublicScheduleDiscoveryService::class)->search('Private Search Term Fixture', ['time_scope' => 'all']);

    expect($result->total())->toBe(1);

    Log::shouldHaveReceived('info')->with('Discovery schedule performance', Mockery::on(static fn (array $context): bool => array_keys($context) === ['surface', 'engine', 'selection_ms', 'hydration_ms', 'selected_count', 'hydrated_count', 'zero_results']
            && $context['surface'] === 'majlis'
            && $context['engine'] === 'postgresql'
            && $context['selection_ms'] >= 0
            && $context['hydration_ms'] >= 0
            && $context['selected_count'] === 1
            && $context['hydrated_count'] === 1
            && $context['zero_results'] === false))->once();
});

it('does not let an exact parent match outside the occurrence window suppress eligible fuzzy matches', function (): void {
    Event::factory()->create([
        'title' => 'Melawti',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDays(3),
        'starts_at' => now()->subDays(2),
        'ends_at' => now()->subDay(),
    ]);

    $upcoming = Event::factory()->create([
        'title' => 'Melawati',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
    ]);

    $result = app(EventScheduleReads::class)->paginatePublicScheduleOccurrences('Melawti', ['time_scope' => 'upcoming'], 1, 12);

    expect($result['total'])->toBe(1)
        ->and(array_column($result['rows'], 'event_id'))->toBe([(string) $upcoming->getKey()]);
});

it('matches public occurrence and session titles without selecting private or draft child text', function (): void {
    $attributes = [
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHours(3),
        'delivery_mode' => EventFormat::InPerson->value,
    ];
    $occurrenceMatch = Event::factory()->create([...$attributes, 'title' => 'Occurrence parent']);
    $occurrenceMatch->occurrences()->firstOrFail()->update(['title' => 'Nivlarek public date']);
    $sessionMatch = Event::factory()->create([...$attributes, 'title' => 'Session parent']);
    $privateSession = Event::factory()->create([...$attributes, 'title' => 'Private session parent']);
    $draftSession = Event::factory()->create([...$attributes, 'title' => 'Draft session parent']);
    $privateDate = Event::factory()->create([...$attributes, 'title' => 'Private date parent']);

    app(CreateEventOccurrenceAction::class)->handle($privateDate, [
        'title' => 'Nivlarek hidden date',
        'slug' => 'nivlarek-hidden-date',
        'starts_at' => now()->addDays(3),
        'ends_at' => now()->addDays(3)->addHours(3),
        'status' => 'published',
        'visibility' => 'private',
    ]);

    foreach ([
        [$occurrenceMatch, 'published', 'public'],
        [$sessionMatch, 'published', 'public'],
        [$privateSession, 'published', 'private'],
        [$draftSession, 'draft', 'public'],
    ] as [$event, $status, $visibility]) {
        app(CreateEventSessionAction::class)->handle($event->occurrences()->firstOrFail(), [
            'title' => 'Nivlarek session',
            'slug' => 'nivlarek-session',
            'starts_at' => now()->addDays(2)->addHour(),
            'ends_at' => now()->addDays(2)->addHours(2),
            'status' => $status,
            'visibility' => $visibility,
        ]);
    }

    $reader = app(EventScheduleReads::class);
    $first = $reader->paginatePublicScheduleOccurrences('Nivlarek', [], 1, 1, 'time');
    $second = $reader->paginatePublicScheduleOccurrences('Nivlarek', [], 2, 1, 'time');

    expect($first['total'])->toBe(2)
        ->and($second['total'])->toBe(2)
        ->and([...array_column($first['rows'], 'event_id'), ...array_column($second['rows'], 'event_id')])
        ->toEqualCanonicalizing([(string) $occurrenceMatch->getKey(), (string) $sessionMatch->getKey()]);
});

it('paginates overlapping parent occurrence and session matches without sorting duplicate parents', function (): void {
    $event = Event::factory()->create([
        'title' => 'Overlap Candidate',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);

    $first = $event->occurrences()->firstOrFail();
    $first->update(['title' => 'Overlap Candidate First']);
    $second = app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Overlap Candidate Second',
        'slug' => 'overlap-candidate-second',
        'starts_at' => now()->addDays(3),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    app(CreateEventSessionAction::class)->handle($second, [
        'title' => 'Overlap Candidate Session',
        'slug' => 'overlap-candidate-session',
        'starts_at' => now()->addDays(3)->addMinutes(15),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    DB::enableQueryLog();

    try {
        $page = app(EventScheduleReads::class)->paginatePublicScheduleOccurrences(
            'Overlap Candidate', ['time_scope' => 'all'], 1, 1,
        );
        $next = app(EventScheduleReads::class)->paginatePublicScheduleOccurrences(
            'Overlap Candidate', ['time_scope' => 'all'], 2, 1,
        );
        $queries = collect(DB::getQueryLog())->pluck('query')
            ->filter(fn (string $sql): bool => str_contains($sql, '"occ"."event_id"') || str_contains($sql, '"occ"."id"'))
            ->implode("\n");
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($page['total'])->toBe(2)
        ->and($next['total'])->toBe(2)
        ->and($page['rows'][0]['occurrence_id'])->toBe((string) $first->getKey())
        ->and($next['rows'][0]['occurrence_id'])->toBe((string) $second->getKey())
        ->and($queries)->toContain('from "event_occurrences" as "occ"')
        ->and(substr_count($queries, 'count(*) over () as matching_total'))->toBe(2)
        ->and($queries)->not->toContain('count(*) as "aggregate"')
        ->not->toContain('select distinct "events"."id"');
});

it('shares the exact total and earliest expiry across unfiltered schedule pages without a second selection scan', function (): void {
    $this->freezeTime();

    $first = Event::factory()->create([
        'title' => 'Long upcoming occurrence',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDays(4),
    ]);
    $second = Event::factory()->create([
        'title' => 'Earlier expiry outside first page',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(3),
    ]);
    $filters = ['time_scope' => 'upcoming', 'matching_event_id' => [(string) $first->getKey(), (string) $second->getKey()]];
    $reader = app(EventScheduleReads::class);

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $page = $reader->paginatePublicScheduleOccurrences(null, $filters, 1, 1);
        $next = $reader->paginatePublicScheduleOccurrences(null, $filters, 2, 1);
        $empty = $reader->paginatePublicScheduleOccurrences(null, $filters, 3, 1);
        $queries = collect(DB::getQueryLog())->pluck('query')
            ->filter(static fn (string $sql): bool => str_contains($sql, 'from "event_occurrences" as "occ"'))
            ->implode("\n");
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($page['total'])->toBe(2)
        ->and($next['total'])->toBe(2)
        ->and($page['valid_until'])->toBe(now()->addDays(3)->timestamp)
        ->and($next['valid_until'])->toBe(now()->addDays(3)->timestamp)
        ->and(array_column($page['rows'], 'event_id'))->toBe([(string) $first->getKey()])
        ->and(array_column($next['rows'], 'event_id'))->toBe([(string) $second->getKey()])
        ->and($empty['rows'])->toBeEmpty()
        ->and($empty['total'])->toBe(2)
        ->and($empty['valid_until'])->toBe(now()->addDays(3)->timestamp)
        ->and(substr_count($queries, 'with matching as materialized'))->toBe(3)
        ->and(substr_count($queries, 'count(*) as matching_total'))->toBe(3)
        ->and(substr_count($queries, 'min(floor(extract(epoch from end_at))::bigint) as valid_until'))->toBe(3)
        ->and($queries)->not->toContain('count(*) as "aggregate"');
});

it('keeps exact totals, tied ordering and null-end earliest expiry across schedule pages', function (): void {
    $this->freezeTime();

    $beta = Event::factory()->create([
        'title' => 'Tied Expiry Beta',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDays(3),
    ]);
    $alpha = Event::factory()->create([
        'title' => 'Tied Expiry Alpha',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => null,
    ]);
    $later = Event::factory()->create([
        'title' => 'Tied Expiry Later',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
    ]);
    $filters = ['time_scope' => 'upcoming', 'matching_event_id' => [(string) $beta->getKey(), (string) $alpha->getKey(), (string) $later->getKey()]];
    $reader = app(EventScheduleReads::class);

    $first = $reader->paginatePublicScheduleOccurrences(null, $filters, 1, 1);
    $second = $reader->paginatePublicScheduleOccurrences(null, $filters, 2, 1);
    $third = $reader->paginatePublicScheduleOccurrences(null, $filters, 3, 1);
    $empty = $reader->paginatePublicScheduleOccurrences(null, $filters, 4, 1);

    expect($first['total'])->toBe(3)
        ->and($second['total'])->toBe(3)
        ->and($third['total'])->toBe(3)
        ->and($empty['total'])->toBe(3)
        ->and($empty['rows'])->toBeEmpty()
        ->and($empty['valid_until'])->toBe(now()->addDay()->timestamp)
        ->and($first['valid_until'])->toBe(now()->addDay()->timestamp)
        ->and($second['valid_until'])->toBe(now()->addDay()->timestamp)
        ->and(array_column($first['rows'], 'event_id'))->toBe([(string) $alpha->getKey()])
        ->and(array_column($second['rows'], 'event_id'))->toBe([(string) $beta->getKey()])
        ->and(array_column($third['rows'], 'event_id'))->toBe([(string) $later->getKey()]);
});
