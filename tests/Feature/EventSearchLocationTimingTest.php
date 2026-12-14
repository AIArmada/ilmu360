<?php

use AIArmada\Events\Data\EventFormat;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\EntryPoints\Livewire\Pages\Index;
use App\Features\Events\Models\Event;
use App\Features\Events\Queries\Postgres\EventFilterQueryBuilder;
use App\Features\Events\Support\PublicScheduleLeaf;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Space;
use App\Features\Places\Models\Venue;
use App\Platform\Language\Models\Language;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

require_once __DIR__.'/../Support/EventSearchFixtures.php';

describe('Event Search Filters', function () {
    beforeEach(function () {
        // Set locale to English for tests
        app()->setLocale('en');
        // Get an actual state for filtering
        $this->state = ensureMalaysiaStateForTests();
    });

    it('resets the selected institution when it falls outside the new location scope', function () {
        $country = ensureMalaysiaCountryForTests();
        $geoA = createTestPackageGeography('Negeri Asal '.uniqid(), 'Daerah Asal '.uniqid());
        $geoB = createTestPackageGeography('Negeri Baru '.uniqid(), 'Daerah Baru '.uniqid());
        $institution = Institution::factory()->create(['status' => 'verified']);
        updatePrimaryAddressForSearch($institution, $geoA['address']);

        Livewire::withQueryParams([
            'country_id' => (string) $country->getKey(),
            'state_id' => (string) $geoA['state']->getKey(),
            'institution_id' => (string) $institution->getKey(),
        ])->test(Index::class)
            ->set('filterData.state_id', (string) $geoB['state']->getKey())
            ->assertSet('institution_id', null)
            ->assertSet('filterData.institution_id', null);
    });

    it('resets the selected institution when a district outside its area is picked', function () {
        $country = ensureMalaysiaCountryForTests();
        $geoA = createTestPackageGeography('Negeri Daerah '.uniqid(), 'Daerah Asal '.uniqid());
        $geoB = createTestPackageGeography('Negeri Daerah '.uniqid(), 'Daerah Baru '.uniqid());
        $institution = Institution::factory()->create(['status' => 'verified']);
        updatePrimaryAddressForSearch($institution, $geoA['address']);

        Livewire::withQueryParams([
            'country_id' => (string) $country->getKey(),
            'state_id' => (string) $geoA['state']->getKey(),
            'institution_id' => (string) $institution->getKey(),
        ])->test(Index::class)
            ->set('filterData.area_assignments.administrative_district', (string) $geoB['district']->getKey())
            ->assertSet('institution_id', null)
            ->assertSet('filterData.institution_id', null);
    });

    it('filters events by selected person ids in advanced filters', function () {
        $includedPerson = Person::factory()->create(['status' => 'verified']);
        $excludedPerson = Person::factory()->create(['status' => 'verified']);

        $includedEvent = createVisibleEventForSearch([
            'title' => 'Person Match Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);
        $includedEvent->persons()->attach($includedPerson->id, ['visibility' => 'public', 'status' => 'active']);

        $excludedEvent = createVisibleEventForSearch([
            'title' => 'Person Excluded Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);
        $excludedEvent->persons()->attach($excludedPerson->id, ['visibility' => 'public', 'status' => 'active']);

        $query = http_build_query([
            'person_ids' => [$includedPerson->id],
        ]);

        $response = $this->get(eventsIndexUrl($query));

        $response->assertOk()
            ->assertSee('Person Match Event')
            ->assertDontSee('Person Excluded Event');
    });

    it('filters events by a single language_codes value', function () {
        $malay = Language::where('code', 'ms')->first() ?? Language::query()->create(['code' => 'ms', 'name' => 'Malay', 'native' => 'Bahasa Melayu', 'dir' => 'ltr']);
        $english = Language::where('code', 'en')->first() ?? Language::query()->create(['code' => 'en', 'name' => 'English', 'native' => 'English', 'dir' => 'ltr']);

        $event1 = createVisibleEventForSearch([
            'title' => 'Malay Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $event1->syncLanguages([$malay->getKey()]);

        $event2 = createVisibleEventForSearch([
            'title' => 'English Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);
        $event2->syncLanguages([$english->getKey()]);

        $query = http_build_query([
            'language_codes' => ['en'],
        ]);

        $response = $this->get(eventsIndexUrl($query));

        $response->assertOk()
            ->assertSee('English Event')
            ->assertDontSee('Malay Event');
    });

    it('filters events by language_codes array filter', function () {
        $malay = Language::where('code', 'ms')->first() ?? Language::query()->create(['code' => 'ms', 'name' => 'Malay', 'native' => 'Bahasa Melayu', 'dir' => 'ltr']);
        $english = Language::where('code', 'en')->first() ?? Language::query()->create(['code' => 'en', 'name' => 'English', 'native' => 'English', 'dir' => 'ltr']);

        $englishEvent = createVisibleEventForSearch([
            'title' => 'English Language Codes Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $englishEvent->syncLanguages([$english->id]);

        $malayEvent = createVisibleEventForSearch([
            'title' => 'Malay Language Codes Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);
        $malayEvent->syncLanguages([$malay->id]);

        $query = http_build_query([
            'language_codes' => ['en'],
        ]);

        $response = $this->get(eventsIndexUrl($query));

        $response->assertOk()
            ->assertSee('English Language Codes Event')
            ->assertDontSee('Malay Language Codes Event');
    });

    it('filters events by event_format array filter', function () {
        createVisibleEventForSearch([
            'title' => 'Online Format Event',
            'status' => 'approved',
            'visibility' => 'public',
            'delivery_mode' => EventFormat::Online,
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        createVisibleEventForSearch([
            'title' => 'Physical Format Event',
            'status' => 'approved',
            'visibility' => 'public',
            'delivery_mode' => EventFormat::InPerson,
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        $query = http_build_query([
            'event_format' => [EventFormat::Online->value],
        ]);

        $response = $this->get(eventsIndexUrl($query));

        $response->assertOk()
            ->assertSee('Online Format Event')
            ->assertDontSee('Physical Format Event');
    });

    it('filters events by is_muslim_only toggle', function () {
        $institution = Institution::factory()->create();

        Event::factory()->create([
            'institution_id' => $institution->getKey(),
            'default_venue_id' => null,
            'title' => 'Muslim Only Event',
            'status' => 'approved',
            'visibility' => 'public',
            'delivery_mode' => EventFormat::InPerson,
            'is_muslim_only' => true,
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        Event::factory()->create([
            'institution_id' => $institution->getKey(),
            'default_venue_id' => null,
            'title' => 'Open Event',
            'status' => 'approved',
            'visibility' => 'public',
            'delivery_mode' => EventFormat::InPerson,
            'is_muslim_only' => false,
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        $response = $this->get(eventsIndexUrl('is_muslim_only=1'));

        $response->assertOk()
            ->assertSee('Muslim Only Event')
            ->assertDontSee('Open Event');
    });

    it('filters gender through the package audience relation', function () {
        createVisibleEventForSearch([
            'title' => 'Women Only Audience Event',
            'gender' => EventGenderRestriction::WomenOnly,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);

        createVisibleEventForSearch([
            'title' => 'Men Only Audience Event',
            'gender' => EventGenderRestriction::MenOnly,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);

        $response = $this->get(eventsIndexUrl([
            'gender' => EventGenderRestriction::WomenOnly->value,
        ]));

        $response->assertOk()
            ->assertSee('Women Only Audience Event')
            ->assertDontSee('Men Only Audience Event');
    });

    it('filters events by link presence and timing mode', function () {
        createVisibleEventForSearch([
            'title' => 'Absolute With Links Event',
            'status' => 'approved',
            'visibility' => 'public',
            'timing_mode' => TimingMode::Absolute,
            'event_url' => 'https://example.com/event',
            'live_url' => 'https://youtube.com/live/test',
            'ends_at' => now()->addDays(2),
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        createVisibleEventForSearch([
            'title' => 'Prayer Relative Without Links Event',
            'status' => 'approved',
            'visibility' => 'public',
            'timing_mode' => TimingMode::PrayerRelative,
            'prayer_display_text' => 'Selepas Maghrib',
            'event_url' => null,
            'live_url' => null,
            'ends_at' => null,
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        $query = http_build_query([
            'timing_mode' => TimingMode::Absolute->value,
            'has_event_url' => 1,
            'has_live_url' => 1,
            'has_end_time' => 1,
        ]);

        $response = $this->get(eventsIndexUrl($query));

        $response->assertOk()
            ->assertSee('Absolute With Links Event')
            ->assertDontSee('Prayer Relative Without Links Event');
    });

    it('filters absolute timing events by selected start time range', function () {
        createVisibleEventForSearch([
            'title' => 'Evening Absolute Event',
            'status' => 'approved',
            'visibility' => 'public',
            'timing_mode' => TimingMode::Absolute,
            'published_at' => now(),
            'starts_at' => now('UTC')->addDays(2)->setTime(20, 0),
            'ends_at' => null,
        ]);

        createVisibleEventForSearch([
            'title' => 'Morning Absolute Event',
            'status' => 'approved',
            'visibility' => 'public',
            'timing_mode' => TimingMode::Absolute,
            'published_at' => now(),
            'starts_at' => now('UTC')->addDays(2)->setTime(9, 0),
            'ends_at' => null,
        ]);

        createVisibleEventForSearch([
            'title' => 'Evening Prayer Event',
            'status' => 'approved',
            'visibility' => 'public',
            'timing_mode' => TimingMode::PrayerRelative,
            'prayer_display_text' => 'Selepas Maghrib',
            'published_at' => now(),
            'starts_at' => now('UTC')->addDays(2)->setTime(20, 0),
            'ends_at' => null,
        ]);

        $query = http_build_query([
            'timing_mode' => TimingMode::Absolute->value,
            'starts_time_from' => '19:00',
            'starts_time_until' => '21:00',
        ]);

        $response = $this
            ->withHeader('X-Timezone', 'UTC')
            ->get(eventsIndexUrl($query));

        $response->assertOk()
            ->assertSee('Evening Absolute Event')
            ->assertDontSee('Morning Absolute Event')
            ->assertDontSee('Evening Prayer Event');
    });

    it('applies absolute time range to event start time only, not event end time', function () {
        createVisibleEventForSearch([
            'title' => 'Start In Range Event',
            'status' => 'approved',
            'visibility' => 'public',
            'timing_mode' => TimingMode::Absolute,
            'published_at' => now(),
            'starts_at' => now('UTC')->addDays(2)->setTime(20, 0),
            'ends_at' => now('UTC')->addDays(2)->setTime(22, 30),
        ]);

        createVisibleEventForSearch([
            'title' => 'Start Out Of Range But Ends In Range Event',
            'status' => 'approved',
            'visibility' => 'public',
            'timing_mode' => TimingMode::Absolute,
            'published_at' => now(),
            'starts_at' => now('UTC')->addDays(2)->setTime(18, 0),
            'ends_at' => now('UTC')->addDays(2)->setTime(20, 30),
        ]);

        $query = http_build_query([
            'timing_mode' => TimingMode::Absolute->value,
            'starts_time_from' => '19:00',
            'starts_time_until' => '21:00',
        ]);

        $response = $this
            ->withHeader('X-Timezone', 'UTC')
            ->get(eventsIndexUrl($query));

        $response->assertOk()
            ->assertSee('Start In Range Event')
            ->assertDontSee('Start Out Of Range But Ends In Range Event');
    });

    it('filters events by district', function () {
        $geoA = createTestPackageGeography('Selangor', 'District A '.uniqid(), 'Subdistrict A '.uniqid());
        $districtB = createTestAddressArea('District B '.uniqid(), 2, parent: $geoA['area_tree_root'], country: $geoA['country']);
        $subdistrictB = createTestAddressArea('Subdistrict B '.uniqid(), 3, parent: $districtB, country: $geoA['country']);

        $venueA = Venue::factory()->create();
        updatePrimaryAddressForSearch($venueA, [
            ...$geoA['address'],
            'country_code' => 'MY',
            'city' => 'District A City',
            'state' => 'Selangor',
        ]);

        $venueB = Venue::factory()->create();
        updatePrimaryAddressForSearch($venueB, [
            ...$geoA['address'],
            'country_code' => 'MY',
            'area_assignments' => [
                'administrative_district' => (string) $districtB->getKey(),
                'administrative_subdivision' => (string) $subdistrictB->getKey(),
            ],
            'city' => 'District B City',
            'state' => 'Selangor',
        ]);

        Event::factory()->for($venueA)->create([
            'title' => 'District Filter Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        Event::factory()->for($venueB)->create([
            'title' => 'District Filter Non Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        $component = Livewire::withQueryParams([
            'area_assignments' => ['administrative_district' => $geoA['district']->getKey()],
        ])->test(Index::class);

        $eventTitles = collect($component->instance()->scheduleItems->items())
            ->map(static fn (PublicScheduleLeaf $leaf): string => $leaf->title())
            ->all();

        expect($eventTitles)
            ->toContain('District Filter Match')
            ->not->toContain('District Filter Non Match');
    });

    it('filters events by country', function () {
        $malaysia = ensureMalaysiaCountryForTests();
        $indonesia = ensureAddressCountryForTests('ID', 'Indonesia', 'IDN', ['Asia/Jakarta'], '62');
        $malaysiaGeo = createTestPackageGeography('Selangor', 'Petaling MY', 'Shah Alam MY', country: $malaysia);
        $indonesiaGeo = createTestPackageGeography('DKI Jakarta', 'Jakarta Pusat', 'Menteng', country: $indonesia);

        $malaysiaVenue = Venue::factory()->create();
        updatePrimaryAddressForSearch($malaysiaVenue, [
            ...$malaysiaGeo['address'],
            'country_code' => 'MY',
        ]);

        $malaysiaInstitution = Institution::factory()->create([
            'status' => 'verified',
        ]);
        updatePrimaryAddressForSearch($malaysiaInstitution, [
            ...$malaysiaGeo['address'],
            'country_code' => 'MY',
        ]);

        $indonesiaVenue = Venue::factory()->create();
        updatePrimaryAddressForSearch($indonesiaVenue, [
            ...$indonesiaGeo['address'],
            'country_code' => 'ID',
            'area_assignments' => [],
        ]);

        $indonesiaInstitution = Institution::factory()->create([
            'status' => 'verified',
        ]);
        updatePrimaryAddressForSearch($indonesiaInstitution, [
            ...$indonesiaGeo['address'],
            'country_code' => 'ID',
            'area_assignments' => [],
        ]);

        Event::factory()->for($malaysiaVenue)->for($malaysiaInstitution)->create([
            'title' => 'Malaysia Country Filter Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        Event::factory()->for($indonesiaVenue)->for($indonesiaInstitution)->create([
            'title' => 'Indonesia Country Filter Non Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        $component = Livewire::withQueryParams([
            'country_id' => (string) $malaysia->id,
        ])->test(Index::class);

        $eventTitles = collect($component->instance()->scheduleItems->items())
            ->map(static fn (PublicScheduleLeaf $leaf): string => $leaf->title())
            ->all();

        expect($eventTitles)
            ->toContain('Malaysia Country Filter Match')
            ->not->toContain('Indonesia Country Filter Non Match');
    });

    it('does not default the majlis country filter from an unencrypted browser timezone cookie', function () {
        $malaysia = ensureMalaysiaCountryForTests();

        Livewire::withCookie('user_timezone', 'Asia/Jakarta')
            ->test(Index::class)
            // A Jakarta timezone must not drag the scope to Indonesia; the
            // country comes from the edge geo header or the app fallback only.
            ->assertSet('country_id', (string) $malaysia->getKey())
            ->assertSet('state_id', null);

        Livewire::test(Index::class)
            ->assertSee('Country');
    });

    it('requires combined location filters to match the same package address', function () {
        $country = ensureMalaysiaCountryForTests();
        $venueGeography = createTestPackageGeography('Selangor', 'Petaling '.uniqid(), 'Petaling City', cityName: 'Petaling Jaya', country: $country);
        $institutionGeography = createTestPackageGeography('Johor', 'Johor Bahru '.uniqid(), 'Johor Bahru City', cityName: 'Johor Bahru', country: $country);

        $venue = Venue::factory()->create();
        updatePrimaryAddressForSearch($venue, [
            ...$venueGeography['address'],
            'city_id' => (string) $venueGeography['city']->getKey(),
        ]);

        $institution = Institution::factory()->create(['status' => 'verified']);
        updatePrimaryAddressForSearch($institution, [
            ...$institutionGeography['address'],
            'city_id' => (string) $institutionGeography['city']->getKey(),
        ]);

        Event::factory()->for($venue)->for($institution)->create([
            'title' => 'Mixed Location Filter Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        $response = $this->get(eventsIndexUrl([
            'country_id' => (string) $country->getKey(),
            'state_id' => (string) $venueGeography['state']->getKey(),
            'area_assignments' => ['administrative_district' => (string) $institutionGeography['district']->getKey()],
        ]));

        $response->assertOk()->assertDontSee('Mixed Location Filter Event');
    });

    it('uses the institution address for an institution event with a specific venue space', function () {
        $country = ensureMalaysiaCountryForTests();
        $institutionGeography = createTestPackageGeography('Selangor', 'Petaling '.uniqid(), 'Shah Alam Place', cityName: 'Shah Alam', country: $country);
        $venueGeography = createTestPackageGeography('Johor', 'Johor Bahru '.uniqid(), 'Johor Place', cityName: 'Johor Bahru', country: $country);

        $institution = Institution::factory()->create(['status' => 'verified']);
        updatePrimaryAddressForSearch($institution, $institutionGeography['address']);

        $venue = Venue::factory()->create(['status' => 'verified']);
        updatePrimaryAddressForSearch($venue, $venueGeography['address']);

        $space = Space::factory()->create(['venue_id' => $venue->getKey()]);
        $institution->spaces()->attach($space->getKey());

        $event = Event::factory()->create([
            'title' => 'Institution Space Location Event',
            'institution_id' => $institution->getKey(),
            'default_venue_id' => null,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);
        $event->syncLocation(null, [$space->getKey()]);

        $response = $this->get(eventsIndexUrl([
            'country_id' => (string) $country->getKey(),
            'state_id' => (string) $institutionGeography['state']->getKey(),
            'city_id' => (string) $institutionGeography['city']->getKey(),
        ]));

        $response->assertOk()
            ->assertSee('Institution Space Location Event');

        $payload = $event->fresh()->toSearchableArray();

        expect($payload['state_id'])->toBe((string) $institutionGeography['state']->getKey())
            ->and($payload['city_id'])->toBe((string) $institutionGeography['city']->getKey())
            ->and($payload['administrative_district'])->toBe((string) $institutionGeography['district']->getKey())
            ->and($payload['venue_id'])->toBeNull();
    });

    it('filters events by subdistrict', function () {
        $geo = createTestPackageGeography('Selangor', 'District C '.uniqid(), 'Subdistrict C1 '.uniqid());
        $subdistrictB = createTestAddressArea('Subdistrict C2 '.uniqid(), 3, parent: $geo['district'], country: $geo['country']);

        $venueA = Venue::factory()->create();
        updatePrimaryAddressForSearch($venueA, [
            ...$geo['address'],
            'country_code' => 'MY',
            'city' => 'Subdistrict A City',
            'state' => 'Selangor',
        ]);

        $venueB = Venue::factory()->create();
        updatePrimaryAddressForSearch($venueB, [
            ...$geo['address'],
            'country_code' => 'MY',
            'area_assignments' => ['administrative_subdivision' => (string) $subdistrictB->getKey()],
            'city' => 'Subdistrict B City',
            'state' => 'Selangor',
        ]);

        Event::factory()->for($venueA)->create([
            'title' => 'Subdistrict Filter Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        Event::factory()->for($venueB)->create([
            'title' => 'Subdistrict Filter Non Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        $response = $this->get(eventsIndexUrl([
            'area_assignments' => ['administrative_subdivision' => $geo['subdistrict']->getKey()],
        ]));

        $response->assertOk()
            ->assertSee('Subdistrict Filter Match')
            ->assertDontSee('Subdistrict Filter Non Match');
    });

    it('filters events by federal territory subdistricts without requiring a district', function () {
        $country = ensureMalaysiaCountryForTests();
        $geo = createTestPackageGeography('Kuala Lumpur', 'Kuala Lumpur', 'Setiawangsa Placeholder', country: $country);
        $subdistrictA = createTestAddressArea('Setiawangsa '.uniqid(), 3, parent: $geo['area_tree_root'], country: $country);
        $subdistrictB = createTestAddressArea('Segambut '.uniqid(), 3, parent: $geo['area_tree_root'], country: $country);

        $venueA = Venue::factory()->create();
        updatePrimaryAddressForSearch($venueA, [
            'country_id' => (string) $country->getKey(),
            'country_code' => 'MY',
            'state_id' => (string) $geo['state']->getKey(),
            'area_assignments' => ['administrative_subdivision' => (string) $subdistrictA->getKey()],
            'city' => 'Setiawangsa',
            'state' => 'Kuala Lumpur',
        ]);

        $venueB = Venue::factory()->create();
        updatePrimaryAddressForSearch($venueB, [
            'country_id' => (string) $country->getKey(),
            'country_code' => 'MY',
            'state_id' => (string) $geo['state']->getKey(),
            'area_assignments' => ['administrative_subdivision' => (string) $subdistrictB->getKey()],
            'city' => 'Segambut',
            'state' => 'Kuala Lumpur',
        ]);

        Event::factory()->for($venueA)->create([
            'title' => 'Federal Territory Subdistrict Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        Event::factory()->for($venueB)->create([
            'title' => 'Federal Territory Subdistrict Non Match',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        $response = $this->get(eventsIndexUrl([
            'state_id' => $geo['state']->getKey(),
            'area_assignments' => ['administrative_subdivision' => $subdistrictA->getKey()],
        ]));

        $response->assertOk()
            ->assertSee('Federal Territory Subdistrict Match')
            ->assertDontSee('Federal Territory Subdistrict Non Match');
    });

    it('filters events by event category', function () {
        createVisibleEventForSearch([
            'title' => 'Kuliah Event',
            'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        createVisibleEventForSearch([
            'title' => 'Forum Event',
            'event_category_ids' => [eventCategoryId('forum_diskusi')],
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        $response = $this->get(eventsIndexUrl('event_category_ids[]='.eventCategoryId('forum_diskusi')));

        $response->assertOk()
            ->assertSee('Forum Event')
            ->assertDontSee('Kuliah Event');
    });

    it('filters events by selected bidang ilmu', function () {
        $tafsirTag = submitEventTerm('discipline');
        $tafsirTag->update(['name' => 'Tafsir']);
        $fiqhTag = submitEventTerm('discipline');
        $fiqhTag->update(['name' => 'Fiqh']);

        $tafsirEvent = createVisibleEventForSearch([
            'title' => 'Tafsir Session',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        attachTermToEventForTest($tafsirEvent, $tafsirTag);

        $fiqhEvent = createVisibleEventForSearch([
            'title' => 'Fiqh Session',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);
        attachTermToEventForTest($fiqhEvent, $fiqhTag);

        $query = http_build_query(['discipline_tag_ids' => [$tafsirTag->id]]);

        $response = $this->get(eventsIndexUrl($query));

        $response->assertOk()
            ->assertSee('Tafsir Session')
            ->assertDontSee('Fiqh Session')
            ->assertSee('Tafsir');
    });
});

it('preserves default venue and selected primary location precedence with set-based geographic matching', function (): void {
    $inside = createTestPackageGeography('Inside Fixture '.uniqid(), 'Inside District '.uniqid());
    $outside = createTestPackageGeography('Outside Fixture '.uniqid(), 'Outside District '.uniqid());
    $insideVenue = Venue::factory()->create();
    $outsideVenue = Venue::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);
    updatePrimaryAddressForSearch($insideVenue, $inside['address']);
    updatePrimaryAddressForSearch($outsideVenue, $outside['address']);
    updatePrimaryAddressForSearch($institution, $inside['address']);

    $attributes = [
        'title' => 'Geographic Precedence Fixture',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
        'institution_id' => $institution->getKey(),
        'default_venue_id' => null,
    ];
    $defaultOutside = Event::factory()->create([...$attributes, 'default_venue_id' => $outsideVenue->getKey()]);
    $selectedOutside = Event::factory()->create($attributes);
    $selectedNull = Event::factory()->create($attributes);
    $defaultInside = Event::factory()->create([...$attributes, 'default_venue_id' => $insideVenue->getKey()]);
    $selectedInside = Event::factory()->create($attributes);
    $noLocation = Event::factory()->create($attributes);
    $table = (string) config('events.database.tables.event_locations', 'event_locations');

    foreach ([
        [$defaultOutside, $insideVenue, $outsideVenue],
        [$selectedOutside, $outsideVenue, $insideVenue],
        [$selectedNull, null, $outsideVenue],
        [$defaultInside, $outsideVenue, $insideVenue],
        [$selectedInside, $insideVenue, $outsideVenue],
    ] as [$event, $first, $second]) {
        DB::table($table)->where('event_id', $event->getKey())->delete();

        foreach ([$first, $second] as $index => $venue) {
            DB::table($table)->insert([
                'id' => (string) Str::uuid(),
                'event_id' => $event->getKey(),
                'venue_id' => $venue?->getKey(),
                'location_role' => 'primary',
                'sort_order' => $index,
                'visibility' => 'public',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    DB::table($table)->where('event_id', $noLocation->getKey())->delete();
    $query = app(EventFilterQueryBuilder::class)->buildPublicEventQuery('Geographic Precedence Fixture', [
        'time_scope' => 'all',
        'country_id' => (string) $inside['country']->getKey(),
        'state_id' => (string) $inside['state']->getKey(),
    ])->whereIn('events.id', [$defaultOutside->getKey(), $selectedOutside->getKey(), $selectedNull->getKey(), $defaultInside->getKey(), $selectedInside->getKey(), $noLocation->getKey()]);

    expect($query->pluck('events.id')->all())->toEqualCanonicalizing([
        $selectedNull->getKey(),
        $defaultInside->getKey(),
        $selectedInside->getKey(),
        $noLocation->getKey(),
    ])->and($query->toSql())->toContain('select distinct on ("event_id")')
        ->and($query->toSql())->toContain('"events"."default_venue_id" in (select')
        ->and($query->toSql())->toContain('"events"."id" not in (select')
        ->and($query->toSql())->not->toContain('select "events"."id" from "events" where "events"."default_venue_id"');
});
