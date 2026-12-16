<?php

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Features\Catalog\Actions\CreateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\VenueSpace;
use AIArmada\References\Enums\ReferenceType;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\Prayer\Api\PrayerOffset;
use App\Features\Prayer\Api\PrayerReference;
use App\Features\References\Models\Reference;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

it('renders the homepage content and Livewire assets', function () {
    $response = $this->get('/');

    $response->assertSuccessful();
    $response->assertSee('Cari');
    $response->assertSee('Majlis');
    $response->assertSee('Ilmu');
    $response->assertSee(__('Hidup Lebih Bermakna.'));
    $response->assertSee('wire:snapshot', false);
    $response->assertSee('livewire.js', false);
    $response->assertDontSee('Majlis Berdekatan');
    $response->assertDontSee('grainy-gradients.vercel.app', false);
});

it('links the homepage saved and attending filters to the majlis listing', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/')
        ->assertOk()
        ->assertSee('data-going-filter', false)
        ->assertSee('data-saved-filter', false)
        ->assertSee('/majlis?going_only=1&amp;filters_panel=closed', false)
        ->assertSee('/majlis?saved_only=1&amp;filters_panel=closed', false);
});

it('hides the saved and attending link filters from homepage guests', function () {
    $this->get('/')
        ->assertOk()
        ->assertDontSee('data-going-filter', false)
        ->assertDontSee('data-saved-filter', false);
});

it('shows the register call to action on the homepage only to guests', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('Daftar Sekarang');

    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertOk()
        ->assertDontSee('Daftar Sekarang');
});

it('links every homepage interval to canonical event search parameters with evening prayer filters only for Malam Ini', function (): void {
    $this->travelTo(Carbon::parse('2026-04-16 10:00:00', 'UTC'));
    config(['app.default_user_timezone' => 'UTC']);
    $ranges = Livewire::test('pages.home')->instance()->eventDateLinks();
    $expected = [
        'today' => ['2026-04-16', '2026-04-16'],
        'tomorrow' => ['2026-04-17', '2026-04-17'],
        'this_week' => ['2026-04-13', '2026-04-19'],
        'weekend' => ['2026-04-18', '2026-04-19'],
        'this_month' => ['2026-04-01', '2026-04-30'],
        'next_week' => ['2026-04-20', '2026-04-26'],
        'next_month' => ['2026-05-01', '2026-05-31'],
        'malam_ini' => ['2026-04-16', '2026-04-16'],
    ];
    $response = $this->get('/')->assertOk();

    foreach ($expected as $key => [$start, $end]) {
        expect($ranges[$key]['starts_after'])->toBe($start)
            ->and($ranges[$key]['starts_before'])->toBe($end)
            ->and($ranges[$key]['time_scope'])->toBe('all');

        $response->assertSee(e(route('events.index', [...$ranges[$key], 'filters_panel' => 'closed'])), false);
    }

    expect($ranges['today'])->not->toHaveKey('prayer_time')
        ->and($ranges['malam_ini']['timing_mode'])->toBe(TimingMode::PrayerRelative->value)
        ->and($ranges['malam_ini']['prayer_time'])->toBe([
            EventPrayerTime::SelepasMaghrib->value,
            EventPrayerTime::SelepasIsyak->value,
        ]);
    $response->assertDontSee('components.event-filters', false)
        ->assertSee('maxlength="255"', false);
});

it('loads the stats component', function () {
    // Create some test data
    Event::factory()->count(5)->create(['status' => 'approved']);
    Person::factory()->count(3)->create();
    Institution::factory()->count(2)->create();
    Reference::factory()->count(4)->create();

    Livewire::withoutLazyLoading()->test('home.stats')
        ->assertSee('Majlis')
        ->assertSee('Penceramah')
        ->assertSee('Institusi')
        ->assertSee('Rujukan')
        ->assertDontSee('Ahli Komuniti')
        ->assertDontSee('Cakupan Lokasi');
});

