<?php

use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\References\Models\Reference;
use App\Features\SavedSearches\EntryPoints\Livewire\Pages\SavedSearchesIndex;
use App\Models\User;
use App\Platform\Location\VisitorCountryResolver;
use Database\Factories\SavedSearchFactory;
use Livewire\Livewire;

function savedSearchTerm(string $name): EventTerm
{
    $taxonomy = EventTaxonomy::factory()->create();

    return EventTerm::factory()->create([
        'event_taxonomy_id' => $taxonomy->getKey(),
        'name' => $name,
    ]);
}

it('requires authentication for the saved searches page', function () {
    $response = $this->get(route('saved-searches.index'));

    $response->assertRedirect(route('login'));
});

it('shows only authenticated user saved searches on the page', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    SavedSearchFactory::new()->create([
        'user_id' => $user->id,
        'name' => 'My Search',
    ]);

    SavedSearchFactory::new()->create([
        'user_id' => $otherUser->id,
        'name' => 'Other Search',
    ]);

    $this->actingAs($user)
        ->get(route('saved-searches.index'))
        ->assertOk()
        ->assertSee('My Search')
        ->assertDontSee('Other Search');
});

it('opens saved searches with the advanced filter panel closed', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();

    SavedSearchFactory::new()->create([
        'user_id' => $user->id,
        'name' => 'Majlis Lepas Institusi',
        'query' => null,
        'filters' => [
            'institution_id' => (string) $institution->getKey(),
            'time_scope' => 'past',
        ],
    ]);

    $response = $this->actingAs($user)
        ->get(route('saved-searches.index'))
        ->assertOk();

    $html = (string) $response->getContent();
    $pattern = '/href="('.preg_quote(route('events.index'), '/').'\\?[^"]+)"/';
    $matches = [];

    if (preg_match($pattern, $html, $matches) !== 1) {
        throw new RuntimeException('The saved search link is missing.');
    }

    $url = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

    expect($params)->toMatchArray([
        'institution_id' => (string) $institution->getKey(),
        'time_scope' => 'past',
        'filters_panel' => 'closed',
    ]);
});

it('allows authenticated users to create and delete saved searches', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test(SavedSearchesIndex::class)
        ->set('name', 'Kuliah Maghrib KL')
        ->set('query', 'maghrib')
        ->set('notify', 'daily')
        ->set('filters', ['language_codes' => ['en']])
        ->call('save')
        ->assertHasNoErrors();

    $savedSearch = SavedSearch::query()
        ->where('user_id', $user->id)
        ->where('name', 'Kuliah Maghrib KL')
        ->first();

    expect($savedSearch)->not->toBeNull();

    Livewire::test(SavedSearchesIndex::class)
        ->call('delete', $savedSearch->id)
        ->assertHasNoErrors();

    expect(SavedSearch::where('id', $savedSearch->id)->exists())->toBeFalse();
});

it('rejects unsupported speaker key person roles before saving searches from the page', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::withQueryParams([
        'key_person_roles' => [EventKeyPersonRole::Speaker->value],
    ])->test(SavedSearchesIndex::class)
        ->set('name', 'Person Role Search')
        ->set('notify', 'daily')
        ->call('save')
        ->assertHasErrors(['filters.key_person_roles.0']);

    expect(SavedSearch::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('accepts supported key person roles before saving searches from the page', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::withQueryParams([
        'key_person_roles' => [EventKeyPersonRole::Imam->value],
    ])->test(SavedSearchesIndex::class)
        ->set('name', 'Supported Role Search')
        ->set('notify', 'daily')
        ->call('save')
        ->assertHasNoErrors();

    $savedSearch = SavedSearch::query()
        ->where('user_id', $user->id)
        ->where('name', 'Supported Role Search')
        ->first();

    expect($savedSearch)->not->toBeNull()
        ->and(data_get($savedSearch?->filters, 'key_person_roles'))->toBe([EventKeyPersonRole::Imam->value]);
});

it('normalizes valid saved search scalar filters before storing them from the page', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::withQueryParams([
        'starts_after' => '2026-04-23',
        'starts_time_from' => '8:05',
        'children_allowed' => 'yes',
        'has_event_url' => '0',
        'person_in_charge_search' => '  Penyelaras Saf  ',
        'time_scope' => 'all',
    ])->test(SavedSearchesIndex::class)
        ->set('name', 'Normalized Scalar Search')
        ->set('notify', 'daily')
        ->call('save')
        ->assertHasNoErrors();

    $savedSearch = SavedSearch::query()
        ->where('user_id', $user->id)
        ->where('name', 'Normalized Scalar Search')
        ->first();

    expect($savedSearch)->not->toBeNull()
        ->and($savedSearch?->filters)->toMatchArray([
            'starts_after' => '2026-04-23',
            'starts_time_from' => '08:05',
            'children_allowed' => true,
            'has_event_url' => false,
            'person_in_charge_search' => 'Penyelaras Saf',
            'time_scope' => 'all',
        ]);
});

