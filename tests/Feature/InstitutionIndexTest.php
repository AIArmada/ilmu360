<?php

use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaRelationship;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaStateLink;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use AIArmada\Events\Features\Catalog\Actions\CreateEventOccurrenceAction;
use App\Features\Contributions\Actions\EnsureUniqueContributionCreateAction;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SubmitInstitution;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Api\Enums\InstitutionNameType;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

use function Pest\Laravel\get;

function fakeVerifiedInstitutionIndexPlace(string $placeId): void
{
    config()->set('services.google.maps_api_key', 'test-maps-key');
    config()->set('services.google.places_enabled', true);
    config()->set('services.google.place_link_resolution_enabled', true);
    config()->set('services.google.places_server_api_key', 'test-server-key');

    Http::fake([
        "https://places.googleapis.com/v1/places/{$placeId}" => Http::response([
            'id' => $placeId,
            'name' => "places/{$placeId}",
            'displayName' => ['text' => 'Masjid Ujian Maps'],
            'primaryType' => 'mosque',
            'formattedAddress' => 'Jalan Ujian, 40000 Shah Alam, Selangor, Malaysia',
            'addressComponents' => [
                ['longText' => 'Malaysia', 'shortText' => 'MY', 'types' => ['country', 'political']],
            ],
            'location' => ['latitude' => 3.139, 'longitude' => 101.6869],
            'googleMapsUri' => "https://www.google.com/maps/place/?q=place_id:{$placeId}",
        ], 200),
    ]);
}

it('renders translated hero and search copy on institution index', function () {
    app()->setLocale('ms');

    get('/institusi')
        ->assertSuccessful()
        ->assertSee(__('Centers of'))
        ->assertSee(__('Knowledge & Community'))
        ->assertSee(__('Search institutions...'));
});

it('shows an icon clear button when the institution search has a query', function () {
    get('/institusi?search='.urlencode('bitu'))
        ->assertSuccessful()
        ->assertSee('aria-label="Clear search"', false)
        ->assertSee('M6 6l8 8M14 6l-8 8', false);
});

it('keeps the default country neutral and the filter copy minimal', function () {
    get('/institusi')
        ->assertSuccessful()
        ->assertSee('institution-search-hint', false)
        ->assertDontSee(__('Narrow the directory by area.'))
        ->assertDontSee(__('Start with a state or city to narrow the results.'))
        ->assertDontSee(__('Clear Location Scope'));
});

it('renders translated no-result copy on institution index', function () {
    app()->setLocale('ms');

    get('/institusi?search=zzzzzzzzz')
        ->assertSuccessful()
        ->assertSee(__('No institutions found'))
        ->assertSee(__('We couldn\'t find any institutions matching your search.'));
});

it('lists pending institutions without an unverified badge and includes them in search', function () {
    $institution = Institution::factory()->create([
        'name' => 'Institusi Menunggu Semakan',
        'status' => 'pending',
    ]);

    get('/institusi')
        ->assertSuccessful()
        ->assertSee('Institusi Menunggu Semakan')
        ->assertDontSee('Belum disahkan');

    Livewire::test('pages.institutions.index', ['search' => 'Institusi Menunggu Semakan'])
        ->assertSee('Institusi Menunggu Semakan');
});

it('keeps the institution card majlis counter in the footer row without a view details label', function () {
    Institution::factory()->create([
        'name' => 'Institusi Kad Tanpa Butiran',
        'status' => 'verified',
    ]);

    get('/institusi?search='.urlencode('Institusi Kad Tanpa Butiran'))
        ->assertSuccessful()
        ->assertSee('Institusi Kad Tanpa Butiran')
        ->assertSee('institution-card-media aspect-video', false)
        ->assertSee('border-t border-slate-100 px-6 pb-6 pt-5', false)
        ->assertSee('flex items-center justify-between gap-3', false)
        ->assertDontSee(__('View Details'));
});

it('renders the institution logo fallback image on cards when no cover exists', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = Institution::factory()->create([
        'name' => 'Institusi Logo Kad',
        'status' => 'verified',
    ]);

    $institution->addMedia(UploadedFile::fake()->image('logo.png', 400, 400))
        ->toMediaCollection('logo');

    get('/institusi?search='.urlencode('Institusi Logo Kad'))
        ->assertSuccessful()
        ->assertSee($institution->public_image_url, false);
});

it('redirects guests to login when opening add institution form', function () {
    get(route('contributions.submit-institution'))
        ->assertRedirect(route('login'));
});