it('renders the canonical homepage interval shortcuts', function () {
    $response = $this->get('/');

    $response->assertSuccessful()
        ->assertSee('Hari ini')
        ->assertSee('Esok')
        ->assertSee('Minggu ini')
        ->assertSee('Hujung minggu')
        ->assertSee('Bulan ini')
        ->assertSee('Minggu depan')
        ->assertSee('Bulan depan')
        ->assertSee('Dekat saya')
        ->assertSee('Malam Ini')
        ->assertDontSee('date=today', false)
        ->assertDontSee('date=friday', false)
        ->assertDontSee('date=this-week', false)
        ->assertDontSee('date=weekend', false);
});

it('shows featured homepage cards with a 16:9 placeholder and the date below it', function () {
    $this->freezeTime();

    Event::factory()->featured()->create([
        'title' => 'Majlis Pilihan Tanpa Poster',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(3),
    ]);

    $this->get(route('home'))
        ->assertSuccessful()
        ->assertSee('Pilihan Majlis Minggu Ini')
        ->assertSee('Majlis Pilihan Tanpa Poster')
        ->assertSeeInOrder([
            'data-cover-aspect="16:9"',
            'data-testid="event-card-date-badge"',
            'data-testid="event-card-approval-badge"',
        ], false);
});

it('builds homepage date shortcut ranges in the viewer timezone after local midnight', function () {
    config(['app.default_user_timezone' => 'UTC']);
    $this->travelTo(Carbon::parse('2026-04-16 18:00:00', 'UTC'));
    $viewer = User::factory()->create(['timezone' => 'Asia/Kuala_Lumpur']);

    $ranges = Livewire::actingAs($viewer)->test('pages.home')->instance()->eventDateLinks();

    expect($ranges['today'])->toBe([
        'starts_after' => '2026-04-17',
        'starts_before' => '2026-04-17',
        'time_scope' => 'all',
    ])->and($ranges['malam_ini'])->toBe([
        'starts_after' => '2026-04-17',
        'starts_before' => '2026-04-17',
        'time_scope' => 'all',
        'timing_mode' => TimingMode::PrayerRelative->value,
        'prayer_time' => [EventPrayerTime::SelepasMaghrib->value, EventPrayerTime::SelepasIsyak->value],
    ])->and($ranges['tomorrow'])->toBe([
        'starts_after' => '2026-04-18',
        'starts_before' => '2026-04-18',
        'time_scope' => 'all',
    ]);
});

it('renders the attached book title on featured homepage cards without parentheses', function () {
    $this->freezeTime();

    $bookReference = Reference::factory()->create([
        'title' => 'Riyadhus Solihin',
        'type' => ReferenceType::Book->value,
    ]);

    $featuredEvent = Event::factory()->featured()->create([
        'title' => 'Kuliah Kitab Pilihan',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDay(),
    ]);

    $featuredEvent->references()->attach($bookReference->id);

    $this->get(route('home'))
        ->assertSuccessful()
        ->assertSee('Kuliah Kitab Pilihan')
        ->assertSeeInOrder(['data-testid="event-card-kitab"', 'Riyadhus Solihin'], false)
        ->assertDontSee('(Riyadhus Solihin)');
});