it('rejects unknown filter keys and invalid filter values before storing searches from the page', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test(SavedSearchesIndex::class)
        ->set('name', 'Invalid Filter Search')
        ->set('notify', 'daily')
        ->set('filters', [
            'not_a_filter' => 'value',
            'starts_after' => '23-04-2026',
            'country_id' => '0132',
            'starts_time_from' => '25:99',
        ])
        ->call('save')
        ->assertHasErrors([
            'filters',
            'filters.starts_after',
            'filters.country_id',
            'filters.starts_time_from',
        ]);

    expect(SavedSearch::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('accepts a valid canonical filter set when saving from the page', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $categoryId = eventCategoryId('kuliah_ceramah');

    $this->actingAs($user);

    Livewire::withQueryParams([
        'institution_id' => (string) $institution->getKey(),
        'event_category_ids' => [$categoryId],
        'event_format' => ['online'],
        'age_group' => ['adults'],
        'gender' => 'all',
        'language_codes' => ['ms'],
        'starts_after' => '2026-04-23',
        'time_scope' => 'all',
        'children_allowed' => '1',
    ])->test(SavedSearchesIndex::class)
        ->set('name', 'Canonical Filter Search')
        ->set('notify', 'weekly')
        ->call('save')
        ->assertHasNoErrors();

    $savedSearch = SavedSearch::query()
        ->where('user_id', $user->id)
        ->where('name', 'Canonical Filter Search')
        ->first();

    expect($savedSearch)->not->toBeNull()
        ->and($savedSearch?->filters)->toMatchArray([
            'institution_id' => (string) $institution->getKey(),
            'event_category_ids' => [$categoryId],
            'event_format' => ['online'],
            'age_group' => ['adults'],
            'gender' => 'all',
            'language_codes' => ['ms'],
            'starts_after' => '2026-04-23',
            'time_scope' => 'all',
            'children_allowed' => true,
        ]);
});

it('accepts multiple prayer time filters when saving from the page', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::withQueryParams([
        'prayer_time' => [
            EventPrayerTime::SelepasMaghrib->value,
            EventPrayerTime::SelepasIsyak->value,
        ],
        'timing_mode' => 'prayer_relative',
    ])->test(SavedSearchesIndex::class)
        ->set('name', 'Prayer Time Search')
        ->set('notify', 'daily')
        ->call('save')
        ->assertHasNoErrors();

    $savedSearch = SavedSearch::query()
        ->where('user_id', $user->id)
        ->where('name', 'Prayer Time Search')
        ->first();

    expect($savedSearch)->not->toBeNull()
        ->and(data_get($savedSearch?->filters, 'prayer_time'))->toBe([
            EventPrayerTime::SelepasMaghrib->value,
            EventPrayerTime::SelepasIsyak->value,
        ])
        ->and(data_get($savedSearch?->filters, 'timing_mode'))->toBe('prayer_relative');
});

it('enforces the max 10 saved searches rule on the page', function () {
    $user = User::factory()->create();

    SavedSearchFactory::new()->count(10)->create([
        'user_id' => $user->id,
    ]);

    $this->actingAs($user);

    Livewire::test(SavedSearchesIndex::class)
        ->set('name', 'Search Eleven')
        ->set('notify', 'daily')
        ->call('save')
        ->assertHasErrors(['name']);

    expect(SavedSearch::query()->where('user_id', $user->id)->count())->toBe(10);
});

