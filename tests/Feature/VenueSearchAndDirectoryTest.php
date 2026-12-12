<?php

declare(strict_types=1);

use App\Features\Events\Api\EventScheduleReads;
use App\Features\Events\Models\Event;
use App\Features\Places\Actions\Venues\CreateVenueAction;
use App\Features\Places\Actions\Venues\SaveVenueAction;
use App\Features\Places\Api\Enums\VenueType;
use App\Features\Places\Models\Venue;
use App\Features\Places\Queries\VenueDirectoryQuery;
use App\Features\Places\Services\VenueSearchService;
use App\Shared\Cache\DiscoveryCache;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\get;

beforeEach(function (): void {
    Cache::flush();
});

it('caches public venue search and fuzzy search ids and busts when venues change', function (): void {
    $venue = Venue::factory()->create([
        'name' => 'Dewan Al-Ghazali',
        'status' => 'verified',
    ]);

    $service = app(VenueSearchService::class);

    expect($service->publicSearchIds('Ghazali'))->toContain((string) $venue->id)
        ->and($service->publicFuzzySearchIds('Ghzali'))->toContain((string) $venue->id);

    $cache = app(DiscoveryCache::class);
    $versionBefore = $cache->version((string) config('discovery.cache.versions.venues_search'));

    $newVenue = Venue::factory()->create([
        'name' => 'Dewan Al-Ghazali Baru',
        'status' => 'verified',
    ]);

    $versionAfter = $cache->version((string) config('discovery.cache.versions.venues_search'));

    expect($versionAfter)->not->toBe($versionBefore)
        ->and($service->publicSearchIds('Ghazali'))->toContain((string) $newVenue->id);

    $newVenue->delete();

    expect($cache->version((string) config('discovery.cache.versions.venues_search')))->not->toBe($versionAfter)
        ->and($service->publicSearchIds('Ghazali'))->not->toContain((string) $newVenue->id);
});

it('infers totals for a short first venue page and scopes media eager loading to main and cover', function (): void {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $venue = Venue::factory()->create([
        'name' => 'Dewan Media Terhad',
        'venue_type' => VenueType::Dewan,
        'status' => 'verified',
    ]);

    $venue->addMedia(UploadedFile::fake()->image('cover.jpg'))->toMediaCollection('cover');
    $venue->addMedia(UploadedFile::fake()->image('gallery.jpg'))->toMediaCollection('gallery');

    Venue::factory()->create([
        'name' => 'Auditorium Media Lain',
        'venue_type' => VenueType::Auditorium,
        'status' => 'verified',
    ]);

    DB::enableQueryLog();
    DB::flushQueryLog();

    $paginator = app(VenueDirectoryQuery::class)->paginate(
        search: null,
        countryId: null,
        stateId: null,
        areas: [],
        venueType: VenueType::Dewan->value,
        page: 1,
        paginationMeta: ['path' => '/tempat', 'query' => []],
    );

    $queryLog = collect(DB::getQueryLog());
    $queries = $queryLog->pluck('query');
    DB::disableQueryLog();

    $mediaEntries = $queryLog->filter(static fn (array $entry): bool => str_contains((string) $entry['query'], '"media"'));
    /** @var Venue|null $hydratedVenue */
    $hydratedVenue = $paginator->items()[0] ?? null;

    expect($paginator->total())->toBe(1)
        ->and(collect($paginator->items())->pluck('id')->all())->toBe([(string) $venue->id])
        ->and($queries->filter(static fn (string $sql): bool => str_contains($sql, 'count(*) over ()')))->toBeEmpty()
        ->and($queries->filter(static fn (string $sql): bool => str_contains($sql, 'count(*) as "aggregate"')))->toBeEmpty()
        ->and($mediaEntries)->not->toBeEmpty()
        ->and($mediaEntries->every(
            static fn (array $entry): bool => str_contains((string) $entry['query'], '"collection_name" in')
                && in_array('main', $entry['bindings'] ?? [], true)
                && in_array('cover', $entry['bindings'] ?? [], true),
        ))->toBeTrue()
        ->and($hydratedVenue?->media->pluck('collection_name')->all())->toBe(['cover']);
});