it('lists every speaker name below the location on the featured homepage cards', function () {
    $institution = Institution::factory()->create(['name' => 'Masjid Ujian Penempatan']);

    OwnerContext::withOwner(null, function () use ($institution): void {
        $country = AddressCountry::query()->firstOrCreate(
            ['iso2' => 'MY'],
            ['name' => 'Malaysia', 'iso3' => 'MYS', 'region' => 'Asia', 'subregion' => 'South-Eastern Asia', 'phone_code' => '60'],
        );
        $address = Address::create([
            'country_id' => (string) $country->getKey(),
            'country_code' => 'MY',
            'line1' => 'No 1, Jalan Ujian',
            'city' => 'Shah Alam',
            'postcode' => '40000',
            'state' => 'Selangor',
        ]);
        $institution->attachAddress($address, 'primary', true);
    });

    $startsAt = now()->addDays(3)->setTime(9, 20);
    $event = Event::factory()->featured()->create([
        'title' => 'Kuliah Pelbagai Penceramah',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->setTime(11, 35),
        'timing_mode' => TimingMode::Absolute->value,
        'institution_id' => $institution->id,
        'delivery_mode' => EventFormat::InPerson->value,
    ]);

    $firstSpeaker = Person::factory()->create(['name' => 'Ahmad Albab']);
    $secondSpeaker = Person::factory()->create(['name' => 'Bilal Badr']);
    $thirdSpeaker = Person::factory()->create(['name' => 'Candra Kirana']);
    $fourthSpeaker = Person::factory()->create(['name' => 'Dawud Salam']);

    $event->persons()->attach($firstSpeaker->id, ['sort_order' => 0]);
    $event->persons()->attach($firstSpeaker->id, ['sort_order' => 1]);
    $event->persons()->attach($secondSpeaker->id, ['sort_order' => 2]);
    $event->persons()->attach($thirdSpeaker->id, ['sort_order' => 3]);
    $event->persons()->attach($fourthSpeaker->id, ['sort_order' => 4]);

    $expectedSpeakers = collect([$firstSpeaker, $secondSpeaker, $thirdSpeaker, $fourthSpeaker])
        ->map(fn (Person $speaker): string => $speaker->refresh()->formatted_name)
        ->join(', ');
    $expectedLocation = ['Masjid Ujian Penempatan', 'Shah Alam, Selangor'];
    $expectedRange = UserDateTimeFormatter::format($event->refresh()->starts_at, 'g:i A')
        .' — '
        .UserDateTimeFormatter::format($event->ends_at, 'g:i A');

    $branchInstitution = Institution::factory()->create(['name' => 'Surau Ujian Cawangan']);

    OwnerContext::withOwner(null, function () use ($branchInstitution): void {
        $country = AddressCountry::query()->firstOrCreate(
            ['iso2' => 'MY'],
            ['name' => 'Malaysia', 'iso3' => 'MYS', 'region' => 'Asia', 'subregion' => 'South-Eastern Asia', 'phone_code' => '60'],
        );
        $branchInstitution->attachAddress(Address::create([
            'country_id' => (string) $country->getKey(),
            'country_code' => 'MY',
            'postcode' => '21003',
            'state' => 'Perlis',
        ]), 'primary', true);
    });

    Event::factory()->featured()->create([
        'title' => 'Kuliah Negeri Pantai Timur',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(4),
        'institution_id' => $branchInstitution->id,
        'delivery_mode' => EventFormat::InPerson->value,
    ]);

    $this->get('/')
        ->assertSuccessful()
        ->assertSee('Kuliah Pelbagai Penceramah')
        ->assertSeeInOrder($expectedLocation)
        ->assertSee($expectedRange)
        ->assertSeeInOrder(['Surau Ujian Cawangan', 'Perlis'])
        ->assertDontSee('40000')
        ->assertDontSee('21003')
        ->assertDontSee('No 1, Jalan Ujian')
        ->assertSeeInOrder([...$expectedLocation, $expectedSpeakers])
        ->assertSee('Penceramah jemputan')
        ->assertSee('data-testid="homepage-featured-card-speaker-avatars"', false)
        ->assertSee('+1')
        ->assertSee('<div class="flex items-center gap-3">', false)
        ->assertSee('<span data-testid="homepage-featured-card-speakers" class="line-clamp-2">', false);
});

