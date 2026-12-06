<?php

use AIArmada\Contacting\Enums\ContactMethodType;
use AIArmada\Contacting\Enums\ContactPurpose;
use AIArmada\Contacting\Enums\SocialPlatform;
use AIArmada\Persons\Features\Affiliations\Models\Affiliation;
use App\Features\Engagement\Api\EventEngagement;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Api\EventSchedulePageData;
use App\Features\Events\Models\Event;
use App\Features\Inspirations\Models\Inspiration;
use App\Features\Institutions\Api\Enums\InstitutionType;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\InstitutionResource;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Space;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\PrayerOffset;
use App\Features\Prayer\Api\PrayerReference;
use App\Features\References\Api\Enums\ReferenceType;
use App\Features\References\Models\Reference;
use App\Features\ShareTracking\Api\ShareTrackingContract;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery\MockInterface;
use Spatie\Permission\PermissionRegistrar;

it('renders the institution show page for a verified institution', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'type' => InstitutionType::Masjid,
        'description' => 'Masjid yang terkenal di kawasan ini.',
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee($institution->name)
        ->assertSee('name="description" content="Masjid yang terkenal di kawasan ini."', false);
});

it('does not render the institution description inside the hero', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'description' => 'Penerangan institusi yang tidak dipaparkan dalam hero.',
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertDontSee('h-24 max-h-24', false);
});

