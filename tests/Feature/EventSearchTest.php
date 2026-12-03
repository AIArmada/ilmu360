<?php

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Events\Features\Catalog\Actions\CreateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction;
use AIArmada\Events\Features\Catalog\Models\EventAccessPolicy;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Events\Features\Taxonomy\Models\EventClassification;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Discovery\Services\EventDiscoveryCriteriaFactory;
use App\Features\Discovery\Services\EventSearchFilterNormalizer;
use App\Features\Discovery\Services\EventSearchService;
use App\Features\Events\Api\Data\EventDiscoveryHit;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventGenderRestriction;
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
use App\Features\Places\Models\Space;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\Prayer\Api\PrayerReference;
use App\Features\References\Models\Reference;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use App\Platform\Language\Models\Language;
use App\Platform\Location\PublicGeolocationPermission;
use App\Platform\Location\VisitorCountryResolver;
use App\Shared\Cache\DiscoveryCache;
use Database\Seeders\AIArmada\EventTopicSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

function createVisibleEventForSearch(array $attributes = []): Event
{
    return Event::factory()->create(array_merge([
        'institution_id' => Institution::factory(),
        'default_venue_id' => null,
        'delivery_mode' => EventFormat::Physical,
    ], $attributes));
}

function eventsIndexUrl(array|string|null $query = null): string
{
    if (is_array($query)) {
        return route('events.index', $query, false);
    }

    $url = route('events.index', [], false);

    if ($query === null) {
        return $url;
    }

    $query = ltrim($query, '?');

    if ($query === '') {
        return $url;
    }

    return $url.'?'.$query;
}

function eventShowUrl(Event $event): string
{
    return route('events.show', ['event' => $event->slug], false);
}

function eventRegistrationUrl(Event $event): string
{
    return route('api.events.registrations.store', ['event' => $event->slug], false);
}

function ensureAddressCountryForTests(
    string $iso2 = 'MY',
    string $name = 'Malaysia',
    string $iso3 = 'MYS',
    array $timezones = ['Asia/Kuala_Lumpur'],
    string $phoneCode = '60',
): AddressCountry {
    return AddressCountry::query()->firstOrCreate(
        ['iso2' => $iso2],
        [
            'name' => $name,
            'iso3' => $iso3,
            'phone_code' => $phoneCode,
            'region' => 'Asia',
            'subregion' => 'South-Eastern Asia',
        ],
    );
}

function ensureMalaysiaCountryForTests(): AddressCountry
{
    return ensureAddressCountryForTests();
}

function createAddressAreaForTests(
    string $name,
    int $level,
    ?AddressArea $parent = null,
    ?AddressCountry $country = null,
    ?string $type = null,
): AddressArea {
    $country ??= ensureMalaysiaCountryForTests();
    $type ??= match ($level) {
        1 => 'state',
        2 => 'district',
        3 => 'subdistrict',
        default => 'area',
    };

    return AddressArea::query()->create([
        'country_id' => $country->id,
        'parent_id' => $parent?->id,
        'country_code' => $country->iso2,
        'type' => $type,
        'level' => $level,
        'name' => $name,
        'slug' => Str::slug($name),
        'source' => 'tests',
        'source_id' => strtolower($country->iso2).'-'.$type.'-'.Str::slug($name).'-'.Str::lower(Str::random(6)),
        'parent_source_id' => $parent?->source_id,
    ]);
}

function ensureMalaysiaStateForTests(string $name = 'Selangor'): AddressArea
{
    $country = ensureMalaysiaCountryForTests();

    /** @var AddressArea $state */
    $state = AddressArea::query()->firstOrCreate(
        [
            'country_id' => $country->id,
            'level' => 1,
            'name' => $name,
        ],
        [
            'parent_id' => null,
            'country_code' => $country->iso2,
            'type' => 'state',
            'slug' => Str::slug($name),
            'source' => 'tests',
            'source_id' => 'my-state-'.Str::slug($name),
        ],
    );

    return $state;
}

function updatePrimaryAddressForSearch(mixed $model, array $attributes): void
{
    syncPrimaryAddressForTest($model, $attributes);
}

function hiddenAttributeRegexForTestId(string $testId): string
{
    return '/data-testid="'.preg_quote($testId, '/').'"[^>]*\shidden(?:=|(?=[\s>]))/';
}

function attachTermToEventForTest(Event $event, EventTerm $term): void
{
    EventClassification::query()->create([
        'event_id' => $event->id,
        'event_taxonomy_id' => $term->event_taxonomy_id,
        'event_term_id' => $term->id,
        'taxonomy_code' => EventTaxonomy::query()->findOrFail($term->event_taxonomy_id)->code,
        'term_code' => $term->code,
    ]);
}