it('prefills subdistrict filter from query string when saving searches', function () {
    $user = User::factory()->create();
    $country = ensureTestMalaysiaCountry();
    $packageState = State::query()->create([
        'country_id' => $country->getKey(),
        'name' => 'Saved Search Selangor',
    ]);
    $stateArea = createTestAddressArea('Saved Search Selangor', 1, country: $country);
    $district = createTestAddressArea('Saved Search Petaling', 2, parent: $stateArea, country: $country);
    $subdistrict = createTestAddressArea('Saved Search Shah Alam', 3, parent: $district, country: $country);

    $this->actingAs($user);

    Livewire::withQueryParams([
        'search' => 'fiqh',
        'state_id' => (string) $packageState->getKey(),
        'area_assignments' => [
            'administrative_district' => (string) $district->getKey(),
            'administrative_subdivision' => (string) $subdistrict->getKey(),
        ],
    ])->test(SavedSearchesIndex::class)
        ->assertSet('query', 'fiqh')
        ->assertSet('filters.state_id', (string) $packageState->getKey())
        ->assertSet('filters.area_assignments.administrative_district', (string) $district->getKey())
        ->assertSet('filters.area_assignments.administrative_subdivision', (string) $subdistrict->getKey());
});

it('prefills country filter from query string when saving searches', function () {
    $user = User::factory()->create();
    $country = ensureTestMalaysiaCountry();

    $this->actingAs($user);

    Livewire::withQueryParams([
        'country_id' => (string) $country->getKey(),
    ])->test(SavedSearchesIndex::class)
        ->assertSet('filters.country_id', (string) $country->getKey());
});

it('suggests a relevant name for a past person search', function () {
    $user = User::factory()->create();
    $country = ensureTestMalaysiaCountry();
    $person = Person::factory()->create(['name' => 'Ustaz Fathullah Ishak']);

    app(VisitorCountryResolver::class)->forget();
    $this->actingAs($user);

    Livewire::withQueryParams([
        'country_id' => (string) $country->getKey(),
        'person_ids' => [(string) $person->getKey()],
        'time_scope' => 'past',
    ])->test(SavedSearchesIndex::class)
        ->assertSet('name', 'Majlis Lepas bersama Ustaz Fathullah Ishak');
});

it('suggests a relevant name for a past reference search', function () {
    $user = User::factory()->create();
    $reference = Reference::factory()->create([
        'title' => 'Al-Fiqh Al-Manhaji',
        'status' => 'verified',
    ]);

    $this->actingAs($user);

    Livewire::withQueryParams([
        'reference_ids' => [(string) $reference->getKey()],
        'time_scope' => 'past',
    ])->test(SavedSearchesIndex::class)
        ->assertSet('name', 'Majlis Lepas: Al-Fiqh Al-Manhaji');
});

it('prefills domain kategori filters from query string when saving searches', function () {
    $user = User::factory()->create();
    $domainTag = savedSearchTerm('Aqidah');

    $this->actingAs($user);

    Livewire::withQueryParams([
        'domain_tag_ids' => [$domainTag->id],
    ])->test(SavedSearchesIndex::class)
        ->assertSet('filters.domain_tag_ids.0', $domainTag->id);
});

it('renders domain kategori chip using human-readable tag name', function () {
    $user = User::factory()->create();
    $domainTag = savedSearchTerm('Aqidah');

    $this->actingAs($user)
        ->get(route('saved-searches.index', [
            'domain_tag_ids' => [$domainTag->id],
        ]))
        ->assertOk()
        ->assertSee('Kategori: Aqidah');
});

it('renders source issue and reference chips using human-readable values', function () {
    $user = User::factory()->create();
    $sourceTag = savedSearchTerm('Quran');
    $issueTag = savedSearchTerm('Keluarga');
    $reference = Reference::factory()->create([
        'title' => 'Riyadhus Solihin',
        'status' => 'verified',
    ]);

    $this->actingAs($user)
        ->get(route('saved-searches.index', [
            'source_tag_ids' => [$sourceTag->id],
            'issue_tag_ids' => [$issueTag->id],
            'reference_ids' => [$reference->id],
        ]))
        ->assertOk()
        ->assertSee('Sumber Rujukan Utama: Quran')
        ->assertSee('Tema / Isu: Keluarga')
        ->assertSee('Rujukan Kitab/Buku: Riyadhus Solihin');
});