it('renders the institution show page for a pending institution', function () {
    $institution = Institution::factory()->create([
        'name' => 'Institusi Menunggu Semakan',
        'status' => 'pending',
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('Institusi Menunggu Semakan');
});

it('allows super_admin to view pending institution', function () {
    config(['permission.teams' => false]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $roleClass = app(PermissionRegistrar::class)->getRoleClass();
    if (! $roleClass::where('name', 'super_admin')->exists()) {
        $roleClass::create(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    $admin = User::factory()->create();
    $admin->assignRole('super_admin');

    $institution = Institution::factory()->create(['status' => 'pending']);

    $this->actingAs($admin)
        ->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee($institution->name);
});

it('shows the institution edit action to admins', function () {
    config(['permission.teams' => false]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $roleClass = app(PermissionRegistrar::class)->getRoleClass();
    if (! $roleClass::where('name', 'admin')->exists()) {
        $roleClass::create(['name' => 'admin', 'guard_name' => 'web']);
    }

    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $institution = Institution::factory()->create(['status' => 'verified']);
    $editUrl = InstitutionResource::getUrl(
        'edit',
        ['record' => $institution],
        panel: 'admin',
    );

    $this->actingAs($admin)
        ->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee($editUrl, false)
        ->assertSee(__('Edit'));
});

it('renders the verified tick beside the institution title without redundant labels', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'type' => InstitutionType::Masjid,
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSeeInOrder([$institution->name, 'data-testid="verified-badge"'], false)
        ->assertDontSee('>Masjid<', false)
        ->assertDontSee(__('Institusi Disahkan'))
        ->assertDontSee('Institusi ilmu360°');
});

it('does not render the verified tick for an unverified institution', function () {
    $institution = Institution::factory()->create([
        'status' => 'pending',
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertDontSee('data-testid="verified-badge"', false);
});

it('marks the institution hero regions for responsive title fitting', function () {
    $institution = Institution::factory()->create([
        'name' => 'Masjid Tuanku Mizan Zainal Abidin (Masjid Besi)',
        'status' => 'verified',
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('data-institution-hero', false)
        ->assertSee('data-institution-hero-media', false)
        ->assertSee('data-institution-hero-panel', false)
        ->assertSee('data-institution-hero-title', false)
        ->assertSee('data-institution-hero-actions', false);
});

it('uses the institution logo as the public preview image when no cover exists', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = Institution::factory()->create([
        'status' => 'verified',
        'name' => 'Institusi Tanpa Cover',
    ]);

    $institution->addMedia(UploadedFile::fake()->image('logo.png', 400, 400))
        ->toMediaCollection('logo');

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('<meta property="og:image" content="'.$institution->public_image_url.'">', false)
        ->assertSee('src="'.$institution->public_image_url.'"', false);
});

it('uses the listing placeholder image when the institution has no media', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'name' => 'Institusi Tanpa Gambar',
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('src="'.asset('images/placeholders/institution-v2.png').'"', false)
        ->assertSee('<meta property="og:image" content="'.asset('images/placeholders/institution-v2.png').'">', false)
        ->assertDontSee('src="'.asset('images/placeholders/institution.png').'"', false);
});

it('uses the institution cover image in share metadata', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = Institution::factory()->create([
        'status' => 'verified',
        'name' => 'Institusi Dengan Cover',
    ]);

    $institution->addMedia(UploadedFile::fake()->image('cover.jpg', 1920, 1080))
        ->toMediaCollection('cover');

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('<meta property="og:image" content="'.$institution->public_cover_url.'">', false);
});

it('deduplicates matching district and subdistrict labels on institution show page', function () {
    $institution = Institution::factory()->create([
        'name' => 'Masjid Temerloh',
        'status' => 'verified',
    ]);

    $institution->primaryAddress()->update([
        'city' => 'Temerloh',
        'state' => 'Pahang',
        'country_code' => 'MY',
    ]);

    $this->get(route('institutions.show', $institution->fresh()))
        ->assertSuccessful()
        ->assertSee('Temerloh, Pahang')
        ->assertDontSee('Temerloh, Temerloh, Pahang');
});

it('displays the institution contact address block in street locality and regional lines', function () {
    $institution = Institution::factory()->create([
        'name' => 'Masjid Shah Alam',
        'status' => 'verified',
    ]);

    $institution->primaryAddress()->update([
        'line1' => 'Persiaran Masjid',
        'line2' => 'Seksyen 14',
        'postcode' => '40000',
        'city' => 'Shah Alam',
        'state' => 'Selangor',
        'country_code' => 'MY',
    ]);

    $this->get(route('institutions.show', $institution->fresh()))
        ->assertSuccessful()
        ->assertSeeInOrder([
            'Persiaran Masjid, Seksyen 14',
            // Ruled 2026-10-08 postcode-first order; the old 'Shah Alam,
            // 40000' encoded the removed city-first layout.
            '40000, Shah Alam',
            'Selangor',
        ]);
});

it('uses a public google maps embed on institution show pages instead of platform api urls', function () {
    config()->set('services.google.maps_api_key', 'test-maps-key');

    $institution = Institution::factory()->create([
        'name' => 'Masjid Shah Alam',
        'status' => 'verified',
    ]);

    $institution->primaryAddress()->update([
        'line1' => 'Persiaran Masjid',
        'google_maps_url' => 'https://www.google.com/maps/search/?api=1&query=3.139%2C101.6869&query_place_id=place_123',
        'latitude' => 3.139,
        'longitude' => 101.6869,
    ]);

    $this->get(route('institutions.show', $institution->fresh()))
        ->assertSuccessful()
        ->assertSee('https://www.google.com/maps?q=3.139%2C101.6869&amp;output=embed', false)
        ->assertSeeInOrder([
            'output=embed',
            'Google Maps',
        ], false)
        ->assertDontSee('https://www.google.com/maps/embed/v1/place?key=', false)
        ->assertDontSee('https://maps.googleapis.com/maps/api/staticmap', false);
});

it('displays upcoming events and links to the filtered past events listing', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    $upcomingEvent = Event::factory()
        ->for($institution)
        ->create([
            'status' => 'approved',
            'visibility' => EventVisibility::Public,
            'starts_at' => now()->addDays(3),
            'title' => 'Kuliah Maghrib Akan Datang',
        ]);

    $pastEvent = Event::factory()
        ->for($institution)
        ->create([
            'status' => 'approved',
            'visibility' => EventVisibility::Public,
            'starts_at' => now()->subDays(3),
            'title' => 'Kuliah Subuh Lalu',
            'ends_at' => now()->subDays(3)->addHour(),
            'timing_mode' => 'absolute',
        ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('Kuliah Maghrib Akan Datang')
        ->assertDontSee('Kuliah Subuh Lalu')
        ->assertSeeHtml('data-testid="institution-past-events-cta"')
        ->assertSee(route('events.index', [
            'institution_id' => $institution->getKey(),
            'time_scope' => 'past',
            'filters_panel' => 'closed',
        ]));
});

it('filters upcoming institution events by friendly date ranges', function () {
    Carbon::setTestNow(Carbon::create(2026, 7, 30, 10, 0, 0, 'UTC'));

    $institution = Institution::factory()->create(['status' => 'verified']);

    Event::factory()->for($institution)->create([
        'title' => 'Majlis Hari Ini',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => Carbon::create(2026, 7, 30, 12, 0, 0, 'UTC'),
    ]);
    Event::factory()->for($institution)->create([
        'title' => 'Majlis Bulan Depan',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => Carbon::create(2026, 8, 3, 12, 0, 0, 'UTC'),
    ]);
    Event::factory()->for($institution)->create([
        'title' => 'Majlis Bulan Ini',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => Carbon::create(2026, 7, 30, 14, 0, 0, 'UTC'),
    ]);

    try {
        Livewire::withCookie('user_timezone', 'Asia/Kuala_Lumpur')
            ->test('pages.institutions.show', ['institution' => $institution])
            ->set('upcomingDateFilter', 'today')
            ->assertSee('Majlis Hari Ini')
            ->assertDontSee('Majlis Bulan Depan')
            ->set('upcomingDateFilter', 'next_month')
            ->assertSee('Majlis Bulan Depan')
            ->assertDontSee('Majlis Hari Ini')
            ->set('upcomingDateFilter', 'this_month')
            ->assertSee('Majlis Hari Ini')
            ->assertSee('Majlis Bulan Ini')
            ->assertDontSee('Majlis Bulan Depan')
            ->set('upcomingDateFilter', 'tomorrow')
            ->assertSee('Tiada majlis untuk tempoh ini')
            ->assertSee('Tunjukkan semua majlis')
            ->set('customStartDate', '2026-08-01')
            ->set('customEndDate', '2026-08-31')
            ->call('applyCustomDateRange')
            ->assertSee('Majlis Bulan Depan')
            ->assertDontSee('Majlis Hari Ini');
    } finally {
        Carbon::setTestNow();
    }
});

it('keeps hero event totals independent of the upcoming date filter', function () {
    Carbon::setTestNow(Carbon::create(2026, 7, 30, 10, 0, 0, 'UTC'));

    $institution = Institution::factory()->create(['status' => 'verified']);

    Event::factory()->for($institution)->create([
        'title' => 'Majlis Hari Ini',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => Carbon::create(2026, 7, 30, 12, 0, 0, 'UTC'),
    ]);
    Event::factory()->for($institution)->create([
        'title' => 'Majlis Bulan Depan',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => Carbon::create(2026, 8, 3, 12, 0, 0, 'UTC'),
    ]);
    Event::factory()->for($institution)->create([
        'title' => 'Majlis Lepas',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => Carbon::create(2026, 7, 29, 12, 0, 0, 'UTC'),
        'ends_at' => Carbon::create(2026, 7, 29, 14, 0, 0, 'UTC'),
        'timing_mode' => 'absolute',
    ]);

    try {
        Livewire::withCookie('user_timezone', 'Asia/Kuala_Lumpur')
            ->test('pages.institutions.show', ['institution' => $institution])
            ->assertSeeHtml('data-testid="hero-upcoming-total">2</p>')
            ->assertSeeHtml('data-testid="hero-past-total">1</p>')
            ->set('upcomingDateFilter', 'today')
            ->assertSee('Majlis Hari Ini')
            ->assertDontSee('Majlis Bulan Depan')
            ->assertSeeHtml('data-testid="hero-upcoming-total">2</p>')
            ->assertSeeHtml('data-testid="hero-past-total">1</p>')
            ->set('upcomingDateFilter', 'tomorrow')
            ->assertSee('Tiada majlis untuk tempoh ini')
            ->assertSeeHtml('data-testid="hero-upcoming-total">2</p>')
            ->assertSeeHtml('data-testid="hero-past-total">1</p>');
    } finally {
        Carbon::setTestNow();
    }
});

it('renders institution event cards with localized prayer timing stacked person avatars and no institution fallback location', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $originalLocale = app()->getLocale();
    app()->setLocale('en');

    $malaysia = ensureTestMalaysiaCountry();
    $geo = createTestPackageGeography('Selangor', 'Petaling', 'Shah Alam', country: $malaysia);

    $institution = Institution::factory()->create([
        'name' => 'Masjid Sultan Salahuddin Abdul Aziz Shah',
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($institution, [
        'country_id' => (string) $malaysia->getKey(),
        'state_id' => (string) $geo['state']->getKey(),
        'area_assignments' => [
            'administrative_district' => (string) $geo['district']->getKey(),
            'administrative_subdivision' => (string) $geo['subdistrict']->getKey(),
        ],
    ]);

    try {
        $event = Event::factory()
            ->for($institution)
            ->create([
                'status' => 'approved',
                'visibility' => EventVisibility::Public,
                'delivery_mode' => EventFormat::Physical,
                'starts_at' => now()->addDays(3)->setTime(18, 45),
                'title' => 'Kuliah Maghrib Institusi',
                'timing_mode' => TimingMode::PrayerRelative,
                'prayer_reference' => PrayerReference::Maghrib,
                'prayer_offset' => PrayerOffset::Immediately,
                'prayer_display_text' => 'Selepas Maghrib',
            ]);

        $person = Person::factory()->create([
            'status' => 'verified',
            'name' => 'Ustaz Abdullah Fahmi',
        ]);
        $person->addMedia(UploadedFile::fake()->image('person-one.jpg', 320, 320))
            ->toMediaCollection('avatar');

        $secondPerson = Person::factory()->create([
            'status' => 'verified',
            'name' => 'Ustaz Ahmad Razak',
        ]);
        $secondPerson->addMedia(UploadedFile::fake()->image('person-two.jpg', 320, 320))
            ->toMediaCollection('avatar');

        $moderator = Person::factory()->create([
            'status' => 'verified',
            'name' => 'Ustazah Mariam Yusuf',
        ]);

        $event->keyPeople()->create([
            'involveable_type' => 'person',
            'involveable_id' => $person->id,
            'role_code' => EventKeyPersonRole::Speaker->value,
            'sort_order' => 1,
            'visibility' => 'public',
        ]);

        $event->keyPeople()->create([
            'involveable_type' => 'person',
            'involveable_id' => $secondPerson->id,
            'role_code' => EventKeyPersonRole::Speaker->value,
            'sort_order' => 2,
            'visibility' => 'public',
        ]);

        $event->keyPeople()->create([
            'involveable_type' => 'person',
            'involveable_id' => $moderator->id,
            'role_code' => EventKeyPersonRole::Moderator->value,
            'sort_order' => 3,
            'visibility' => 'public',
        ]);

        $response = $this->get(route('institutions.show', $institution->fresh()));
        $response->assertSuccessful();

        $html = $response->getContent();

        preg_match('/<article[^>]*wire:key="upcoming-occurrence-'.preg_quote((string) $event->occurrences()->firstOrFail()->getKey(), '/').'"[^>]*>.*?<\/article>/s', (string) $html, $matches);

        $eventCard = $matches[0] ?? null;

        expect($eventCard)->not->toBeNull()
            ->toContain('After Maghrib')
            ->toContain('Ustaz Abdullah Fahmi')
            ->toContain('Ustaz Ahmad Razak')
            ->toContain($person->public_avatar_url)
            ->toContain($secondPerson->public_avatar_url)
            ->toContain('-space-x-2')
            ->toContain('h-9 w-9')
            ->toContain('data-testid="event-card-date-badge"')->not->toContain('data-testid="event-card-location"', false)->not->toContain('Masjid Sultan Salahuddin Abdul Aziz Shah')->not->toContain('Selepas Maghrib')->not->toContain('Penceramah:')->not->toContain('Shah Alam, Petaling, Selangor');
    } finally {
        app()->setLocale($originalLocale);
    }
});

it('renders the book title on institution event cards without parentheses', function () {
    $institution = Institution::factory()->create([
        'name' => 'Masjid Sultan Salahuddin Abdul Aziz Shah',
        'status' => 'verified',
    ]);

    $bookEvent = Event::factory()
        ->for($institution)
        ->create([
            'status' => 'approved',
            'visibility' => EventVisibility::Public,
            'starts_at' => now()->addDays(2)->setTime(19, 30),
            'title' => 'Kuliah Maghrib Kitab',
        ]);

    $articleEvent = Event::factory()
        ->for($institution)
        ->create([
            'status' => 'approved',
            'visibility' => EventVisibility::Public,
            'starts_at' => now()->addDays(3)->setTime(19, 30),
            'title' => 'Kuliah Maghrib Artikel',
        ]);

    $bookReference = Reference::factory()->create([
        'title' => 'Riyadhus Solihin',
        'type' => ReferenceType::Book->value,
    ]);

    $articleReference = Reference::factory()->create([
        'title' => 'Artikel Dakwah Semasa',
        'type' => ReferenceType::Article->value,
    ]);

    $bookEvent->references()->attach($bookReference->id);
    $articleEvent->references()->attach($articleReference->id);

    $response = $this->get(route('institutions.show', $institution));
    $response->assertSuccessful();

    $html = $response->getContent();

    preg_match('/<article[^>]*wire:key="upcoming-occurrence-'.preg_quote((string) $bookEvent->occurrences()->firstOrFail()->getKey(), '/').'"[^>]*>.*?<\/article>/s', (string) $html, $bookMatches);
    preg_match('/<article[^>]*wire:key="upcoming-occurrence-'.preg_quote((string) $articleEvent->occurrences()->firstOrFail()->getKey(), '/').'"[^>]*>.*?<\/article>/s', (string) $html, $articleMatches);

    $bookEventCard = $bookMatches[0] ?? null;
    $articleEventCard = $articleMatches[0] ?? null;

    expect($bookEventCard)->not->toBeNull()
        ->and($articleEventCard)->not->toBeNull()
        ->and($bookEventCard)->toContain('Kuliah Maghrib Kitab')
        ->toContain('Riyadhus Solihin')->not->toContain('(Riyadhus Solihin)')
        ->toContain('font-bold')
        ->toContain('line-clamp-2')
        ->toContain('data-testid="event-card-date-badge"')
        ->and($articleEventCard)->toContain('Kuliah Maghrib Artikel')->not->toContain('Riyadhus Solihin')->not->toContain('Artikel Dakwah Semasa');
});

it('renders institution event cards cleanly when an event has no persons', function () {
    $institution = Institution::factory()->create([
        'name' => 'Akademi Tahfiz Tanpa Penceramah',
        'status' => 'verified',
    ]);

    $event = Event::factory()
        ->for($institution)
        ->create([
            'status' => 'approved',
            'visibility' => EventVisibility::Public,
            'starts_at' => now()->addDays(4)->setTime(20, 0),
            'title' => 'Kuliah Tanpa Penceramah',
        ]);

    $response = $this->get(route('institutions.show', $institution));
    $response->assertSuccessful();

    $html = $response->getContent();

    preg_match('/<article[^>]*wire:key="upcoming-occurrence-'.preg_quote((string) $event->occurrences()->firstOrFail()->getKey(), '/').'"[^>]*>.*?<\/article>/s', (string) $html, $matches);

    $eventCard = $matches[0] ?? null;

    expect($eventCard)->not->toBeNull()
        ->toContain('Kuliah Tanpa Penceramah')->not->toContain('aria-label="Penceramah"')->not->toContain('Penceramah:');
});

it('uses stronger calendar event colors on institution page', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    Event::factory()
        ->for($institution)
        ->create([
            'status' => 'approved',
            'visibility' => EventVisibility::Public,
            'starts_at' => now()->addDays(3),
            'title' => 'Kuliah Kalender Institusi',
        ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('border-emerald-300 bg-emerald-100 text-emerald-900 shadow-emerald-200/80 hover:bg-emerald-200', false)
        ->assertDontSee('bg-emerald-50 text-emerald-700 hover:bg-emerald-100', false);
});

it('displays affiliated persons', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    $person = Person::factory()->create([
        'status' => 'verified',
        'name' => 'Ustaz Ahmad bin Abdullah',
    ]);

    Affiliation::create([
        'affiliatable_type' => $person->getMorphClass(),
        'affiliatable_id' => $person->getKey(),
        'institution_id' => $institution->getKey(),
        'position' => 'Imam Besar',
        'is_primary' => true,
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('Ustaz Ahmad bin Abdullah')
        ->assertSee('Imam Besar');
});

it('does not display spaces and facilities on the institution page', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    $space = Space::factory()->create([
        'name' => 'Dewan Kuliah Utama',
        'capacity' => 500,
        'status' => 'active',
    ]);

    $institution->spaces()->attach($space);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertDontSee('Dewan Kuliah Utama')
        ->assertDontSee('Kemudahan');
});

it('displays donation channels', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    $channel = $institution->donationChannels()->create([
        'method' => 'bank_account',
        'bank_code' => 'BIMB0340',
        'bank_name' => 'Bank Islam',
        'account_number' => '123456789012',
        'recipient' => 'Tabung Masjid Al-Ikhlas',
        'label' => 'Infaq Bulanan',
    ]);
    $channel->verify();
    $channel->forceFill(['reference_note' => 'Private donation note from an existing record'])->save();

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('Tabung Masjid Al-Ikhlas')
        ->assertSee('Infaq Bulanan')
        ->assertDontSee('Private donation note from an existing record');
});

it('renders donation qr thumbnails without the rounded border shell', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = Institution::factory()->create(['status' => 'verified']);

    $channel = $institution->donationChannels()->create([
        'method' => 'bank_account',
        'bank_code' => 'BIMB0340',
        'bank_name' => 'Bank Islam',
        'account_number' => '123456789012',
        'recipient' => 'Tabung Masjid Al-Ikhlas',
        'label' => 'Infaq Bulanan',
    ]);
    $channel->verify();

    $channel->addMedia(UploadedFile::fake()->image('qr.png', 300, 300))
        ->toMediaCollection('qr');

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('class="group relative shrink-0 transition-transform active:scale-95"', false)
        ->assertDontSee('rounded-xl border-2 border-gold-200/60 bg-white p-1 shadow-sm', false);
});

it('displays public contacts', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    $institution->contactMethods()->create([
        'type' => ContactMethodType::Phone->value,
        'purpose' => ContactPurpose::General->value,
        'value' => '03-12345678',
        'is_public' => true,
    ]);

    $institution->contactMethods()->create([
        'type' => ContactMethodType::Email->value,
        'purpose' => ContactPurpose::General->value,
        'value' => 'contact@test.com',
        'is_public' => true,
    ]);

    $institution->contactMethods()->create([
        'type' => ContactMethodType::Email->value,
        'purpose' => ContactPurpose::General->value,
        'value' => 'private@test.com',
        'is_public' => false,
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('href="tel:0312345678"', false)
        ->assertSee('href="mailto:contact@test.com"', false)
        ->assertSee('03-12345678')
        ->assertSee('contact@test.com')
        ->assertDontSee('private@test.com');
});

it('hides private social profiles', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    $publicProfile = $institution->socialProfiles()->create([
        'platform' => SocialPlatform::Facebook->value,
        'url' => 'https://facebook.com/public-institution',
        'is_public' => true,
    ]);

    $privateProfile = $institution->socialProfiles()->create([
        'platform' => SocialPlatform::Instagram->value,
        'url' => 'https://instagram.com/private-institution',
        'is_public' => false,
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee((string) $publicProfile->fresh()->profileUrl(), false)
        ->assertDontSee((string) $privateProfile->fresh()->profileUrl(), false);
});

it('loads more upcoming events via Livewire', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    Event::factory(8)
        ->for($institution)
        ->create([
            'status' => 'approved',
            'visibility' => EventVisibility::Public,
            'starts_at' => now()->addDays(5),
        ]);

    Livewire::test('pages.institutions.show', ['institution' => $institution])
        ->assertSet('upcomingPerPage', 6)
        ->call('loadMoreUpcoming')
        ->assertSet('upcomingPerPage', 12);
});

it('loads more past events via Livewire', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    Event::factory(8)
        ->for($institution)
        ->create([
            'status' => 'approved',
            'visibility' => EventVisibility::Public,
            'starts_at' => now()->subDays(5),
        ]);

    Livewire::test('pages.institutions.show', ['institution' => $institution])
        ->assertSet('pastPerPage', 6)
        ->call('loadMorePast')
        ->assertSet('pastPerPage', 12);
});

it('does not show private events', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    Event::factory()->for($institution)->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Private,
        'starts_at' => now()->addDay(),
        'title' => 'Secret Event XYZ',
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertDontSee('Secret Event XYZ');
});

it('shows pending public events without a pending status badge or notice', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    Event::factory()->for($institution)->create([
        'status' => 'pending',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDay(),
        'title' => 'Pending Event ABC',
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('Pending Event ABC')
        ->assertDontSee('Menunggu Kelulusan')
        ->assertDontSee('Semak lencana status pada setiap majlis sebelum hadir.');
});

it('shows cancelled public events with cancelled badge', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    Event::factory()->for($institution)->create([
        'status' => 'cancelled',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(2),
        'title' => 'Cancelled Event ABC',
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('Cancelled Event ABC')
        ->assertSee('Dibatalkan');
});

it('does not show events outside approved and pending statuses', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    Event::factory()->for($institution)->create([
        'status' => 'rejected',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDay(),
        'title' => 'Rejected Event Hidden',
    ]);

    Event::factory()->for($institution)->create([
        'status' => 'draft',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(2),
        'title' => 'Draft Event Hidden',
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertDontSee('Rejected Event Hidden')
        ->assertDontSee('Draft Event Hidden');
});

it('allows an authenticated user to follow and unfollow an institution', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);

    $this->actingAs($user);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee(__('Ikuti'));

    expect($user->isFollowing($institution))->toBeFalse();

    Livewire::actingAs($user)
        ->test('pages.institutions.show', ['institution' => $institution])
        ->assertSet('isFollowing', false)
        ->call('toggleFollow')
        ->assertSet('isFollowing', true)
        ->call('toggleFollow')
        ->assertSet('isFollowing', false);

    expect($user->isFollowing($institution))->toBeFalse();
});

it('keeps institution detail sections revealed after following', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);
    Inspiration::factory()->locale(app()->getLocale())->create();

    Livewire::actingAs($user)
        ->test('pages.institutions.show', ['institution' => $institution])
        ->assertSee('scroll-reveal reveal-up revealed', false)
        ->assertSee('scroll-reveal reveal-right revealed', false)
        ->assertSee('scroll-reveal reveal-right revealed" x-data="{ showComicModal: false, showMediaModal: false }"', false)
        ->call('toggleFollow')
        ->assertSet('isFollowing', true)
        ->assertSee('scroll-reveal reveal-up revealed', false)
        ->assertSee('scroll-reveal reveal-right revealed', false)
        ->assertSee('scroll-reveal reveal-right revealed" x-data="{ showComicModal: false, showMediaModal: false }"', false);
});

it('redirects guest to login when trying to follow an institution', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    Livewire::test('pages.institutions.show', ['institution' => $institution])
        ->call('toggleFollow')
        ->assertRedirect(route('login', ['redirect' => route('institutions.show', $institution, absolute: false)]));
});

it('preserves the institution url in guest auth links', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'name' => 'Institusi Arah Balik',
    ]);

    $institutionUrl = route('institutions.show', $institution, absolute: false);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('href="'.route('register', ['redirect' => $institutionUrl]).'"', false)
        ->assertSee('href="'.route('login', ['redirect' => $institutionUrl]).'"', false)
        ->assertDontSee('href="'.route('register').'"', false)
        ->assertDontSee('href="'.route('login').'"', false);
});

it('does not render a breadcrumb', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'name' => 'Institusi Ujian',
    ]);

    Event::factory(2)
        ->for($institution)
        ->create([
            'status' => 'approved',
            'visibility' => EventVisibility::Public,
            'starts_at' => now()->addDays(2),
        ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertDontSee('data-ui="public-breadcrumbs"', false);
});