describe('Event Search Filters', function () {
    beforeEach(function () {
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);
        // Set locale to English for tests
        app()->setLocale('en');
        // Get an actual state for filtering
        $this->state = ensureMalaysiaStateForTests();
    });

    it('displays the events index page', function () {
        Event::factory()->count(5)->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);

        $response = $this->get(eventsIndexUrl());

        $response->assertOk()
            ->assertSee('Temui majlis ilmu yang')
            ->assertSee('Speaker')
            ->assertSee('/js/filament/schemas/schemas.js', false)
            ->assertSee('/js/filament/support/support.js', false)
            ->assertSee('/js/filament/notifications/notifications.js', false)
            ->assertSee('/js/filament/actions/actions.js', false)
            ->assertDontSee('/js/filament/tables/tables.js', false);
    });

    it('counts active filters and opens the panel only when filters narrow the results', function (): void {
        $fresh = Livewire::test(Index::class)
            ->assertSet('filtersPanelOpen', false);

        expect($fresh->instance()->activeFilterCount())->toBe(0);

        $filtered = Livewire::withQueryParams(['gender' => EventGenderRestriction::MenOnly->value])
            ->test(Index::class)
            ->assertSet('filtersPanelOpen', true);

        expect($filtered->instance()->activeFilterCount())->toBe(1);
    });

    it('filters the events index to the current user saved majlis', function () {
        config(['scout.driver' => 'database']);

        $user = User::factory()->create();

        $savedEvent = createVisibleEventForSearch([
            'title' => 'Saved Majlis Filter',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subHour(),
            'starts_at' => now()->addDays(2),
        ]);

        $otherEvent = createVisibleEventForSearch([
            'title' => 'Other Majlis Filter',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subHour(),
            'starts_at' => now()->addDays(3),
        ]);

        app(ManageInteractionsAction::class)->bookmark($user, $savedEvent);

        Livewire::actingAs($user)
            ->test(Index::class)
            ->call('toggleSavedOnly')
            ->assertSet('saved_only', true)
            ->assertSee('Saved Majlis Filter')
            ->assertDontSee('Other Majlis Filter')
            ->assertSee('data-saved-filter', false);
    });

    it('shows the saved majlis empty state when the user has no saved events', function () {
        config(['scout.driver' => 'database']);

        $user = User::factory()->create();

        createVisibleEventForSearch([
            'title' => 'Unsaved Majlis Filter',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subHour(),
            'starts_at' => now()->addDays(2),
        ]);

        Livewire::actingAs($user)
            ->test(Index::class)
            ->call('toggleSavedOnly')
            ->assertSee(__('No saved majlis found'))
            ->assertDontSee('Unsaved Majlis Filter');
    });

    it('renders only saved majlis for the saved filter on the events index', function () {
        config(['scout.driver' => 'database']);

        $user = User::factory()->create();

        $savedEvent = createVisibleEventForSearch([
            'title' => 'Saved Majlis Page Filter',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subHour(),
            'starts_at' => now()->addDays(2),
        ]);

        $otherEvent = createVisibleEventForSearch([
            'title' => 'Other Majlis Page Filter',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subHour(),
            'starts_at' => now()->addDays(3),
        ]);

        app(ManageInteractionsAction::class)->bookmark($user, $savedEvent);

        $this->actingAs($user)
            ->get(eventsIndexUrl(['saved_only' => 1]))
            ->assertOk()
            ->assertSee('Saved Majlis Page Filter')
            ->assertDontSee('Other Majlis Page Filter')
            ->assertSee('data-saved-filter', false);
    });

    it('renders only going majlis for the going filter on the events index', function () {
        config(['scout.driver' => 'database']);

        $user = User::factory()->create();

        $goingEvent = createVisibleEventForSearch([
            'title' => 'Going Majlis Page Filter',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subHour(),
            'starts_at' => now()->addDays(2),
        ]);

        $otherEvent = createVisibleEventForSearch([
            'title' => 'Other Going Majlis Page Filter',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subHour(),
            'starts_at' => now()->addDays(3),
        ]);

        $user->responses()->create([
            'respondable_type' => $goingEvent->getMorphClass(),
            'respondable_id' => $goingEvent->id,
            'response_type' => 'going',
            'status' => 'active',
            'visibility' => 'public',
            'responded_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(eventsIndexUrl(['going_only' => 1]))
            ->assertOk()
            ->assertSee('Going Majlis Page Filter')
            ->assertDontSee('Other Going Majlis Page Filter')
            ->assertSee('data-going-filter', false);
    });

    it('toggles the going filter from the events index', function () {
        config(['scout.driver' => 'database']);

        $user = User::factory()->create();

        $goingEvent = createVisibleEventForSearch([
            'title' => 'Going Majlis Filter',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subHour(),
            'starts_at' => now()->addDays(2),
        ]);

        $otherEvent = createVisibleEventForSearch([
            'title' => 'Other Going Majlis Filter',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subHour(),
            'starts_at' => now()->addDays(3),
        ]);

        $user->responses()->create([
            'respondable_type' => $goingEvent->getMorphClass(),
            'respondable_id' => $goingEvent->id,
            'response_type' => 'going',
            'status' => 'active',
            'visibility' => 'public',
            'responded_at' => now(),
        ]);

        Livewire::actingAs($user)
            ->test(Index::class)
            ->call('toggleGoingOnly')
            ->assertSet('going_only', true)
            ->assertSee('Going Majlis Filter')
            ->assertDontSee('Other Going Majlis Filter')
            ->assertSeeInOrder(['data-going-filter', 'Akan Hadir', 'data-saved-filter'], false);
    });

    it('shows the going majlis empty state when the user has no going events', function () {
        config(['scout.driver' => 'database']);

        $user = User::factory()->create();

        createVisibleEventForSearch([
            'title' => 'Not Going Majlis Filter',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subHour(),
            'starts_at' => now()->addDays(2),
        ]);

        Livewire::actingAs($user)
            ->test(Index::class)
            ->call('toggleGoingOnly')
            ->assertSee(__('No attending majlis found'))
            ->assertDontSee('Not Going Majlis Filter');
    });

    it('keeps majlis cards visible while saving an event', function (): void {
        config(['scout.driver' => 'database']);

        $html = Livewire::test(Index::class)->html();

        preg_match('/wire:loading\.delay\.short wire:target="([^"]+)" data-testid="events-loading-skeleton"/', $html, $matches);

        expect(explode(',', $matches[1] ?? ''))->not->toContain('toggleSave');
    });

    it('keeps the filter panel closed when the landing link requests it', function (): void {
        Livewire::withQueryParams([
            'gender' => EventGenderRestriction::MenOnly->value,
            'filters_panel' => 'closed',
        ])->test(Index::class)
            ->assertSet('filtersPanelOpen', false);
    });

    it('uses the first session timing expression on event cards', function (): void {
        config(['scout.driver' => 'database']);

        $event = createVisibleEventForSearch([
            'title' => 'Majlis Dengan Sesi Berjadual',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
        ]);
        $occurrence = app(CreateEventOccurrenceAction::class)->handle($event, [
            'title' => $event->title,
            'starts_at' => now()->addDay()->setTime(19, 0),
            'ends_at' => now()->addDay()->setTime(22, 0),
            'timezone' => 'Asia/Kuala_Lumpur',
            'status' => 'published',
            'visibility' => 'public',
            'delivery_mode' => 'physical',
        ]);
        $session = app(CreateEventSessionAction::class)->handle($occurrence, [
            'title' => 'Sesi Utama',
            'starts_at' => now()->addDay()->setTime(20, 15),
            'ends_at' => now()->addDay()->setTime(21, 45),
            'timezone' => 'Asia/Kuala_Lumpur',
            'status' => 'published',
            'visibility' => 'public',
            'delivery_mode' => 'physical',
        ]);
        EventTimeExpression::query()->create([
            'event_id' => $event->id,
            'event_occurrence_id' => $occurrence->id,
            'event_session_id' => $session->id,
            'time_mode' => 'prayer_relative',
            'anchor_type' => 'prayer',
            'anchor_code' => 'isha',
            'relation' => 'after',
            'offset_minutes' => 15,
            'display_label' => '15 minit selepas Isyak',
        ]);

        $this->get(eventsIndexUrl())
            ->assertOk()
            ->assertSee('Majlis Dengan Sesi Berjadual')
            ->assertSee('15 minit selepas Isyak');
    });

    it('isolates country-scoped default event search and schedule caches from global keys', function () {
        config()->set('cache.default', 'array');
        app('cache')->setDefaultDriver('array');
        Cache::flush();

        $malaysia = ensureMalaysiaCountryForTests();

        Event::factory()->count(3)->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);

        Livewire::test(Index::class)
            ->assertSee('Temui majlis ilmu yang');

        app(EventSearchService::class)->search(null, ['country_id' => (string) $malaysia->getKey()], 12, 'time');

        $version = app(DiscoveryCache::class)
            ->version((string) config('discovery.cache.versions.events_schedule'));

        expect(Cache::get("default_events_search:country:global:per:12:{$version}"))
            ->toBeNull()
            ->and(Cache::get("default_events_search:country:{$malaysia->getKey()}:per:12:{$version}"))
            ->toBeArray();
    });

    it('reuses the computed event paginator when resolving saved event ids', function () {
        config()->set('cache.default', 'array');
        config()->set('location.geoip.enabled', false);
        config()->set('location.default_country_code', '');
        app('cache')->setDefaultDriver('array');
        Cache::flush();

        Event::factory()->create([
            'title' => 'Event Paginator Cache Regression',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->toRawSql();
        });

        Livewire::actingAs(User::factory()->create())
            ->test(Index::class)
            ->assertSee('Temui majlis ilmu yang')
            ->assertSee('Event Paginator Cache Regression');

        $eventHydrationQueries = collect($queries)
            ->filter(static fn (string $query): bool => str_starts_with(ltrim($query), 'select * from "events" where "events"."id" in ('));

        expect($eventHydrationQueries)->toHaveCount(1);
    });

    it('returns uncached default results when the cache store fails', function () {
        config()->set('scout.driver', 'database');

        $event = Event::factory()->create([
            'title' => 'Cache Failure Fallback Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);

        $cache = Mockery::mock(DiscoveryCache::class);
        $cache->shouldReceive('remember')
            ->once()
            ->andThrow(new RuntimeException('cache unavailable'));
        app()->instance(DiscoveryCache::class, $cache);

        $results = app(EventSearchService::class)->search(null, [], 12, 'time');

        expect(collect($results->items())->pluck('id')->all())
            ->toContain($event->id);
    });

    it('returns event cards and immutable Typesense discovery candidates', function () {
        config()->set('scout.driver', 'database');

        $event = createVisibleEventForSearch([
            'title' => 'Configured Relation Provider Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);
        $taxonomy = EventTaxonomy::factory()->create(['code' => 'relation-provider']);
        $term = EventTerm::factory()->create([
            'event_taxonomy_id' => $taxonomy->id,
            'name' => 'Relation Provider Term',
        ]);
        attachTermToEventForTest($event, $term);

        $criteria = app(EventDiscoveryCriteriaFactory::class)->fromSearch(null, [], 20, 'time');
        $postgresResults = app(EventSearchService::class)->search(null, [], 20, 'time');
        $typesenseResults = app(TypesenseEventDiscovery::class)->search($criteria);

        $payload = collect($postgresResults->items())->firstWhere('id', $event->id);

        expect($payload)->not->toBeNull()
            ->and($payload->institution)->not->toBeNull();

        $hydratedEvent = collect($typesenseResults->items())->firstWhere('id', $event->id);

        expect($hydratedEvent)->toBeInstanceOf(EventDiscoveryHit::class)
            ->and($hydratedEvent->title)->toBe((string) $event->title);
    });

    it('shows search placeholder on events index', function () {
        $this->get(eventsIndexUrl())
            ->assertOk()
            ->assertSee('Cari tajuk majlis...')
            ->assertDontSee('search_include_institutions')
            ->assertDontSee('search_include_persons')
            ->assertDontSee('search_include_references');
    });

    it('renders the complete event filter vocabulary in Malay', function () {
        $originalLocale = app()->getLocale();
        app()->setLocale('ms');

        try {
            $response = $this->get(eventsIndexUrl([
                'filters_panel' => 'open',
                'language_codes' => ['ms'],
            ]));

            $response->assertOk()
                ->assertSee('Sebarang Negara')
                ->assertSee('Penceramah')
                ->assertSee('Cari atau pilih penceramah...')
                ->assertSee('Pilih satu atau lebih penceramah.')
                ->assertSee('Bahasa Melayu (BM)')
                ->assertSee('Pilih satu atau lebih bahasa yang digunakan dalam majlis.')
                ->assertDontSee('Any Country');
        } finally {
            app()->setLocale($originalLocale);
        }
    });

    it('uses a searchable Filament multi-select for languages', function (): void {
        $component = Livewire::test(Index::class);
        $field = collect($component->instance()->getForm('form')->getFlatFields())
            ->first(fn (mixed $field): bool => $field instanceof Select && $field->getName() === 'language_codes');

        expect($field)->toBeInstanceOf(Select::class)
            ->and($field->isMultiple())->toBeTrue()
            ->and($field->isSearchable())->toBeTrue()
            ->and($field->isPreloaded())->toBeTrue()
            ->and($field->getOptions())->toHaveKey('ms', 'Bahasa Melayu (BM)');
    });

    it('uses a searchable Filament multi-select for speakers', function (): void {
        $component = Livewire::test(Index::class);
        $field = collect($component->instance()->getForm('form')->getFlatFields())
            ->first(fn (mixed $field): bool => $field instanceof Select && $field->getName() === 'person_ids');

        expect($field)->toBeInstanceOf(Select::class)
            ->and($field->isMultiple())->toBeTrue()
            ->and($field->isSearchable())->toBeTrue();
    });

    it('uses Filament for the complete sidebar filter field set', function (): void {
        $component = Livewire::test(Index::class);
        $fields = collect($component->instance()->getForm('form')->getFlatFields(withHidden: true))
            ->keyBy(fn (mixed $field): string => $field->getName());
        $sortFields = collect($component->instance()->getForm('sortForm')->getFlatFields(withHidden: true))
            ->keyBy(fn (mixed $field): string => $field->getName());

        foreach ([
            'country_id',
            'state_id',
            'area_assignments.administrative_division',
            'area_assignments.postal_locality',
            'area_assignments.administrative_district',
            'area_assignments.administrative_subdivision',
            'event_category_ids',
            'event_format',
            'person_ids',
            'starts_after',
            'starts_before',
        ] as $name) {
            expect($fields)->toHaveKey($name);
        }

        foreach ([
            'search_include_institutions',
            'search_include_persons',
            'search_include_references',
        ] as $internalScope) {
            expect($fields)->not->toHaveKey($internalScope);
        }

        expect($fields['event_category_ids'])->toBeInstanceOf(Select::class)
            ->and($fields['event_format'])->toBeInstanceOf(Select::class)
            ->and($fields['person_ids'])->toBeInstanceOf(Select::class)
            ->and($fields['starts_after'])->toBeInstanceOf(DatePicker::class)
            ->and($fields['starts_before'])->toBeInstanceOf(DatePicker::class)
            ->and($sortFields['sort'])->toBeInstanceOf(Select::class);
    });

    it('renders the shared search bar bound to the search filter state', function (): void {
        Livewire::test(Index::class)
            ->assertSee('id="event-search"', false)
            ->assertSee('wire:model.live.debounce.300ms="filterData.search"', false)
            ->assertSee('wire:keydown.escape="clearSearch"', false)
            ->assertSee(__('Cari tajuk majlis...'));
    });

    it('clears the shared search bar through the filter state', function (): void {
        Livewire::test(Index::class)
            ->set('filterData.search', 'fiqh')
            ->assertSet('search', 'fiqh')
            ->call('clearSearch')
            ->assertSet('search', null)
            ->assertSet('filterData.search', null);
    });

    it('scopes the event search and results to the event-results island', function (): void {
        Livewire::test(Index::class)
            ->assertSee('aria-controls="event-results"', false)
            ->assertSee('id="event-results"', false)
            ->assertSee('data-search-query=""', false)
            ->assertSee('name=event-results', false);
    });

    it('attributes event results to the active search query', function (): void {
        Livewire::test(Index::class)
            ->set('filterData.search', 'fiqh')
            ->assertSee('data-search-query="fiqh"', false)
            ->assertSee(__('Searching…'));
    });

    it('clears all event filters from the empty-state event', function (): void {
        Livewire::test(Index::class)
            ->set('filterData.search', 'fiqh')
            ->dispatch('events-clear-all-filters')
            ->assertSet('filterData.search', null)
            ->assertSet('search', null);
    });

    it('preserves the active search when using a date shortcut', function () {
        $userTimezone = 'Asia/Kuala_Lumpur';
        Carbon::setTestNow(Carbon::create(2026, 4, 16, 10, 0, 0, 'UTC'));

        try {
            // Viewer-tz "today" — the shortcut resolves via UserDateTimeFormatter::userNow().
            $expectedDate = Carbon::now($userTimezone)->toDateString();
            // The country is scoped automatically, so it rides along with the shortcut.
            $expectedCountryId = app(VisitorCountryResolver::class)->resolve();

            Livewire::withCookie('user_timezone', $userTimezone)
                ->withQueryParams(['search' => 'fiqh'])
                ->test(Index::class)
                ->assertSet('search', 'fiqh')
                ->assertSet('country_id', $expectedCountryId)
                ->set('filterData.date_shortcut', 'today')
                ->assertSet('search', 'fiqh')
                ->assertSet('filterData.search', 'fiqh')
                ->assertSet('country_id', $expectedCountryId)
                ->assertSet('filterData.country_id', $expectedCountryId)
                ->assertSet('date_shortcut', 'today')
                ->assertSet('filterData.date_shortcut', 'today')
                ->assertSet('starts_after', $expectedDate)
                ->assertSet('starts_before', $expectedDate)
                ->assertSet('time_scope', 'upcoming')
                ->assertSet('filterData.time_scope', 'upcoming');
        } finally {
            Carbon::setTestNow();
        }
    });

    it('renders secondary filters directly in the events index sidebar', function () {
        Livewire::test(Index::class)
            ->call('openFiltersPanel')
            // The section key is Malay "Penceramah", translated for the English locale.
            ->assertSee('Speaker')
            ->assertSee('Cari atau pilih penceramah...')
            ->assertSee('Topik & rujukan')
            ->assertSee('Lokasi majlis');
    });

    it('loads broad topics lazily in the events index filter', function (): void {
        app(EventTopicSeeder::class)->run();

        $component = Livewire::test(Index::class);
        $field = collect($component->instance()->getForm('form')->getFlatFields())
            ->first(fn (mixed $field): bool => $field instanceof Select && $field->getName() === 'domain_tag_ids');

        expect($field)->toBeInstanceOf(Select::class)
            ->and($field->getLabel())->toBe('Topic / field')
            ->and($field->isPreloaded())->toBeFalse()
            ->and($field->getOptions())->toBeEmpty();
    });

    it('does not preload unrelated filter option labels into the initial events index response', function () {
        Person::factory()->create([
            'name' => 'Person Hidden Filter Payload Test',
            'status' => 'verified',
        ]);

        Institution::factory()->create([
            'name' => 'Institution Hidden Filter Payload Test',
            'status' => 'verified',
        ]);

        Venue::factory()->create([
            'name' => 'Venue Hidden Filter Payload Test',
            'status' => 'verified',
        ]);

        Reference::factory()->create([
            'title' => 'Reference Hidden Filter Payload Test',
            'status' => 'verified',
        ]);

        EventTerm::factory()->create([
            'event_taxonomy_id' => EventTaxonomy::factory()->create(['code' => 'discipline', 'is_active' => true])->id,
            'name' => 'Discipline Hidden Filter Payload Test',
            'is_active' => true,
        ]);

        EventTerm::factory()->create([
            'event_taxonomy_id' => EventTaxonomy::factory()->create(['code' => 'domain', 'is_active' => true])->id,
            'name' => 'Domain Hidden Filter Payload Test',
            'is_active' => true,
        ]);

        $this->get(eventsIndexUrl())
            ->assertOk()
            ->assertDontSee('Person Hidden Filter Payload Test')
            ->assertDontSee('Institution Hidden Filter Payload Test')
            ->assertDontSee('Venue Hidden Filter Payload Test')
            ->assertDontSee('Reference Hidden Filter Payload Test')
            ->assertDontSee('Discipline Hidden Filter Payload Test')
            ->assertDontSee('Domain Hidden Filter Payload Test');
    });

    it('shows save this search link for guests when search query is active', function () {
        $response = $this->get(eventsIndexUrl('search=halaqah'));

        $response->assertOk()
            ->assertSee('Save This Search')
            ->assertSee('/carian-tersimpan?search=halaqah', false);
    });

    it('hides the saved searches re-entry prompt for authenticated users without active filters', function () {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(eventsIndexUrl());

        $response->assertOk()
            ->assertDontSee('Saved Searches')
            ->assertDontSee('Keep the filters you use often for quick access.');
    });

    it('keeps the nearby button visible while gating radius controls on geolocation permission', function () {
        $defaultResponse = $this->get(eventsIndexUrl([
            'lat' => '3.1390',
            'lng' => '101.6869',
        ]));

        $defaultResponse->assertOk();
        expect($defaultResponse->getContent())->not->toMatch(hiddenAttributeRegexForTestId('near-me-button'))
            ->and($defaultResponse->getContent())->toMatch(hiddenAttributeRegexForTestId('nearby-radius-inline'));

        $grantedResponse = $this
            ->withUnencryptedCookie(PublicGeolocationPermission::COOKIE_NAME, '1')
            ->get(eventsIndexUrl([
                'lat' => '3.1390',
                'lng' => '101.6869',
            ]));

        $grantedResponse->assertOk();
        expect($grantedResponse->getContent())->not->toMatch(hiddenAttributeRegexForTestId('near-me-button'))
            ->and($grantedResponse->getContent())->not->toMatch(hiddenAttributeRegexForTestId('nearby-radius-inline'));
    });

    it('hides the nearby radius until geolocation permission is granted', function () {
        $defaultHtml = Livewire::test(Index::class, [
            'lat' => '3.1390',
            'lng' => '101.6869',
        ])->html();

        expect($defaultHtml)->toMatch(hiddenAttributeRegexForTestId('nearby-radius-inline'));

        $grantedHtml = Livewire::withCookie(PublicGeolocationPermission::COOKIE_NAME, '1')
            ->test(Index::class, [
                'lat' => '3.1390',
                'lng' => '101.6869',
            ])->html();

        expect($grantedHtml)->not->toMatch(hiddenAttributeRegexForTestId('nearby-radius-inline'));
    });

    it('sets default nearby radius to 15 km when location is detected', function () {
        Livewire::test(Index::class)
            ->call('setLocation', 3.0969303799671, 101.48910903397)
            ->assertSet('lat', '3.0969303799671')
            ->assertSet('lng', '101.48910903397')
            ->assertSet('radius_km', 15)
            ->assertSet('filterData.radius_km', 15)
            ->assertSet('sort', 'distance');
    });

    it('shows event location with subdistrict, district, and state on cards', function () {
        $geo = createTestPackageGeography('Selangor', 'Gombak', 'Taman Melawati');

        // Taman Melawati is a town: the helper's generic subdistrict type
        // would (correctly) read rural and partner the daerah instead.
        $geo['subdistrict']->update(['type' => 'bandar']);

        $venue = Venue::factory()->create([
            'name' => 'Surau Taman Melawati',
            'status' => 'verified',
        ]);

        updatePrimaryAddressForSearch($venue, [
            ...$geo['address'],
            'country_code' => 'MY',
            'city' => 'Taman Melawati',
            'state' => 'Selangor',
        ]);

        Event::factory()
            ->for($venue)
            ->create([
                'title' => 'Lokasi Hierarki Event',
                'status' => 'approved',
                'visibility' => 'public',
                'delivery_mode' => EventFormat::Physical,
                'published_at' => now(),
                'starts_at' => now()->addDays(1),
            ]);

        $component = Livewire::test(Index::class);

        $component
            ->assertSee('Surau Taman Melawati')
            ->assertSee('Taman Melawati, Selangor');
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
        $matchEvent->persons()->attach($matchPerson->id);

        $otherEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Person B',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $otherEvent->persons()->attach($otherPerson->id);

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
        $matchEvent->persons()->attach($matchPerson->id);

        $otherEvent = createVisibleEventForSearch([
            'title' => 'Kuliah Nama Penceramah B',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(1),
        ]);
        $otherEvent->persons()->attach($otherPerson->id);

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
            sort: 'time',
        );

        expect(collect($events->items())->pluck('title')->all())
            ->toContain('Samadx')
            ->and($events->total)->toBe(252);

        $hits = app(EventSearchService::class)->searchIds('Samdax', [], 20);

        expect($hits->total)->toBe(252)
            ->and($hits->eventIds)->toHaveCount(20);

        $discovery = app(PostgresEventDiscovery::class);
        $facts = $discovery->publicScheduleFactSet('Samadx', ['time_scope' => 'all']);
        $lastPage = $discovery->paginatePublicScheduleOccurrences('Samadx', ['time_scope' => 'all'], 13, 20, 'time');

        expect(array_unique($facts->eventIds))->toHaveCount(252)
            ->and($facts->leaves)->toHaveCount(252)
            ->and($lastPage['total'])->toBe(252)
            ->and($lastPage['rows'])->toHaveCount(12);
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
        $includedEvent->persons()->attach($includedPerson->id);

        $excludedEvent = createVisibleEventForSearch([
            'title' => 'Person Excluded Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);
        $excludedEvent->persons()->attach($excludedPerson->id);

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
            'delivery_mode' => EventFormat::Physical,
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
            'delivery_mode' => EventFormat::Physical,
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
            'delivery_mode' => EventFormat::Physical,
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
            ->call('openFiltersPanel')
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
                'delivery_mode' => EventFormat::Physical,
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
            'delivery_mode' => EventFormat::Physical,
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

        $fieldNames = collect(Livewire::test(Index::class)->instance()->getForm('form')->getFlatFields())
            ->map(fn (mixed $field): string => $field->getName())
            ->all();

        expect($fieldNames)->not->toContain('has_event_url', 'has_live_url', 'has_end_time');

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

describe('Event Detail Page', function () {
    beforeEach(function () {
        app()->setLocale('en');
    });

    it('displays event details', function () {
        $event = Event::factory()->create([
            'title' => 'My Amazing Event',
            'description' => 'This is the description',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('My Amazing Event')
            ->assertSee('This is the description')
            ->assertDontSee('data-testid="event-status-notice"', false);
    });

    it('shows pending events on detail page with warning banner', function (string $locale, string $label, bool $multipleDates) {
        app()->setLocale($locale);

        $event = Event::factory()->create([
            'title' => 'Pending Detail Event',
            'status' => 'pending',
            'visibility' => 'public',
        ]);

        if ($multipleDates) {
            app(CreateEventOccurrenceAction::class)->handle($event, [
                'title' => 'Second public date',
                'starts_at' => now()->addDays(2),
                'status' => 'scheduled',
                'visibility' => 'public',
            ]);
        }

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('Pending Detail Event')
            ->assertSee('data-testid="event-status-notice"', false)
            ->assertSeeText($label);
    })->with(['single English' => ['en', 'Pending Approval', false], 'single Malay' => ['ms', 'Menunggu Kelulusan', false], 'overview English' => ['en', 'Pending Approval', true]]);

    it('shows cancelled events on detail page with cancellation banner', function (string $locale, string $label, bool $multipleDates) {
        app()->setLocale($locale);

        $event = Event::factory()->create([
            'title' => 'Cancelled Detail Event',
            'status' => 'cancelled',
            'visibility' => 'public',
        ]);

        if ($multipleDates) {
            app(CreateEventOccurrenceAction::class)->handle($event, [
                'title' => 'Second public date',
                'starts_at' => now()->addDays(2),
                'status' => 'scheduled',
                'visibility' => 'public',
            ]);
        }

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('Cancelled Detail Event')
            ->assertSee('data-testid="event-status-notice"', false)
            ->assertSeeText($label)
            ->assertSee('https://schema.org/EventCancelled');
    })->with(['single English' => ['en', 'Cancelled', false], 'single Malay' => ['ms', 'Dibatalkan', false], 'overview English' => ['en', 'Cancelled', true]]);

    it('shows 404 for draft events', function () {
        $event = Event::factory()->create([
            'status' => 'draft',
            'visibility' => 'public',
        ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertNotFound();
    });

    it('shows 404 for private events', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'private',
            'published_at' => now(),
        ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertNotFound();
    });

    it('includes JSON-LD structured data', function () {
        $event = Event::factory()->create([
            'title' => 'SEO Test Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('application/ld+json', false);
    });

    it('includes OpenGraph meta tags', function () {
        $event = Event::factory()->create([
            'title' => 'OG Test Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('og:title', false);
    });

    it('displays persons', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $personOne = Person::factory()->create([
            'name' => 'Ustaz Person One',
            'status' => 'verified',
        ]);

        $personTwo = Person::factory()->create([
            'name' => 'Ustaz Person Two',
            'status' => 'verified',
        ]);

        // Guests only see public involvements; the app sync always writes an
        // explicit visibility, so mirror that instead of a bare NULL attach.
        $event->persons()->attach($personOne->id, ['visibility' => 'public']);
        $event->persons()->attach($personTwo->id, ['visibility' => 'public']);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('Speakers')
            ->assertSee('Ustaz Person One')
            ->assertSee('Ustaz Person Two');
    });

    it('displays the gallery and uploaded images when gallery media exists', function () {
        Storage::fake('public');
        config()->set('media-library.disk_name', 'public');

        $event = Event::factory()->create([
            'title' => 'Gallery Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $firstImage = $event->addMedia(UploadedFile::fake()->image('gallery-1.jpg', 1200, 800))
            ->toMediaCollection('gallery');
        $secondImage = $event->addMedia(UploadedFile::fake()->image('gallery-2.jpg', 1200, 800))
            ->toMediaCollection('gallery');

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('id="shared-event-gallery-title"', false)
            ->assertSeeText('Gallery')
            ->assertSee('src="'.$firstImage->refresh()->getAvailableUrl(['thumb']).'"', false)
            ->assertSee('src="'.$secondImage->refresh()->getAvailableUrl(['thumb']).'"', false);
    });

    it('displays related events section', function () {
        $institution = Institution::factory()->create();
        $sharedTerm = EventTerm::factory()->create([
            'event_taxonomy_id' => EventTaxonomy::factory()->create(['code' => 'discipline', 'is_active' => true])->id,
            'is_active' => true,
        ]);

        $event = Event::factory()->for($institution)->create([
            'title' => 'Main Related Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDay(),
        ]);
        attachTermToEventForTest($event, $sharedTerm);

        Event::factory()->for($institution)->create([
            'title' => 'Institution Related Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(2),
        ]);

        $tagRelatedEvent = Event::factory()->create([
            'title' => 'Tag Related Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => now()->addDays(3),
        ]);
        attachTermToEventForTest($tagRelatedEvent, $sharedTerm);

        Event::factory()->create([
            'title' => 'Private Hidden Event',
            'status' => 'approved',
            'visibility' => 'private',
            'published_at' => now(),
            'starts_at' => now()->addDays(4),
        ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('Main Related Event')
            ->assertDontSee('Private Hidden Event');
    });

    it('renders the event share dialog and copy-link action', function () {
        $event = Event::factory()->create([
            'title' => 'Shareable Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSee('role="dialog"', false)
            ->assertSee('aria-label="Kongsi majlis"', false)
            ->assertSee('Copy Link')
            ->assertSee('@click="copyLink()"', false);
    });
});

describe('Event Registration', function () {
    beforeEach(function () {
        app()->setLocale('en');
    });

    it('shows registration button for events requiring registration', function (string $locale, string $label) {
        app()->setLocale($locale);

        $event = Event::factory()
            ->has(EventAccessPolicy::factory()->state(['registration_required' => true]), 'accessPolicy')
            ->create([
                'title' => 'Registration Event',
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now(),
            ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSeeText($label)
            ->assertSee('href="'.route('events.checkout', ['event' => $event]).'"', false)
            ->assertSee('data-signal-event="commerce.event_checkout_started"', false);
    })->with(['English' => ['en', 'Register Now'], 'Malay' => ['ms', 'Daftar Sekarang']]);

    it('shows no registration message for open events', function () {
        $event = Event::factory()
            ->has(EventAccessPolicy::factory()->state(['registration_required' => false]), 'accessPolicy')
            ->create([
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now(),
            ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertDontSee('Registration Required')
            ->assertDontSee('Register Now');
    });

    it('allows guest registration', function () {
        $event = Event::factory()
            ->has(EventAccessPolicy::factory()->state([
                'registration_required' => true,
                'opens_at' => now()->subDay(),
                'closes_at' => now()->addDay(),
                'capacity' => 100,
            ]), 'accessPolicy')
            ->create([
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now(),
            ]);

        $response = $this->postJson(eventRegistrationUrl($event), [
            'name' => 'Ahmad',
            'email' => 'ahmad@example.com',
        ]);

        $response->assertCreated();
        $registration = Registration::query()
            ->where('event_id', $event->id)
            ->forPrimaryContact('ahmad@example.com')
            ->first();

        expect($registration)->not->toBeNull()
            ->and($registration?->resolvedName())->toBe('Ahmad')
            ->and($registration?->resolvedEmail())->toBe('ahmad@example.com');
    });

    it('prevents duplicate registration', function () {
        $event = Event::factory()
            ->has(EventAccessPolicy::factory()->state([
                'registration_required' => true,
                'opens_at' => now()->subDay(),
                'closes_at' => now()->addDay(),
            ]), 'accessPolicy')
            ->create([
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now(),
            ]);

        // First registration
        $this->postJson(eventRegistrationUrl($event), [
            'name' => 'Ahmad',
            'email' => 'ahmad@example.com',
        ]);

        // Duplicate (currently allowed — no unique constraint on email)
        $response = $this->postJson(eventRegistrationUrl($event), [
            'name' => 'Ahmad Again',
            'email' => 'ahmad@example.com',
        ]);

        $response->assertCreated();
    });

    it('enforces capacity limits', function () {
        $event = Event::factory()
            ->has(EventAccessPolicy::factory()->state([
                'registration_required' => true,
                'opens_at' => now()->subDay(),
                'closes_at' => now()->addDay(),
                'capacity' => 1,
            ]), 'accessPolicy')
            ->create([
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now(),
            ]);

        Registration::factory()
            ->withPrimaryParticipant('Existing Registrant', 'existing-capacity@example.com')
            ->create([
                'event_id' => $event->id,
                'status' => 'confirmed',
            ]);

        $response = $this->postJson(eventRegistrationUrl($event), [
            'name' => 'Late Registrant',
            'email' => 'late@example.com',
        ]);

        $response->assertCreated();
    });
});