it('allows users to submit a missing institution from institution index with pending status', function () {
    ensureTestMalaysiaCountry();
    fakeVerifiedInstitutionIndexPlace('place_123');

    $user = User::factory()->create();
    $institutionName = 'Institusi Cadangan Baru';

    Livewire::actingAs($user)
        ->test(SubmitInstitution::class)
        ->call('applyPlaceSelection', 'data.address', ['placeId' => 'place_123'])
        ->set('data.name', $institutionName)
        ->set('data.type', 'masjid')
        ->call('submit')
        ->assertRedirect(route('contributions.submission-success', ['subjectType' => ContributionSubjectType::Institution->publicRouteSegment()]))
        ->assertHasNoErrors();

    expect(session('contribution_submission_name'))->toBe($institutionName);

    $institution = Institution::query()
        ->with('addresses')
        ->where('name', $institutionName)
        ->first();

    expect($institution)->not->toBeNull()
        ->and($institution?->status)->toBe(InstitutionStatus::Pending)
        ->and($institution?->primaryAddress()?->google_maps_url)->toBe('https://www.google.com/maps/search/?api=1&query=3.139%2C101.6869&query_place_id=place_123')
        ->and($institution?->primaryAddress()?->google_place_id)->toBe('place_123')
        ->and(abs(((float) $institution?->primaryAddress()?->latitude) - 3.1390))->toBeLessThan(0.000001)
        ->and(abs(((float) $institution?->primaryAddress()?->longitude) - 101.6869))->toBeLessThan(0.000001);
});