it('renders prayer-relative start time in institution event list', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    $event = Event::factory()
        ->for($institution)
        ->create([
            'status' => 'approved',
            'visibility' => EventVisibility::Public,
            'timezone' => 'Asia/Kuala_Lumpur',
            'starts_at' => now()->addDays(3)->setTime(9, 0)->utc(),
            'ends_at' => now()->addDays(3)->setTime(12, 40)->utc(),
            'timing_mode' => TimingMode::PrayerRelative,
            'prayer_reference' => PrayerReference::Asr,
            'prayer_offset' => PrayerOffset::Immediately,
            'prayer_display_text' => 'Selepas Asar',
            'title' => 'Kuliah Khas Timing',
        ]);

    $this->withUnencryptedCookie('user_timezone', 'Asia/Kuala_Lumpur')
        ->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSeeText('Kuliah Khas Timing')
        ->assertSeeText('Selepas Asar')
        ->assertDontSeeText('12:40 PM');
});

it('hides event card locations on the institution event list but keeps them on the majlis directory', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $venue = Venue::factory()->create(['name' => 'Dewan Utama KL']);

    $malaysia = ensureTestMalaysiaCountry();
    $geography = createTestPackageGeography('Kuala Lumpur', 'Kuala Lumpur', 'Setiawangsa', country: $malaysia);

    syncPrimaryAddressForTest($venue, [
        'state_id' => (string) $geography['state']->getKey(),
        'area_assignments' => [
            'administrative_subdivision' => (string) $geography['subdistrict']->getKey(),
        ],
        'city' => 'Setiawangsa',
        'state' => 'Kuala Lumpur',
    ]);

    Event::factory()
        ->for($institution)
        ->create([
            'status' => 'approved',
            'visibility' => EventVisibility::Public,
            'delivery_mode' => EventFormat::Physical,
            'default_venue_id' => $venue->id,
            'starts_at' => now()->addDay(),
            'title' => 'Kuliah KL',
        ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee('Kuliah KL')
        ->assertDontSee('Dewan Utama KL')
        ->assertDontSee('Setiawangsa, Kuala Lumpur');

    $this->get(route('events.index', ['search' => 'Kuliah KL']))
        ->assertSuccessful()
        ->assertSee('Dewan Utama KL')
        ->assertSee('Setiawangsa, Kuala Lumpur')
        ->assertDontSee('Dewan Utama KL • Setiawangsa, Kuala Lumpur')
        ->assertDontSee('Kuala Lumpur, Kuala Lumpur')
        ->assertDontSee('Dewan Utama KL • Negeri: - • Daerah: Kuala Lumpur • Bandar / Mukim / Zon: -')
        ->assertDontSee('Dewan Utama KL • Negeri: Kuala Lumpur • Daerah: Kuala Lumpur');
});

it('passes the typed institution metadata shape from the show page follow', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);
    $received = null;

    $tracking = Mockery::mock(ShareTrackingContract::class);
    $tracking->shouldReceive('recordOutcome')
        ->once()
        ->withArgs(function (mixed ...$arguments) use (&$received): bool {
            $received = $arguments[5];

            return true;
        })
        ->andReturnNull();

    $this->app->instance(ShareTrackingContract::class, $tracking);

    Livewire::actingAs($user)
        ->test('pages.institutions.show', ['institution' => $institution])
        ->call('toggleFollow')
        ->assertSet('isFollowing', true);

    expect($received)->toBe(['institution_id' => $institution->getKey()]);
});