it('shows prayer labels and suppresses cross-day end times on featured homepage cards', function () {
    $prayerEvent = Event::factory()->featured()->create([
        'title' => 'Kuliah Petang Jumaat',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(3)->setTime(17, 30),
        'ends_at' => null,
        'timing_mode' => TimingMode::PrayerRelative->value,
        'prayer_reference' => PrayerReference::Asr->value,
        'prayer_offset' => PrayerOffset::Immediately->value,
    ]);

    EventTimeExpression::create([
        'event_id' => $prayerEvent->id,
        'time_mode' => 'prayer_relative',
        'anchor_type' => 'prayer',
        'anchor_code' => PrayerReference::Asr->value,
    ]);

    $multiDayStartsAt = now()->addDays(4)->setTime(9, 0);
    $multiDayEvent = Event::factory()->featured()->create([
        'title' => 'Daurah Tiga Hari',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => $multiDayStartsAt,
        'ends_at' => $multiDayStartsAt->copy()->addDays(2)->setTime(16, 0),
        'timing_mode' => TimingMode::Absolute->value,
    ]);

    $multiDayEvent->refresh();
    $multiDayStart = UserDateTimeFormatter::format($multiDayEvent->starts_at, 'g:i A');
    $multiDayEnd = UserDateTimeFormatter::format($multiDayEvent->ends_at, 'g:i A');

    $this->get('/')
        ->assertSuccessful()
        ->assertSeeInOrder(['Kuliah Petang Jumaat', 'Selepas Asar'])
        ->assertSee($multiDayStart)
        ->assertDontSee($multiDayStart.' — '.$multiDayEnd);
});

it('toggles saved events from the featured homepage cards', function () {
    $user = User::factory()->create();
    $event = Event::factory()->featured()->create([
        'title' => 'Kuliah Boleh Disimpan',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDays(3),
    ]);

    $component = Livewire::actingAs($user)
        ->test('pages.home')
        ->assertSee('data-save-icon="event"', false)
        ->assertSee('data-save-state="unsaved"', false);

    $component->call('toggleSave', $event->id);

    $this->assertDatabaseHas('engagement_bookmarks', [
        'bookmarker_type' => $user->getMorphClass(),
        'bookmarker_id' => $user->id,
        'bookmarkable_type' => $event->getMorphClass(),
        'bookmarkable_id' => $event->id,
        'status' => 'active',
    ]);

    $component->call('toggleSave', $event->id)
        ->assertSee('data-save-state="unsaved"', false);

    $this->assertDatabaseMissing('engagement_bookmarks', [
        'bookmarker_type' => $user->getMorphClass(),
        'bookmarker_id' => $user->id,
        'bookmarkable_type' => $event->getMorphClass(),
        'bookmarkable_id' => $event->id,
        'status' => 'active',
    ]);
});

it('redirects guests to login when saving from featured homepage cards', function () {
    $event = Event::factory()->featured()->create([
        'title' => 'Kuliah Tetamu Cuba Simpan',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDays(3),
    ]);

    Livewire::test('pages.home')
        ->call('toggleSave', (string) $event->id)
        ->assertRedirect();

    $this->assertDatabaseMissing('engagement_bookmarks', [
        'bookmarkable_type' => $event->getMorphClass(),
        'bookmarkable_id' => $event->id,
        'status' => 'active',
    ]);
});

it('links advanced homepage filtering to the canonical listing rather than mounting a second filter form', function (): void {
    $this->get('/')
        ->assertOk()
        ->assertSee('/majlis?filters_panel=open', false)
        ->assertDontSee('components.event-filters', false);
});