it('renders key person role and linked profile chips using human-readable values', function () {
    $user = User::factory()->create();
    $imamPerson = Person::factory()->create(['name' => 'Ustaz Role Imam']);
    $picPerson = Person::factory()->create(['name' => 'Ustaz Role PIC']);

    $this->actingAs($user)
        ->get(route('saved-searches.index', [
            'key_person_roles' => [EventKeyPersonRole::PersonInCharge->value],
            'person_in_charge_ids' => [$picPerson->id],
            'person_in_charge_search' => 'Penyelaras Saf',
            'imam_ids' => [$imamPerson->id],
        ]))
        ->assertOk()
        ->assertSee('Key Person Roles: PIC / Penyelaras')
        ->assertSee('PIC / Penyelaras: Ustaz Role PIC')
        ->assertSee('Nama PIC / Penyelaras: Penyelaras Saf')
        ->assertSee('Imam: Ustaz Role Imam');
});

it('does not show manual latitude/longitude inputs on the saved search form', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('saved-searches.index'))
        ->assertOk()
        ->assertDontSee('Latitude')
        ->assertDontSee('Longitude')
        ->assertDontSee('Radius (km)');
});

it('ignores standalone radius query prefill when no coordinates exist', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::withQueryParams([
        'radius_km' => '50',
    ])->test(SavedSearchesIndex::class)
        ->assertSet('lat', null)
        ->assertSet('lng', null)
        ->assertSet('radius_km', null);
});

it('renders state filter chips using human-readable state names', function () {
    $user = User::factory()->create();
    $country = ensureTestMalaysiaCountry();
    $state = State::query()->create([
        'country_id' => $country->getKey(),
        'name' => 'Selangor',
    ]);

    SavedSearchFactory::new()->create([
        'user_id' => $user->id,
        'name' => 'Search Negeri',
        'filters' => [
            'state_id' => (string) $state->getKey(),
            'time_scope' => 'upcoming',
        ],
    ]);

    $this->actingAs($user)
        ->get(route('saved-searches.index'))
        ->assertOk()
        ->assertSee('Selangor');
});

it('shows radius in captured filters when location radius is present in query params', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('saved-searches.index', [
            'lat' => '3.0968296042531',
            'lng' => '101.48891599047',
            'radius_km' => '10',
            'sort' => 'distance',
            'time_scope' => 'upcoming',
        ]))
        ->assertOk()
        ->assertSee('Radius: 10 km');
});

it('hides the create saved search form when no filters are present', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('saved-searches.index'))
        ->assertOk()
        ->assertDontSee('Simpan carian ini');
});

it('shows the create saved search form when filters are present in the url', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('saved-searches.index', ['time_scope' => 'upcoming']))
        ->assertOk()
        ->assertSee('Simpan carian ini');
});

it('shows the create saved search form when location coordinates are present in the url', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('saved-searches.index', [
            'lat' => '3.14',
            'lng' => '101.68',
            'radius_km' => '20',
        ]))
        ->assertOk()
        ->assertSee('Simpan carian ini');
});

it('hides the create saved search form when only a keyword is present without filters', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('saved-searches.index', ['search' => 'tafsir']))
        ->assertOk()
        ->assertDontSee('Simpan carian ini');
});

it('allows authenticated users to edit a saved search name and notification', function () {
    $user = User::factory()->create();

    $savedSearch = SavedSearchFactory::new()->create([
        'user_id' => $user->id,
        'name' => 'Original Name',
        'notify' => 'off',
    ]);

    $this->actingAs($user);

    Livewire::test(SavedSearchesIndex::class)
        ->call('startEdit', $savedSearch->id)
        ->assertSet('editingId', $savedSearch->id)
        ->assertSet('editName', 'Original Name')
        ->assertSet('editNotify', 'off')
        ->set('editName', 'Updated Name')
        ->set('editNotify', 'weekly')
        ->call('update', $savedSearch->id)
        ->assertHasNoErrors()
        ->assertSet('editingId', null);

    $savedSearch->refresh();
    expect($savedSearch->name)->toBe('Updated Name')
        ->and($savedSearch->notify)->toBe('weekly');
});

it('validates edit name field is required', function () {
    $user = User::factory()->create();

    $savedSearch = SavedSearchFactory::new()->create([
        'user_id' => $user->id,
        'name' => 'My Search',
        'notify' => 'daily',
    ]);

    $this->actingAs($user);

    Livewire::test(SavedSearchesIndex::class)
        ->call('startEdit', $savedSearch->id)
        ->set('editName', '')
        ->call('update', $savedSearch->id)
        ->assertHasErrors(['editName' => 'required']);
});