it('denies institution Livewire actions after public visibility is revoked', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $component = Livewire::test('pages.institutions.show', ['institution' => $institution])->assertStatus(200);

    $institution->updateQuietly(['status' => 'rejected']);

    $component->call('loadMoreUpcoming')->assertStatus(404);
});

it('reads engagement only for the visible institution schedule cards', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $viewer = User::factory()->create();
    $events = collect([2, 3])->map(fn (int $days): Event => Event::factory()->create([
        'institution_id' => $institution->getKey(),
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays($days),
    ]));
    $visibleId = (string) $events->first()->getKey();

    $this->mock(EventEngagement::class, function (MockInterface $mock) use ($viewer, $visibleId): void {
        $mock->shouldReceive('savedEventIdsFor')->once()
            ->with((string) $viewer->getKey(), [$visibleId])
            ->andReturn([$visibleId]);
        $mock->shouldReceive('goingEventIdsFor')->once()
            ->with((string) $viewer->getKey(), [$visibleId])
            ->andReturn([]);
    });

    $page = app(EventSchedulePageData::class)->forInstitution(
        (string) $institution->getKey(),
        1,
        1,
        viewerId: (string) $viewer->getKey(),
    );

    expect($page['upcoming_total'])->toBe(2)
        ->and($page['upcoming'])->toHaveCount(1)
        ->and($page['upcoming'][0]->eventId)->toBe($visibleId);
});