it('shows upcoming occurrence and session cards with their own links, times and locations', function (): void {
    $this->freezeTime();
    $event = Event::factory()->featured()->create([
        'title' => 'Homepage Programme Parent',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'delivery_mode' => EventFormat::InPerson->value,
        'timing_mode' => TimingMode::Absolute->value,
    ]);
    $occurrence = $event->occurrences()->firstOrFail();
    $occurrence->update(['title' => 'Homepage Day One', 'slug' => 'homepage-day-one']);
    $otherOccurrence = app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Homepage Day Two',
        'slug' => 'homepage-day-two',
        'starts_at' => now()->addDays(3),
        'ends_at' => now()->addDays(3)->addHours(3),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    $otherOccurrence->update(['is_featured' => true]);
    $session = app(CreateEventSessionAction::class)->handle($otherOccurrence, [
        'title' => 'Homepage Session One',
        'slug' => 'homepage-session-one',
        'starts_at' => now()->addDays(3)->addHour(),
        'ends_at' => now()->addDays(3)->addHours(2),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    $secondSession = app(CreateEventSessionAction::class)->handle($otherOccurrence, [
        'title' => 'Homepage Session Two',
        'slug' => 'homepage-session-two',
        'starts_at' => now()->addDays(3)->addHours(2),
        'ends_at' => now()->addDays(3)->addHours(3),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    $venue = Venue::factory()->create(['name' => 'Homepage Session Venue']);
    $privateVenue = Venue::factory()->create(['name' => 'Homepage Private Session Venue']);
    $inactiveVenue = Venue::factory()->create(['name' => 'Homepage Inactive Session Venue']);

    foreach ([[$privateVenue, 'private', 'active'], [$inactiveVenue, 'public', 'inactive']] as [$hiddenVenue, $visibility, $status]) {
        EventLocation::query()->create([
            'event_id' => $event->getKey(),
            'event_occurrence_id' => $otherOccurrence->getKey(),
            'event_session_id' => $secondSession->getKey(),
            'location_role' => 'primary',
            'venue_id' => $hiddenVenue->getKey(),
            'visibility' => $visibility,
            'status' => $status,
            'sort_order' => 0,
        ]);
    }
    EventLocation::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $otherOccurrence->getKey(),
        'event_session_id' => $session->getKey(),
        'location_role' => 'primary',
        'venue_id' => $venue->getKey(),
        'visibility' => 'public',
        'status' => 'active',
        'sort_order' => 0,
    ]);

    Livewire::test('pages.home')
        ->assertSee('Homepage Day One')
        ->assertSee('Homepage Day Two')
        ->assertSee('Homepage Session One')
        ->assertSee('Homepage Session Two')
        ->assertDontSee('Homepage Programme Parent')
        ->assertSee('Homepage Session Venue')
        ->assertDontSee('Homepage Private Session Venue')
        ->assertDontSee('Homepage Inactive Session Venue')
        ->assertSee(UserDateTimeFormatter::format($session->starts_at, 'g:i A'))
        ->assertSee(route('events.occurrence', ['event' => $event, 'occurrenceSlug' => 'homepage-day-one']), false)
        ->assertSee(route('events.session', ['event' => $event, 'occurrenceSlug' => 'homepage-day-two', 'sessionSlug' => 'homepage-session-one']), false)
        ->assertSee('home-featured-occurrence-'.$occurrence->getKey(), false)
        ->assertSee('home-featured-occurrence-'.$otherOccurrence->getKey(), false)
        ->assertDontSee('home-featured-session-', false)
        ->assertSee('data-signal-entity-type="occurrence"', false)
        ->assertSee('data-signal-entity-id="'.$otherOccurrence->getKey().'"', false);
});

it('appends selected public venue spaces to homepage occurrence and session location labels', function (): void {
    $this->freezeTime();
    $event = Event::factory()->featured()->create([
        'title' => 'Spaced Programme Parent',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'delivery_mode' => EventFormat::InPerson->value,
        'timing_mode' => TimingMode::Absolute->value,
    ]);
    $occurrence = $event->occurrences()->firstOrFail();
    $occurrence->update(['title' => 'Spaced Occurrence', 'slug' => 'spaced-occurrence', 'is_featured' => true]);
    $session = app(CreateEventSessionAction::class)->handle($occurrence, [
        'title' => 'Spaced Session',
        'slug' => 'spaced-session',
        'starts_at' => now()->addDays(2)->addHour(),
        'ends_at' => now()->addDays(2)->addHours(2),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    $occurrenceVenue = Venue::factory()->create(['name' => 'Spaced Occurrence Venue']);
    $sessionVenue = Venue::factory()->create(['name' => 'Spaced Session Venue']);
    $occurrenceSpace = VenueSpace::factory()->create([
        'venue_id' => $occurrenceVenue->getKey(),
        'name' => 'Bilik 2',
    ]);
    $sessionSpace = VenueSpace::factory()->create([
        'venue_id' => $sessionVenue->getKey(),
        'name' => 'Dewan Utama',
    ]);

    EventLocation::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'location_role' => 'primary',
        'venue_id' => $occurrenceVenue->getKey(),
        'venue_space_id' => $occurrenceSpace->getKey(),
        'visibility' => 'public',
        'status' => 'active',
        'sort_order' => 0,
    ]);
    EventLocation::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'event_session_id' => $session->getKey(),
        'location_role' => 'primary',
        'venue_id' => $sessionVenue->getKey(),
        'venue_space_id' => $sessionSpace->getKey(),
        'visibility' => 'public',
        'status' => 'active',
        'sort_order' => 0,
    ]);

    expect($occurrence->locations()->whereNull('event_session_id')->sole()->space_name_snapshot)->toBe('Bilik 2');

    Livewire::test('pages.home')
        ->assertSee('Spaced Occurrence Venue · Bilik 2')
        ->assertSee('Spaced Session Venue · Dewan Utama')
        ->assertSee('Bilik 2')
        ->assertSee('Dewan Utama');
});