it('supports fuzzy venue search in the public directory', function (): void {
    Venue::factory()->create([
        'name' => 'Dewan Riyadhus Solihin',
        'status' => 'verified',
    ]);

    get('/tempat?search=Riyadhsu')
        ->assertSuccessful()
        ->assertSee('Dewan Riyadhus Solihin');
});

it('keeps same-name venues in stable order across directory and search pages', function (): void {
    $venues = collect(range(1, 3))->map(static fn (int $index): Venue => Venue::factory()->create([
        'name' => 'Dewan Pagination Identical',
        'slug' => 'dewan-pagination-identical-'.$index,
        'venue_type' => VenueType::Dewan,
        'status' => 'verified',
    ]));
    $expected = $venues->pluck('id')->sort()->values()->all();
    $directory = app(VenueDirectoryQuery::class);

    foreach ([[null, null], ['Pagination Identical', null], ['Pagination Identical', VenueType::Dewan->value]] as [$search, $type]) {
        $actual = [];

        foreach (range(1, 3) as $page) {
            $result = $directory->paginate(
                search: $search,
                countryId: null,
                stateId: null,
                venueType: $type,
                page: $page,
                perPage: 1,
            );

            expect($result->total())->toBe(3);
            $actual = array_merge($actual, collect($result->items())->pluck('id')->all());
        }

        expect($actual)->toBe($expected);
    }
});

it('retains fuzzy venue matches beyond the configured search batch size', function (): void {
    config()->set('discovery.search.result_limit', 50);

    $venues = collect(range(1, 51))->map(static fn (int $index): Venue => Venue::factory()->create([
        'name' => 'Dewan Samadx',
        'slug' => 'dewan-samadx-'.$index,
        'status' => 'verified',
    ]));

    $ids = app(VenueSearchService::class)->publicFuzzySearchIds('Dewan Samadx');

    expect($ids)->toBe($venues->pluck('id')->sort()->values()->all());
});

it('applies venue type before fuzzy candidate scoring', function (): void {
    $venue = Venue::factory()->create([
        'name' => 'Dewan Riyadhus Solihin',
        'venue_type' => VenueType::Dewan,
        'status' => 'verified',
    ]);

    $result = app(VenueDirectoryQuery::class)->paginate(
        search: 'Riyadhsu',
        countryId: null,
        stateId: null,
        venueType: VenueType::Dewan->value,
        page: 1,
    );

    expect($result->total())->toBe(1)
        ->and($result->items()[0]->getKey())->toBe($venue->getKey());
});

it('paginates unfiltered direct venue search in SQL without loading every matching id', function (): void {
    foreach (range(1, 15) as $index) {
        Venue::factory()->create([
            'name' => sprintf('Dewan Bounded Fixture %02d', $index),
            'status' => 'verified',
        ]);
    }

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $result = app(VenueDirectoryQuery::class)->paginate(
            search: 'Bounded Fixture',
            countryId: null,
            stateId: null,
            page: 2,
        );
        $queries = collect(DB::getQueryLog())->pluck('query');
    } finally {
        DB::disableQueryLog();
    }

    expect($result->total())->toBe(15)
        ->and($result->count())->toBe(3)
        ->and($queries->filter(static fn (string $sql): bool => str_contains($sql, 'select "venues"."id" from')))->toBeEmpty();
});

it('publishes canonical venue creation through the normal status and discovery lifecycle without an address', function (): void {
    $service = app(VenueSearchService::class);
    $cache = app(DiscoveryCache::class);
    $versionKey = (string) config('discovery.cache.versions.venues_search');
    $version = $cache->version($versionKey);

    expect($service->publicSearchIds('Zalnuvik Venue'))->toBeEmpty();

    $venue = app(SaveVenueAction::class)->handle([
        'name' => 'Zalnuvik Venue',
        'type' => VenueType::Dewan->value,
        'status' => 'verified',
        'visibility' => 'public',
    ]);

    expect($venue->verified_at)->not->toBeNull()
        ->and($venue->last_state_change_at)->not->toBeNull()
        ->and($cache->version($versionKey))->not->toBe($version)
        ->and($service->publicSearchIds('Zalnuvik Venue'))->toContain((string) $venue->getKey());
});