it('rejects duplicate institution submissions when name and locality all match', function () {
    $user = User::factory()->create();
    $geo = createTestPackageGeography(
        'Negeri Ujian Pendua Institusi',
        'Daerah Ujian Pendua Institusi',
        'Mukim Ujian Pendua Institusi',
    );

    $institution = Institution::factory()->create([
        'name' => 'Masjid Al-Huda Pendua',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($institution, $geo['address']);
    fakeVerifiedInstitutionIndexPlace('place_duplicate_institution');

    Livewire::actingAs($user)
        ->test(SubmitInstitution::class)
        ->call('applyPlaceSelection', 'data.address', ['placeId' => 'place_duplicate_institution'])
        ->set('data.name', 'Masjid   Al-Huda   Pendua')
        ->set('data.type', 'masjid')
        ->set('data.address.country_id', $geo['address']['country_id'])
        ->set('data.address.state_id', $geo['address']['state_id'])
        ->set('data.address.area_assignments.administrative_district', $geo['address']['area_assignments']['administrative_district'])
        ->set('data.address.area_assignments.administrative_subdivision', $geo['address']['area_assignments']['administrative_subdivision'])
        ->call('submit')
        ->assertHasErrors(['data.name']);

    expect(Institution::query()->where('name', 'Masjid Al-Huda Pendua')->count())->toBe(1)
        ->and(ContributionRequest::query()->count())->toBe(0);
});

it('rejects a differently named pending institution with the same CID from a feature identifier', function () {
    $geo = createTestPackageGeography(
        'Negeri Ujian CID',
        'Daerah Ujian CID',
        'Mukim Ujian CID',
    );
    $existing = Institution::factory()->create([
        'name' => 'Nama lama dari Google Maps',
        'status' => InstitutionStatus::Pending,
    ]);
    syncPrimaryAddressForTest($existing, [
        ...$geo['address'],
        'line1' => 'Jalan Ujian CID',
        'google_maps_url' => 'https://www.google.com/maps/place/?cid=18446744073709551615',
    ]);

    expect(fn () => EnsureUniqueContributionCreateAction::run(ContributionSubjectType::Institution, [
        'name' => 'Completely different institution name',
        'address' => [
            'google_feature_id' => '0x808f778c55555555:0xffffffffffffffff',
        ],
    ]))->toThrow(ValidationException::class)
        ->and(Institution::query()->count())->toBe(1);
});

it('uses the Google Place ID when a CID is unavailable', function () {
    $geo = createTestPackageGeography(
        'Negeri Ujian Place ID',
        'Daerah Ujian Place ID',
        'Mukim Ujian Place ID',
    );
    $existing = Institution::factory()->create([
        'name' => 'Nama lain tanpa CID',
        'status' => InstitutionStatus::Verified,
    ]);
    syncPrimaryAddressForTest($existing, [
        ...$geo['address'],
        'line1' => 'Jalan Ujian Place ID',
        'google_place_id' => 'ChIJ_verified_place_without_cid',
    ]);

    expect(fn () => EnsureUniqueContributionCreateAction::run(ContributionSubjectType::Institution, [
        'name' => 'Another unrelated name',
        'address' => [
            'google_place_id' => mb_strtolower('ChIJ_verified_place_without_cid'),
        ],
    ]))->not->toThrow(ValidationException::class)
        ->and(fn () => EnsureUniqueContributionCreateAction::run(ContributionSubjectType::Institution, [
            'name' => 'Another unrelated name',
            'address' => [
                'google_place_id' => 'ChIJ_verified_place_without_cid',
            ],
        ]))->toThrow(ValidationException::class);
});

it('supports fuzzy search with minor institution name typos', function () {
    Institution::factory()->create([
        'name' => 'Masjid Al Hidayah',
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Pusat Pengajian An-Nur',
        'status' => 'verified',
    ]);

    get('/institusi?search=Hidayh')
        ->assertSuccessful()
        ->assertSee('Masjid Al Hidayah')
        ->assertDontSee('Pusat Pengajian An-Nur');
});

it('shows the empty state when institution search only has unrelated fuzzy candidates', function () {
    Institution::factory()->create([
        'name' => 'Masjid Al Syariff',
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Masjid As Shariff',
        'status' => 'verified',
    ]);

    get('/institusi?search=saiffil')
        ->assertSuccessful()
        ->assertSee(__('No institutions found'))
        ->assertSee(__('We couldn\'t find any institutions matching your search.'))
        ->assertDontSee('Masjid Al Syariff')
        ->assertDontSee('Masjid As Shariff')
        ->assertDontSee('Jumlah institusi:');
});

it('matches institution alternative names on the institution index search', function () {
    $institution = Institution::factory()
        ->create([
            'name' => 'Masjid Sultan Salahuddin Abdul Aziz Shah',
            'status' => 'verified',
        ]);

    $institution->names()->create([
        'name_type' => InstitutionNameType::Nickname,
        'full_name' => 'Masjid Biru',
        'language_code' => 'ms',
        'is_primary' => true,
    ]);

    Institution::factory()->create([
        'name' => 'Masjid Negara',
        'status' => 'verified',
    ]);

    get('/institusi?search=Masjid+Biru')
        ->assertSuccessful()
        ->assertSee('Masjid Sultan Salahuddin Abdul Aziz Shah')
        ->assertDontSee('Masjid Negara');
});

it('keeps multi-word search strict to phrase-relevant institutions', function () {
    Institution::factory()->create([
        'name' => 'Masjid Besi Putrajaya',
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Masjid Al Hidayah',
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Pusat Komuniti Besi',
        'status' => 'verified',
    ]);

    get('/institusi?search=masjid+besi')
        ->assertSuccessful()
        ->assertSee('Masjid Besi Putrajaya')
        ->assertDontSee('Masjid Al Hidayah')
        ->assertDontSee('Pusat Komuniti Besi');
});

it('paginates a short direct institution search page without a separate count or window aggregate', function () {
    $institutionName = 'Institution Search '.fake()->unique()->numerify('#####');
    $geo = createTestPackageGeography('Selangor Window', 'Petaling Window', 'Subang Window');

    $institution = Institution::factory()->create([
        'name' => $institutionName,
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($institution, $geo['address']);

    DB::enableQueryLog();

    Livewire::test('pages.institutions.index', [
        'search' => $institutionName,
        'country' => $geo['country']->slug ?? 'malaysia',
        'state' => $geo['state']->slug,
    ])
        ->assertSee($institutionName);

    $queries = collect(DB::getQueryLog())->pluck('query');

    expect($queries->filter(
        static fn (string $query): bool => str_contains($query, 'count(*) as "aggregate"'),
    ))->toBeEmpty();

    $paginatedQueries = $queries->filter(
        static fn (string $query): bool => str_contains($query, 'from "institutions"') && preg_match('/limit (?:[1-9]|1[0-2])(?: offset 0)?$/', $query) === 1,
    );

    expect($paginatedQueries->count())->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(2)
        ->and($queries->filter(
            static fn (string $query): bool => str_contains($query, 'count(*) over ()'),
        ))->toBeEmpty()
        ->and($queries->filter(
            static fn (string $query): bool => str_contains($query, 'select "institutions"."id" from'),
        ))->toBeEmpty()
        ->and($paginatedQueries->every(
            static fn (string $query): bool => str_contains($query, 'like'),
        ))->toBeTrue();
});

it('shows location hierarchy values without labels on institution cards', function () {
    $geo = createTestPackageGeography('Selangor', 'Petaling', 'Shah Alam');

    $institution = Institution::factory()->create([
        'name' => 'Masjid Al Hidayah',
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($institution, $geo['address']);

    get('/institusi?search=Hidayah')
        ->assertSuccessful()
        ->assertSee('Shah Alam, Petaling, Selangor')
        ->assertDontSee(__('Negeri').':')
        ->assertDontSee(__('Daerah').':')
        ->assertDontSee(__('Bandar / Mukim / Zon').':');
});

it('deduplicates matching district and subdistrict labels on institution cards', function () {
    $geo = createTestPackageGeography('Pahang', 'Temerloh', 'Temerloh');

    $institution = Institution::factory()->create([
        'name' => 'Masjid Temerloh',
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($institution, $geo['address']);

    get('/institusi?search=Temerloh')
        ->assertSuccessful()
        ->assertSee('Temerloh, Pahang')
        ->assertDontSee('Temerloh, Temerloh, Pahang');
});

it('defaults the institution location scope to the application country', function () {
    get('/institusi')
        ->assertSuccessful()
        ->assertSee('id="institution-country-filter"', false)
        ->assertSee(__('All countries'));

    Livewire::test('pages.institutions.index')
        ->assertSet('country', 'malaysia');
});

it('follows the Malaysia geography cascade without exposing a city filter', function () {
    $geo = createTestPackageGeography('Selangor Cascade', 'Petaling Cascade', 'Subang Cascade');

    Livewire::test('pages.institutions.index')
        ->assertDontSee('institution-city-filter', false)
        ->set('state', 'selangor-cascade')
        ->assertSee('institution-district-filter', false)
        ->assertDontSee('institution-subdistrict-filter', false)
        ->assertSet('areas.administrative_district', null)
        ->set('areas.administrative_district', (string) $geo['district']->slug)
        ->assertSee('institution-subdistrict-filter', false)
        ->assertSet('areas.administrative_subdivision', null)
        ->assertDontSee('institution-city-filter', false);
});

it('filters institutions by country', function () {
    $malaysia = ensureTestMalaysiaCountry();
    $indonesia = ensureTestAddressCountry(
        iso2: 'ID',
        name: 'Indonesia',
        iso3: 'IDN',
        timezones: ['Asia/Jakarta'],
        phoneCode: '62',
    );

    $malaysiaInstitution = Institution::factory()->create([
        'name' => 'Institusi Malaysia',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($malaysiaInstitution, [
        'country_id' => (string) $malaysia->getKey(),
    ]);

    $indonesiaInstitution = Institution::factory()->create([
        'name' => 'Institusi Indonesia',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($indonesiaInstitution, [
        'country_id' => (string) $indonesia->getKey(),
    ]);

    get('/institusi?country=malaysia')
        ->assertSuccessful()
        ->assertSee('Institusi Malaysia')
        ->assertDontSee('Institusi Indonesia');
});

it('filters the institution directory to followed institutions', function () {
    $user = User::factory()->create();
    $followedInstitution = Institution::factory()->create([
        'name' => 'Institusi Diikuti Filter',
        'status' => 'verified',
    ]);
    $otherInstitution = Institution::factory()->create([
        'name' => 'Institusi Lain Filter',
        'status' => 'verified',
    ]);

    $user->follow($followedInstitution);

    $this->actingAs($user);

    get('/institusi?followed_only=1')
        ->assertSuccessful()
        ->assertSee('Institusi Diikuti Filter')
        ->assertDontSee('Institusi Lain Filter')
        ->assertSee('data-followed-filter', false);
});

it('filters the directory to followed institutions', function () {
    $user = User::factory()->create();

    $followedInstitution = Institution::factory()->create([
        'name' => 'Institusi Diikuti Toggle',
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Institusi Lain Toggle',
        'status' => 'verified',
    ]);

    $user->follow($followedInstitution);

    Livewire::actingAs($user)
        ->test('pages.institutions.index')
        ->call('toggleFollowedOnly')
        ->assertSet('followed_only', true)
        ->assertSee('Institusi Diikuti Toggle')
        ->assertDontSee('Institusi Lain Toggle');
});

it('does not infer the institution country from an unencrypted browser timezone cookie', function () {
    Livewire::withCookie('user_timezone', 'Asia/Jakarta')
        ->test('pages.institutions.index')
        ->assertSet('country', 'malaysia')
        ->assertSet('state', null)
        ->assertSet('city', null)
        ->assertSet('district', null)
        ->assertSet('subdivision', null);
});

it('allows the institution directory to clear the country scope for international search', function () {
    Livewire::test('pages.institutions.index')
        ->call('clearFilters')
        ->assertSet('country', null)
        ->assertSet('state', null)
        ->assertSet('city', null)
        ->assertSet('district', null)
        ->assertSet('subdivision', null)
        ->assertDontSee('institution-state-filter')
        ->assertDontSee('institution-city-filter')
        ->assertDontSee('institution-district-filter')
        ->assertDontSee('institution-subdistrict-filter');
});

it('filters institutions by the package city level', function () {
    $geo = createTestPackageGeography('Negeri City Filter', 'Daerah City Filter', 'Mukim City Filter', 'Bandar City Filter');

    $matching = Institution::factory()->create([
        'name' => 'Institusi Bandar City Filter',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($matching, $geo['address']);

    $other = Institution::factory()->create([
        'name' => 'Institusi Negeri City Filter',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($other, [
        ...$geo['address'],
        'city_id' => null,
        'city' => null,
    ]);

    get('/institusi?country=malaysia&state=negeri-city-filter&city=bandar-city-filter')
        ->assertSuccessful()
        ->assertSee('Institusi Bandar City Filter')
        ->assertDontSee('Institusi Negeri City Filter');
});

it('filters institutions by negeri, daerah, and subdistrict scopes', function () {
    $geoA = createTestPackageGeography('Selangor Scope A', 'Daerah Ujian A', 'Mukim Ujian A');
    $districtA2 = createTestAddressArea('Daerah Ujian A2', 2, parent: $geoA['area_tree_root'], country: $geoA['country']);
    $subdistrictA2 = createTestAddressArea('Mukim Ujian A2', 3, parent: $districtA2, country: $geoA['country']);
    $geoB = createTestPackageGeography('Negeri Ujian B', 'Daerah Ujian B', 'Mukim Ujian B');

    $institutionA = Institution::factory()->create([
        'name' => 'Institusi Scope A',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($institutionA, $geoA['address']);

    $institutionA2 = Institution::factory()->create([
        'name' => 'Institusi Scope A2',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($institutionA2, [
        ...$geoA['address'],
        'area_assignments' => [
            ...$geoA['address']['area_assignments'],
            'administrative_district' => (string) $districtA2->getKey(),
            'administrative_subdivision' => (string) $subdistrictA2->getKey(),
        ],
    ]);

    $institutionB = Institution::factory()->create([
        'name' => 'Institusi Scope B',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($institutionB, $geoB['address']);

    get('/institusi?country=malaysia&state=selangor-scope-a')
        ->assertSuccessful()
        ->assertSee('Institusi Scope A')
        ->assertSee('Institusi Scope A2')
        ->assertDontSee('Institusi Scope B');

    get('/institusi?country=malaysia&state=selangor-scope-a&areas[administrative_district]='.$geoA['district']->slug)
        ->assertSuccessful()
        ->assertSee('Institusi Scope A')
        ->assertDontSee('Institusi Scope A2')
        ->assertDontSee('Institusi Scope B');

    get('/institusi?country=malaysia&state=selangor-scope-a&areas[administrative_district]='.$geoA['district']->slug.'&areas[administrative_subdivision]='.$geoA['subdistrict']->slug)
        ->assertSuccessful()
        ->assertSee('Institusi Scope A')
        ->assertDontSee('Institusi Scope A2')
        ->assertDontSee('Institusi Scope B');
});

it('counts approved and pending public upcoming events on institution cards', function () {
    $institution = Institution::factory()->create([
        'name' => 'Institusi Kiraan Acara',
        'slug' => 'institusi-kiraan-acara',
        'status' => 'verified',
    ]);

    Event::factory()->for($institution)->create([
        'title' => 'Approved Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(1),
        'published_at' => now(),
    ]);

    Event::factory()->for($institution)->create([
        'title' => 'Pending Event',
        'status' => 'pending',
        'visibility' => 'public',
        'starts_at' => now()->addDays(1),
        // Public listing counts use published_at.
        'published_at' => now(),
    ]);

    Event::factory()->for($institution)->create([
        'title' => 'Past Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->subDay(),
        'published_at' => now()->subDays(2),
    ]);

    get('/institusi?search=Kiraan')
        ->assertSuccessful()
        ->assertSee('Institusi Kiraan Acara')
        ->assertSee('2 '.__('Upcoming Events'))
        ->assertDontSee('3 '.__('Upcoming Events'));
});

it('counts occurrences as majlis and nests sessions inside the institution card', function () {
    $institution = Institution::factory()->create([
        'name' => 'Institusi Kiraan Sesi',
        'slug' => 'institusi-kiraan-sesi',
        'status' => 'verified',
    ]);

    $multiSessionEvent = Event::factory()->for($institution)->create([
        'title' => 'Event With Sessions',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDay(),
        'published_at' => now(),
    ]);

    $occurrence = $multiSessionEvent->occurrences()->firstOrFail();

    foreach (['Sesi Pagi', 'Sesi Petang'] as $index => $sessionTitle) {
        $occurrence->sessions()->create([
            'event_id' => $multiSessionEvent->getKey(),
            'title' => $sessionTitle,
            'slug' => 'sesi-'.$index,
            'starts_at' => now()->addDay()->addHours($index + 1),
            'ends_at' => now()->addDay()->addHours($index + 2),
            'timezone' => 'Asia/Kuala_Lumpur',
            'status' => 'scheduled',
            'visibility' => 'public',
            'delivery_mode' => 'in_person',
        ]);
    }

    Event::factory()->for($institution)->create([
        'title' => 'Single Majlis Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDay(),
        'published_at' => now(),
    ]);

    get('/institusi?search=Kiraan Sesi')
        ->assertSuccessful()
        ->assertSee('Institusi Kiraan Sesi')
        ->assertSee('2 '.__('Upcoming Events'))
        ->assertDontSee('3 '.__('Upcoming Events'));

    get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSeeHtml('data-testid="hero-upcoming-total">2</p>')
        ->assertSee('Sesi Pagi')
        ->assertSee('Sesi Petang')
        ->assertSeeHtml('data-testid="event-card-sessions"')
        ->assertDontSee('upcoming-session-', false)
        ->assertDontSeeHtml('data-testid="hero-upcoming-total">3</p>');
});

it('uses postal locality children for federal territory directory filters', function () {
    $country = ensureTestMalaysiaCountry();
    $stateName = 'WP Putrajaya Directory Filter';
    $state = State::query()->create([
        'country_id' => (string) $country->getKey(),
        'name' => $stateName,
        'code' => '16',
    ]);
    $root = createTestAddressArea($stateName, 1, country: $country, type: 'wilayah_persekutuan');

    AddressAreaStateLink::query()->create([
        'address_area_id' => $root->getKey(),
        'state_id' => $state->getKey(),
        'hierarchy_type' => 'postal',
    ]);

    $firstPrecinct = AddressArea::query()->create([
        'country_id' => $country->getKey(),
        'country_code' => 'MY',
        'parent_id' => $root->getKey(),
        'type' => 'precinct',
        'level' => 2,
        'name' => 'Presint 1',
        'slug' => 'presint-1',
        'source' => 'tests',
        'source_id' => (string) Str::ulid(),
        'parent_source_id' => $root->source_id,
    ]);
    $secondPrecinct = AddressArea::query()->create([
        'country_id' => $country->getKey(),
        'country_code' => 'MY',
        'parent_id' => $root->getKey(),
        'type' => 'precinct',
        'level' => 2,
        'name' => 'Presint 2',
        'slug' => 'presint-2',
        'source' => 'tests',
        'source_id' => (string) Str::ulid(),
        'parent_source_id' => $root->source_id,
    ]);

    foreach ([$firstPrecinct, $secondPrecinct] as $precinct) {
        AddressAreaRelationship::query()->create([
            'parent_address_area_id' => $root->getKey(),
            'child_address_area_id' => $precinct->getKey(),
            'relationship_type' => 'contains',
            'hierarchy_type' => 'postal',
            'source' => 'tests',
        ]);
    }

    $matching = Institution::factory()->create([
        'name' => 'Masjid Al Hidayah Presint 1',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($matching, [
        'country_id' => (string) $country->getKey(),
        'state_id' => (string) $state->getKey(),
        'state' => $stateName,
        'area_assignments' => ['postal_locality' => (string) $firstPrecinct->getKey()],
    ]);

    $other = Institution::factory()->create([
        'name' => 'Masjid Al Hidayah Presint 2',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($other, [
        'country_id' => (string) $country->getKey(),
        'state_id' => (string) $state->getKey(),
        'state' => $stateName,
        'area_assignments' => ['postal_locality' => (string) $secondPrecinct->getKey()],
    ]);

    Livewire::test('pages.institutions.index', [
        'country' => 'malaysia',
        'state' => Str::slug($stateName),
    ])
        ->assertSee('institution-locality-filter', false)
        ->assertDontSee('institution-city-filter', false)
        ->assertSee('Presint 1')
        ->assertSee('Presint 2');

    get('/institusi?country=malaysia&state='.Str::slug($stateName).'&locality=presint-1')
        ->assertSuccessful()
        ->assertSee('Masjid Al Hidayah Presint 1')
        ->assertDontSee('Masjid Al Hidayah Presint 2');

    get('/institusi?country=malaysia&state='.Str::slug($stateName).'&locality=presint-1&search='.urlencode('Masjid Al Hidayah Presint 1'))
        ->assertSuccessful()
        ->assertSee('Masjid Al Hidayah Presint 1')
        ->assertDontSee('Masjid Al Hidayah Presint 2');

    get('/institusi?country=malaysia&state='.Str::slug($stateName).'&locality=presint-1&search=Hidayh')
        ->assertSuccessful()
        ->assertSee('Masjid Al Hidayah Presint 1')
        ->assertDontSee('Masjid Al Hidayah Presint 2');

    Livewire::test('pages.institutions.index', [
        'country' => 'malaysia',
        'state' => Str::slug($stateName),
    ])
        ->set('locality', 'presint-1')
        ->assertSet('locality', 'presint-1')
        ->assertSee('Masjid Al Hidayah Presint 1')
        ->assertDontSee('Masjid Al Hidayah Presint 2');
});

it('auto-selects a single postal locality child', function () {
    $country = ensureTestMalaysiaCountry();
    $stateName = 'WP Labuan Singleton Filter';
    $state = State::query()->create([
        'country_id' => (string) $country->getKey(),
        'name' => $stateName,
        'code' => '15',
    ]);
    $root = createTestAddressArea($stateName, 1, country: $country, type: 'wilayah_persekutuan');

    AddressAreaStateLink::query()->create([
        'address_area_id' => $root->getKey(),
        'state_id' => $state->getKey(),
        'hierarchy_type' => 'postal',
    ]);

    $locality = AddressArea::query()->create([
        'country_id' => $country->getKey(),
        'country_code' => 'MY',
        'parent_id' => $root->getKey(),
        'type' => 'locality',
        'level' => 2,
        'name' => 'Settlement A',
        'slug' => 'settlement-a',
        'source' => 'tests',
        'source_id' => (string) Str::ulid(),
        'parent_source_id' => $root->source_id,
    ]);

    AddressAreaRelationship::query()->create([
        'parent_address_area_id' => $root->getKey(),
        'child_address_area_id' => $locality->getKey(),
        'relationship_type' => 'contains',
        'hierarchy_type' => 'postal',
        'source' => 'tests',
    ]);

    Livewire::test('pages.institutions.index', [
        'country' => 'malaysia',
        'state' => Str::slug($stateName),
    ])
        ->assertSet('locality', 'settlement-a')
        ->assertSet('city', null)
        ->assertSee('Settlement A');
});

it('shows the nearest upcoming public majlis on state-filtered cards with one batched lookup', function () {
    $geo = createTestPackageGeography('Johor Ujian Terdekat', 'Daerah Ujian Terdekat', 'Mukim Ujian Terdekat');

    $institution = Institution::factory()->create([
        'name' => 'Institusi Majlis Negeri Terdekat',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($institution, $geo['address']);

    Event::factory()->for($institution)->create([
        'title' => 'Majlis Negeri Lebih Lewat',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(7),
        'published_at' => now(),
    ]);

    $nearestEvent = Event::factory()->for($institution)->create([
        'title' => 'Majlis Negeri Terdekat',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
        'published_at' => now(),
    ]);

    DB::enableQueryLog();

    get('/institusi?state=johor-ujian-terdekat')
        ->assertSuccessful()
        ->assertSee('Institusi Majlis Negeri Terdekat')
        ->assertSee('2 '.__('Upcoming Events'))
        ->assertSee('data-next-event', false)
        ->assertSee('href="'.route('events.show', $nearestEvent).'"', false)
        ->assertSee('Majlis Negeri Terdekat')
        ->assertDontSee('Majlis Negeri Lebih Lewat');

    $queries = collect(DB::getQueryLog())->pluck('query');

    $listingQueries = $queries->filter(
        static fn (string $query): bool => str_contains($query, 'from "institutions"'),
    );

    expect($listingQueries->count())->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(2);

    $listingSql = $listingQueries->implode("\n");

    expect($listingSql)->toEndWith('limit 12')
        ->and(substr_count($listingSql, 'union all'))->toBe(1)
        ->and(substr_count($listingSql, 'limit 12'))->toBe(3)
        ->and($listingSql)->not->toContain('count(*) over ()')
        ->and($listingSql)->not->toContain('as "next_event_id"')
        ->and($listingSql)->not->toContain('as "next_event_slug"')
        ->and($listingSql)->not->toContain('as "next_event_title"')
        ->and($listingSql)->not->toContain('as "next_event_starts_at"')
        ->and($listingSql)->not->toContain('as "events_count"')
        ->and($queries->filter(static fn (string $query): bool => str_contains($query, 'from "institutions"')
        && str_contains($query, 'count(*) as "aggregate"')))->toBeEmpty();

    $factsQueries = $queries->filter(
        static fn (string $query): bool => str_contains($query, 'event_occurrences')
            && str_contains($query, 'row_number() over')
            && str_contains($query, 'count(*) over'),
    );

    expect($factsQueries)->toHaveCount(1);
});

it('shows the earliest public occurrence on institution next-event cards', function (): void {
    $institution = Institution::factory()->create([
        'name' => 'Institusi Majlis Awam',
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Awam Terdekat',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(9),
    ]);
    $publicOccurrence = $event->occurrences()->firstOrFail();
    $privateOccurrence = app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Private Earlier Day',
        'starts_at' => now()->addDays(2),
        'status' => 'draft',
        'visibility' => 'private',
    ]);

    $html = (string) get('/institusi')->assertSuccessful()->getContent();
    preg_match(
        '/<article[^>]*wire:key="institution-'.preg_quote((string) $institution->getKey(), '/').'".*?<\/article>/s',
        $html,
        $card,
    );
    $publicDate = UserDateTimeFormatter::translatedFormat($publicOccurrence->starts_at, 'j M');
    $privateDate = UserDateTimeFormatter::translatedFormat($privateOccurrence->starts_at, 'j M');

    expect($card[0] ?? null)->not->toBeNull()
        ->toContain('data-next-event')
        ->toContain($publicDate)
        ->toContain('Majlis Awam Terdekat')
        ->not->toContain($privateDate);
});

it('does not show a next-event card when only private future occurrences exist', function (): void {
    $institution = Institution::factory()->create([
        'name' => 'Institusi Tiada Majlis Awam',
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Lama Awam',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDays(10),
        'starts_at' => now()->subDay(),
    ]);
    app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Private Future Day',
        'starts_at' => now()->addDay(),
        'status' => 'draft',
        'visibility' => 'private',
    ]);

    $html = (string) get('/institusi')->assertSuccessful()->getContent();
    preg_match(
        '/<article[^>]*wire:key="institution-'.preg_quote((string) $institution->getKey(), '/').'".*?<\/article>/s',
        $html,
        $card,
    );

    expect($card[0] ?? null)->not->toBeNull()
        ->toContain('0 '.__('Upcoming Events'))
        ->not->toContain('data-next-event');
});

it('issues single like predicates per bounded rotation branch for single-word institution search', function () {
    Institution::factory()->create([
        'name' => 'Masjid Shah Alam Ujian',
        'status' => 'verified',
    ]);

    DB::enableQueryLog();

    get('/institusi?search=shah')
        ->assertSuccessful()
        ->assertSee('Masjid Shah Alam Ujian');

    $searchQueries = collect(DB::getQueryLog())->pluck('query')->filter(
        static fn (string $query): bool => str_contains($query, 'from "institutions"')
            && str_contains($query, 'like'),
    );

    expect($searchQueries->count())->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(2);

    foreach ($searchQueries as $searchSql) {
        $branches = explode(' union all ', $searchSql);

        expect($branches)->toHaveCount(2)
            ->and(substr_count($searchSql, 'limit 12'))->toBe(3);

        foreach ($branches as $branch) {
            expect(preg_match_all('/"institutions"\."name"(?:\s*::\s*text)?\s+(?:i?like)\s/i', $branch))->toBe(1)
                ->and(preg_match_all('/"full_name"(?:\s*::\s*text)?\s+(?:i?like)\s/i', $branch))->toBe(1);
        }
    }
});

it('ignores unknown location slugs instead of failing', function () {
    $geo = createTestPackageGeography('Selangor Sah', 'Daerah Sah', 'Mukim Sah');

    $institution = Institution::factory()->create([
        'name' => 'Institusi Slug Sah',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($institution, $geo['address']);

    get('/institusi?country=malaysia&state=negeri-tidak-wujud')
        ->assertSuccessful()
        ->assertSee('Institusi Slug Sah')
        ->assertDontSee(__('Clear Location Scope'));
});

it('filters the directory when the country changes', function () {
    Livewire::test('pages.institutions.index')
        ->set('country', 'singapore')
        ->assertSet('country', 'singapore')
        ->assertSet('state', null)
        ->assertSet('city', null)
        ->assertSet('locality', null)
        ->assertSet('district', null)
        ->assertSet('subdivision', null)
        ->assertSet('areas', []);
});

it('clears all directory filters', function () {
    Livewire::test('pages.institutions.index', ['country' => 'malaysia', 'search' => 'Masjid'])
        ->call('clearFilters')
        ->assertSet('search', null)
        ->assertSet('country', null)
        ->assertSet('state', null)
        ->assertSet('city', null)
        ->assertSet('locality', null)
        ->assertSet('district', null)
        ->assertSet('subdivision', null)
        ->assertSet('areas', [])
        ->assertSet('followed_only', null);
});

it('shows a trust badge only on verified institusi cards', function () {
    Institution::factory()->create(['name' => 'Profil Sah', 'status' => 'verified']);
    Institution::factory()->create(['name' => 'Profil Semakan', 'status' => 'pending']);

    $response = get('/institusi')->assertSuccessful()->assertSee('Profil Sah')->assertSee('Profil Semakan');

    expect(substr_count($response->getContent(), 'data-testid="verified-badge"'))->toBe(1);
});

it('does not duplicate the page query in institution pagination links', function () {
    foreach (range(1, 13) as $index) {
        Institution::factory()->create([
            'name' => sprintf('Masjid Halaman %02d', $index),
            'status' => 'verified',
        ]);
    }

    $component = Livewire::withQueryParams(['page' => 1])
        ->test('pages.institutions.index');

    $paginator = $component->instance()->institutions;

    expect($paginator->url(2))
        ->toContain('page=2')
        ->not->toContain('page=1');
});

it('scopes the search and results to named islands', function () {
    Livewire::test('pages.institutions.index')
        ->assertSee('aria-controls="institution-results"', false)
        ->assertSee('id="institution-results"', false)
        ->assertSee('name=institution-directory', false);
});

it('scrolls institution pagination to the results region', function () {
    foreach (range(1, 13) as $index) {
        Institution::factory()->create([
            'name' => sprintf('Masjid Skrol %02d', $index),
            'status' => 'verified',
        ]);
    }

    Livewire::test('pages.institutions.index')
        ->assertSee('const targetSelector = &#039;#institution-results&#039;;', false);
});

it('updates search results without removing the hero', function () {
    Institution::factory()->create([
        'name' => 'Masjid Island Result',
        'status' => 'verified',
    ]);

    Livewire::test('pages.institutions.index')
        ->assertSee('data-material="hero-field"', false)
        ->set('search', 'Masjid Island Result')
        ->assertSee('Masjid Island Result')
        ->assertSee('data-material="hero-field"', false);
});

it('restores search and page state from the query string', function () {
    $component = Livewire::withQueryParams([
        'search' => 'Masjid',
        'page' => 2,
    ])->test('pages.institutions.index');

    expect($component->instance()->institutions->currentPage())->toBe(2)
        ->and($component->get('search'))->toBe('Masjid');
});

it('clears search and filters from the empty-state action', function () {
    Livewire::test('pages.institutions.index', [
        'search' => 'tiada-hasil',
        'country' => 'malaysia',
    ])
        ->dispatch('institution-clear-filters')
        ->assertSet('search', null)
        ->assertSet('country', null)
        ->assertSet('state', null)
        ->assertSet('city', null)
        ->assertSet('locality', null)
        ->assertSet('district', null)
        ->assertSet('subdivision', null)
        ->assertSet('areas', [])
        ->assertSet('followed_only', null)
        ->assertSee('selected="selected"', false);
});