it('never exposes private or inactive venue space names on public homepage location labels', function (): void {
    $this->freezeTime();
    $event = Event::factory()->featured()->create([
        'title' => 'Private Space Programme Parent',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'delivery_mode' => EventFormat::InPerson->value,
        'timing_mode' => TimingMode::Absolute->value,
    ]);
    $occurrence = $event->occurrences()->firstOrFail();
    $occurrence->update(['title' => 'Private Space Occurrence', 'slug' => 'private-space-occurrence', 'is_featured' => true]);
    $session = app(CreateEventSessionAction::class)->handle($occurrence, [
        'title' => 'Private Space Session',
        'slug' => 'private-space-session',
        'starts_at' => now()->addDays(2)->addHour(),
        'ends_at' => now()->addDays(2)->addHours(2),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    $privateVenue = Venue::factory()->create(['name' => 'Private Space Venue']);
    $inactiveVenue = Venue::factory()->create(['name' => 'Inactive Space Venue']);
    $privateSpace = VenueSpace::factory()->create([
        'venue_id' => $privateVenue->getKey(),
        'name' => 'Rahsia Space',
        'visibility' => 'private',
        'status' => 'active',
    ]);
    $inactiveSpace = VenueSpace::factory()->create([
        'venue_id' => $inactiveVenue->getKey(),
        'name' => 'Tidak Aktif Space',
        'visibility' => 'public',
        'status' => 'inactive',
    ]);

    EventLocation::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'location_role' => 'primary',
        'venue_id' => $privateVenue->getKey(),
        'venue_space_id' => $privateSpace->getKey(),
        'visibility' => 'public',
        'status' => 'active',
        'sort_order' => 0,
    ]);
    EventLocation::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'event_session_id' => $session->getKey(),
        'location_role' => 'primary',
        'venue_id' => $inactiveVenue->getKey(),
        'venue_space_id' => $inactiveSpace->getKey(),
        'visibility' => 'public',
        'status' => 'active',
        'sort_order' => 0,
    ]);

    expect($occurrence->locations()->whereNull('event_session_id')->sole()->space_name_snapshot)->toBe('Rahsia Space');

    Livewire::test('pages.home')
        ->assertSee('Private Space Venue')
        ->assertSee('Inactive Space Venue')
        ->assertDontSee('Rahsia Space')
        ->assertDontSee('Tidak Aktif Space');
});