it('excludes private venues from browse, direct and fuzzy search even after a public search was cached', function (): void {
    $public = Venue::factory()->create([
        'name' => 'Zalnuvik Visibility Public',
        'venue_type' => VenueType::Dewan,
        'status' => 'verified',
        'visibility' => 'public',
    ]);
    $private = Venue::factory()->create([
        'name' => 'Zalnuvik Visibility Private',
        'venue_type' => VenueType::Dewan,
        'status' => 'verified',
        'visibility' => 'private',
    ]);

    $directory = app(VenueDirectoryQuery::class);
    $search = app(VenueSearchService::class);
    $publicId = (string) $public->getKey();
    $privateId = (string) $private->getKey();

    $browse = $directory->paginate(search: null, countryId: null, stateId: null, venueType: VenueType::Dewan->value, perPage: 50);
    $direct = $directory->paginate(search: 'Zalnuvik Visibility', countryId: null, stateId: null);
    $fuzzy = $directory->paginate(search: 'Zalnuvk Visibility', countryId: null, stateId: null);

    expect(collect($browse->items())->pluck('id')->all())->toContain($publicId)->not->toContain($privateId)
        ->and($direct->total())->toBe(1)
        ->and(collect($direct->items())->pluck('id')->all())->toBe([$publicId])
        ->and($fuzzy->total())->toBe(1)
        ->and(collect($fuzzy->items())->pluck('id')->all())->toBe([$publicId])
        ->and($search->publicSearchIds('Zalnuvik Visibility'))->toBe([$publicId])
        ->and($search->publicFuzzySearchIds('Zalnuvik Visibility'))->toBe([$publicId]);

    app(SaveVenueAction::class)->handle(['visibility' => 'private'], $public);

    expect($search->publicSearchIds('Zalnuvik Visibility'))->toBeEmpty()
        ->and($search->publicFuzzySearchIds('Zalnuvik Visibility'))->toBeEmpty()
        ->and($directory->paginate(search: 'Zalnuvik Visibility', countryId: null, stateId: null)->total())->toBe(0);
});

it('uses the canonical status and discovery lifecycle for pending quick-add venues', function (): void {
    $cache = app(DiscoveryCache::class);
    $versionKey = (string) config('discovery.cache.versions.venues_search');
    $version = $cache->version($versionKey);

    $venue = app(CreateVenueAction::class)->handle([
        'name' => 'Zalnuvik Quick Add Venue',
        'type' => VenueType::Dewan->value,
        'address' => [],
    ]);

    expect($venue->status)->toBe('pending')
        ->and($venue->visibility)->toBe('public')
        ->and($venue->last_state_change_at)->not->toBeNull()
        ->and($venue->verified_at)->toBeNull()
        ->and($cache->version($versionKey))->not->toBe($version)
        ->and(app(VenueSearchService::class)->publicSearchIds('Zalnuvik Quick Add Venue'))->toBeEmpty();

    $this->getJson(route('api.client.catalogs.venues', ['q' => 'Zalnuvik Quick Add Venue']))
        ->assertOk()
        ->assertJsonPath('data.0.id', (string) $venue->getKey());
});

it('counts only publicly reachable event occurrences for venue directory cards', function (): void {
    $venue = Venue::factory()->create(['status' => 'verified', 'visibility' => 'public']);
    $attributes = [
        'default_venue_id' => $venue->getKey(),
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ];
    Event::factory()->create($attributes);
    $hiddenSchedule = Event::factory()->create($attributes);
    $hiddenSchedule->occurrences()->update(['visibility' => 'private']);
    Event::factory()->create([...$attributes, 'visibility' => 'private']);

    $id = (string) $venue->getKey();

    expect(app(EventScheduleReads::class)->venueEventCounts([$id]))->toBe([$id => 1]);
});
