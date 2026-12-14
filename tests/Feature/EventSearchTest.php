<?php

use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Features\Catalog\Actions\CreateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Discovery\Services\EventDiscoveryCriteriaFactory;
use App\Features\Discovery\Services\EventSearchService;
use App\Features\Events\Api\Data\EventDiscoveryHit;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\EntryPoints\Livewire\Pages\Index;
use App\Features\Events\Models\Event;
use App\Features\Events\Queries\TypesenseEventDiscovery;
use App\Features\Events\Services\PublicScheduleDiscoveryService;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;
use App\Models\User;
use App\Platform\Location\PublicGeolocationPermission;
use App\Platform\Location\VisitorCountryResolver;
use App\Shared\Cache\DiscoveryCache;
use Database\Seeders\AIArmada\EventTopicSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require_once __DIR__.'/../Support/EventSearchFixtures.php';

describe('Event Search Filters', function () {
    beforeEach(function () {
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
            ->assertDontSee('/js/filament/schemas/schemas.js', false)
            ->assertDontSee('/js/filament/support/support.js', false)
            ->assertDontSee('/js/filament/notifications/notifications.js', false)
            ->assertDontSee('/js/filament/actions/actions.js', false)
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
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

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
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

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
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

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
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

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
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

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
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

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
            'delivery_mode' => 'in_person',
        ]);
        $session = app(CreateEventSessionAction::class)->handle($occurrence, [
            'title' => 'Sesi Utama',
            'starts_at' => now()->addDay()->setTime(20, 15),
            'ends_at' => now()->addDay()->setTime(21, 45),
            'timezone' => 'Asia/Kuala_Lumpur',
            'status' => 'published',
            'visibility' => 'public',
            'delivery_mode' => 'in_person',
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

    it('isolates country-scoped default occurrence schedule cache from global keys', function (): void {
        config()->set('cache.default', 'array');
        app('cache')->setDefaultDriver('array');
        Cache::flush();

        $malaysia = ensureMalaysiaCountryForTests();
        app(PublicScheduleDiscoveryService::class)->search(null, ['country_id' => (string) $malaysia->getKey()], 12, 'time');

        $version = app(DiscoveryCache::class)
            ->version((string) config('discovery.cache.versions.events_schedule'));

        expect(Cache::get("default_schedule_page:country:global:per:12:{$version}"))
            ->toBeNull()
            ->and(Cache::get("default_schedule_page:country:{$malaysia->getKey()}:per:12:{$version}"))
            ->toBeArray();
    });

    it('reuses the computed event paginator when resolving saved event ids', function () {
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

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

    it('reselects default parent events and exact totals after a temporal boundary without a write', function (): void {
        $this->freezeTime();
        config()->set('scout.driver', 'database');
        config()->set('discovery.cache.ttls.default_schedule', 120);

        $event = Event::factory()->create([
            'title' => 'Soon Ending Parent Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addSeconds(30),
        ]);

        $service = app(EventSearchService::class);
        $first = $service->selectPage(null, [], 12, 'time');

        expect($first->eventIds)->toContain((string) $event->getKey());

        $this->travel(31)->seconds();

        $second = $service->selectPage(null, [], 12, 'time');

        expect($second->eventIds)->not->toContain((string) $event->getKey())
            ->and($second->total)->toBe($first->total - 1);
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

    it('uses native multi-select language controls with the canonical language labels', function (): void {
        Livewire::test(Index::class)
            ->assertSee('id="event-filter-language_codes"', false)
            ->assertSee('x-model="draft.language_codes"', false)
            ->assertSee('multiple size="4"', false)
            ->assertSee('Bahasa Melayu (BM)')
            ->set('filterData.language_codes', ['ms'])
            ->assertSet('language_codes', ['ms']);
    });

    it('uses a bounded public speaker lookup and accepts multiple selections', function (): void {
        $speaker = Person::factory()->create(['name' => 'Native Speaker Lookup', 'status' => 'verified']);
        $other = Person::factory()->create(['name' => 'Native Speaker Two', 'status' => 'verified']);

        $this->getJson(route('events.filter-options', ['field' => 'person_ids', 'q' => 'Native Speaker']))
            ->assertOk()
            ->assertJsonStructure(['data' => [(string) $speaker->getKey(), (string) $other->getKey()]]);

        Livewire::test(Index::class)
            ->assertSee('id="event-filter-person_ids"', false)
            ->set('filterData.person_ids', [(string) $speaker->getKey(), (string) $other->getKey()])
            ->assertSet('person_ids', [(string) $speaker->getKey(), (string) $other->getKey()]);
    });

    it('renders the native sidebar field set without internal search scopes', function (): void {
        $geo = createTestPackageGeography('Native Selangor', 'Native Petaling', 'Native Subdistrict');

        $component = Livewire::withQueryParams([
            'country_id' => (string) $geo['country']->getKey(),
            'state_id' => (string) $geo['state']->getKey(),
        ])->test(Index::class)
            ->set('filterData.date_shortcut', 'custom');

        foreach ([
            'country_id',
            'state_id',
            'area_assignments-administrative_district',
            'area_assignments-administrative_subdivision',
            'event_category_ids',
            'event_format',
            'person_ids',
        ] as $name) {
            $component->assertSee('id="event-filter-'.$name.'"', false);
        }

        $component->assertSee('x-model="draft.starts_after"', false)
            ->assertSee('x-model="draft.starts_before"', false)
            ->assertDontSee('wire:model.live="filterData.search_include_institutions"', false)
            ->assertDontSee('wire:model.live="filterData.search_include_persons"', false)
            ->assertDontSee('wire:model.live="filterData.search_include_references"', false);

        expect($component->instance()->areaControls())->toHaveKeys(['administrative_division', 'postal_locality', 'administrative_district', 'administrative_subdivision']);
    });

    it('updates the native sort selector through the validated listing action', function (): void {
        Livewire::test(Index::class)
            ->call('setSort', 'popular')
            ->assertSet('sort', 'popular')
            ->assertSet('filterData.sort', 'popular')
            ->call('setSort', 'invalid')
            ->assertSet('sort', 'popular');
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
            // The section key is Malay "Penceramah", translated for the English locale.
            ->assertSee('Speaker')
            ->assertSee('Cari atau pilih penceramah...')
            ->assertSee('Topik & rujukan')
            ->assertSee('Lokasi majlis');
    });

    it('loads broad topics lazily in the events index filter', function (): void {
        app(EventTopicSeeder::class)->run();

        Livewire::test(Index::class)
            ->assertSee('id="event-filter-domain_tag_ids"', false)
            ->assertSee('Topic / field')
            ->assertSee('options: {}', false);

        $this->getJson(route('events.filter-options', ['field' => 'domain_tag_ids', 'q' => '']))
            ->assertOk()
            ->assertJsonCount(0, 'data');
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
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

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
                'delivery_mode' => EventFormat::InPerson,
                'published_at' => now(),
                'starts_at' => now()->addDays(1),
            ]);

        $component = Livewire::test(Index::class);

        $component
            ->assertSee('Surau Taman Melawati')
            ->assertSee('Taman Melawati, Selangor');
    });
});

it('applies a bounded independent facet draft in one server action without overwriting the search', function (): void {
    Livewire::test(Index::class)
        ->set('filterData.search', 'Tafsir')
        ->call('applyFilterDraft', [
            'search' => 'ignored',
            'language_codes' => ['ms'],
            'gender' => 'men_only',
            'time_scope' => 'past',
        ])
        ->assertSet('search', 'Tafsir')
        ->assertSet('language_codes', ['ms'])
        ->assertSet('time_scope', 'past');
});