it('cancels editing and clears edit state', function () {
    $user = User::factory()->create();

    $savedSearch = SavedSearchFactory::new()->create([
        'user_id' => $user->id,
        'name' => 'My Search',
        'notify' => 'daily',
    ]);

    $this->actingAs($user);

    Livewire::test(SavedSearchesIndex::class)
        ->call('startEdit', $savedSearch->id)
        ->assertSet('editingId', $savedSearch->id)
        ->call('cancelEdit')
        ->assertSet('editingId', null)
        ->assertSet('editName', '')
        ->assertSet('editNotify', 'daily');
});

it('renders saved searches page copy and notify labels naturally in malay', function () {
    $user = User::factory()->create();

    SavedSearchFactory::new()->create([
        'user_id' => $user->id,
        'name' => 'Kuliah Maghrib Shah Alam',
        'query' => 'maghrib',
        'notify' => 'daily',
        'filters' => [
            'event_format' => ['online'],
            'language_codes' => ['ms', 'en'],
            'starts_after' => '2026-03-12',
            'starts_time_from' => '20:15',
        ],
    ]);

    $this->actingAs($user)
        ->withSession(['locale' => 'ms'])
        ->get(route('saved-searches.index'))
        ->assertOk()
        ->assertSee('Carian yang anda simpan')
        ->assertSee('Simpan penapis yang anda selalu guna supaya anda boleh buka semula carian yang sama tanpa tetapkan semuanya dari awal.')
        ->assertSee('Dikemas kini')
        ->assertSee('Harian')
        ->assertSee('Format Majlis: Dalam talian')
        ->assertSee('Bahasa: Bahasa Melayu, Bahasa Inggeris')
        ->assertSee('Tarikh Dari: 12 Mac 2026')
        ->assertSee('Masa Dari: 8:15 PM')
        ->assertDontSee('Daily')
        ->assertDontSee('Languages');
});

it('reverses attribution when a saved search is deleted from the web', function (): void {
    $user = User::factory()->create();
    $search = SavedSearchFactory::new()->create(['user_id' => $user->id]);
    $this->mock(App\Features\ShareTracking\Api\SavedSearchShareOutcomes::class)
        ->shouldReceive('reverseDeleted')->once()->with((string) $search->getKey(), Mockery::on(fn ($actor) => $actor instanceof User && $actor->is($user)));

    Livewire::actingAs($user)->test(SavedSearchesIndex::class)->call('delete', (string) $search->getKey())->assertHasNoErrors();
    expect($search->fresh())->toBeNull();
});

it('rejects malformed query shapes before rendering saved search filters', function (array $query): void {
    $this->actingAs(User::factory()->create())->get(route('saved-searches.index', $query))->assertStatus(422);
})->with([
    [['search' => ['invalid']]],
    [['lat' => ['3.0'], 'lng' => '101.0']],
    [['institution_id' => [['invalid']]]],
    [['person_ids' => [['invalid']]]],
    [['area_assignments' => ['district' => ['invalid']]]],
]);

it('preserves canonical local date and reference author filters in the web prefill', function (): void {
    $user = User::factory()->create();
    Livewire::actingAs($user)->withQueryParams([
        'starts_on_local_date' => '2026-06-01',
        'reference_author_search' => ['  First author  ', 'Second author'],
        'bbox' => '100,2,102,4',
    ])->test(SavedSearchesIndex::class)
        ->set('name', 'Canonical local search')
        ->call('save')
        ->assertHasNoErrors();

    $search = SavedSearch::query()->where('user_id', $user->id)->firstOrFail();
    expect($search->filters)->toMatchArray([
        'starts_on_local_date' => '2026-06-01',
        'reference_author_search' => ['First author', 'Second author'],
        'bbox' => ['west' => 100, 'south' => 2, 'east' => 102, 'north' => 4],
    ]);
});

it('renders false and true saved search filter values', function (): void {
    $page = new SavedSearchesIndex;
    expect($page->formatCapturedFilters(['has_event_url' => false, 'has_live_url' => true]))->toBe([
        ['label' => __('Event URL'), 'value' => __('No')],
        ['label' => __('Live URL'), 'value' => __('Yes')],
    ]);
});

it('does not treat empty array prefill values as active saved search filters', function (): void {
    Livewire::actingAs(User::factory()->create())
        ->withQueryParams([
            'person_ids' => [''],
            'area_assignments' => ['administrative_district' => ''],
            'prayer_time' => [''],
            'reference_author_search' => [''],
        ])
        ->test(SavedSearchesIndex::class)
        ->assertSet('filters', [])
        ->assertSet('hasFilters', false);
});
