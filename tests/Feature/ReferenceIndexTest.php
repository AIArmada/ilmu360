<?php

use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use App\Features\Events\Models\Event;
use App\Features\Persons\Models\Person;
use App\Features\References\Api\ReferenceWorkflow;
use App\Features\References\Models\Reference;
use App\Features\References\Queries\ReferenceDirectoryQuery;
use App\Features\References\Services\ReferenceSearchService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

use function Pest\Laravel\get;

beforeEach(function (): void {
    config()->set('scout.driver', 'null');
});

it('renders the public reference index hero and search copy', function () {
    app()->setLocale('ms');

    get('/rujukan')
        ->assertSuccessful()
        ->assertSee(__('Discover sources of'))
        ->assertSee(__('knowledge you can trust'))
        ->assertSee(__('Search references...'));
});

it('searches published verified and pending references by title', function () {
    Reference::factory()->create([
        'title' => 'Riyadhus Solihin Terjemahan',
        'status' => 'verified',
    ]);

    Reference::factory()->create([
        'title' => 'Bulughul Maram',
        'status' => 'verified',
    ]);

    get('/rujukan?search='.urlencode('riyadhus'))
        ->assertSuccessful()
        ->assertSee('Riyadhus Solihin Terjemahan')
        ->assertDontSee('Bulughul Maram')
        ->assertSee('data-search-query="riyadhus"', false)
        ->assertSee('wire:loading.delay.short', false)
        ->assertSee('wire:target="search"', false)
        ->assertSee(__('Searching…'));
});

it('filters the reference directory to followed references', function () {
    $user = User::factory()->create();
    $followedReference = Reference::factory()->create([
        'title' => 'Rujukan Diikuti Filter',
        'status' => 'verified',
    ]);
    $otherReference = Reference::factory()->create([
        'title' => 'Rujukan Lain Filter',
        'status' => 'verified',
    ]);

    $user->follow($followedReference);

    $this->actingAs($user);

    get('/rujukan?followed_only=1')
        ->assertSuccessful()
        ->assertSee('Rujukan Diikuti Filter')
        ->assertDontSee('Rujukan Lain Filter')
        ->assertSee('data-followed-filter', false);
});

it('keeps the followed reference filter active across search', function () {
    $user = User::factory()->create();
    $followedReference = Reference::factory()->create([
        'title' => 'Rujukan Diikuti Carian',
        'status' => 'verified',
    ]);
    $otherReference = Reference::factory()->create([
        'title' => 'Rujukan Lain Carian',
        'status' => 'verified',
    ]);

    $user->follow($followedReference);

    Livewire::actingAs($user)
        ->test('pages.references.index')
        ->set('followed_only', true)
        ->set('search', 'Carian')
        ->assertSee('Rujukan Diikuti Carian')
        ->assertDontSee('Rujukan Lain Carian');
});

it('only lists published verified and pending references on the public index', function () {
    Reference::factory()->create([
        'title' => 'Rujukan Sah Paparan',
        'status' => 'verified',
    ]);

    Reference::factory()->create([
        'title' => 'Rujukan Menunggu Semakan',
        'status' => 'pending',
    ]);

    Reference::factory()->create([
        'title' => 'Rujukan Tidak Aktif',
        'status' => 'inactive',
    ]);

    Reference::factory()->pending()->unpublished()->create([
        'title' => 'Rujukan Belum Diterbitkan',
    ]);

    get('/rujukan')
        ->assertSuccessful()
        ->assertSee('Rujukan Sah Paparan')
        ->assertSee('Rujukan Menunggu Semakan')
        ->assertDontSee('Rujukan Tidak Aktif')
        ->assertDontSee('Rujukan Belum Diterbitkan');

    Livewire::test('pages.references.index', ['search' => 'Rujukan Menunggu Semakan'])
        ->assertSee('Rujukan Menunggu Semakan');

    Livewire::test('pages.references.index', ['search' => 'Rujukan Belum Diterbitkan'])
        ->assertSee('data-search-total="0"', false)
        ->assertSee(__('No references found'));
});

it('shows the reference empty state and clear icon button', function () {
    get('/rujukan?search=zzzzzzzzz')
        ->assertSuccessful()
        ->assertSee(__('No references found'))
        ->assertSee(__('We couldn\'t find any references matching your search.'))
        ->assertSee('aria-label="Clear search"', false);
});

it('renders every matching reference in the index', function () {
    $searchPrefix = 'Jumlah Rujukan Ujian';

    Reference::factory()->count(2)->create([
        'title' => $searchPrefix,
        'status' => 'verified',
    ]);

    $response = get('/rujukan?search='.urlencode($searchPrefix))
        ->assertSuccessful()
        ->assertSee('Direktori Rujukan');

    expect(substr_count($response->getContent(), 'wire:key="reference-'))->toBe(2);
});

it('skips the search query for short reference queries', function () {
    Reference::factory()->create([
        'title' => 'Riyadhus Solihin Terjemahan',
        'status' => 'verified',
    ]);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->toRawSql();
    });

    get('/rujukan?search='.urlencode('ri'))
        ->assertSuccessful()
        ->assertSee(__('Continue typing to search'))
        ->assertDontSee('Riyadhus Solihin Terjemahan');

    $likeQueries = collect($queries)
        ->filter(static fn (string $query): bool => str_contains(strtolower($query), '"title" like'));

    expect($likeQueries)->toBeEmpty();
});

it('scopes reference index media loads to cover collections', function () {
    Reference::factory()->create([
        'title' => 'Rujukan Sampul Depan',
        'status' => 'verified',
    ]);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->toRawSql();
    });

    get('/rujukan')->assertSuccessful();

    $mediaQueries = collect($queries)
        ->filter(static fn (string $query): bool => str_contains($query, '"media"'));

    expect($mediaQueries)->not->toBeEmpty()
        ->and($mediaQueries->every(
            static fn (string $query): bool => str_contains($query, '"collection_name"')
                && str_contains($query, 'front_cover')
                && str_contains($query, 'back_cover'),
        ))->toBeTrue();
});

it('shows the reference card placeholder when no cover is available', function () {
    Reference::factory()->create([
        'title' => 'Rujukan Tanpa Sampul',
        'status' => 'verified',
    ]);

    get('/rujukan')
        ->assertSuccessful()
        ->assertSee(asset('images/placeholders/reference-portrait-v1.webp'), false);
});

it('renders multiple reference authors on separate rows', function () {
    $firstAuthor = Person::factory()->create(['name' => 'Imam al-Nawawi']);
    $secondAuthor = Person::factory()->create(['name' => 'Ibn Hajar al-Asqalani']);

    app(ReferenceWorkflow::class)->saveFromAdmin([
        'title' => 'Rujukan Dua Penulis',
        'type' => 'book',
        'record_kind' => 'work',
        'author_ids' => [(string) $firstAuthor->getKey(), (string) $secondAuthor->getKey()],
        'status' => 'verified',
    ]);

    get('/rujukan')
        ->assertSuccessful()
        ->assertSee('<p>Imam al-Nawawi</p>', false)
        ->assertSee('<p>Ibn Hajar al-Asqalani</p>', false);
});

it('refreshes cached reference search results when a reference becomes verified', function () {
    $reference = Reference::factory()->create([
        'title' => 'Rujukan Menunggu Pengesahan',
        'status' => 'rejected',
    ]);
    $searchService = app(ReferenceSearchService::class);

    expect($searchService->publicSearchIds('menunggu pengesahan'))
        ->not->toContain((string) $reference->id);

    $reference->update(['status' => 'verified']);

    expect($searchService->publicSearchIds('menunggu pengesahan'))
        ->toContain((string) $reference->id);
});

it('shows the nearest upcoming public majlis on reference cards', function () {
    $reference = Reference::factory()->create([
        'title' => 'Rujukan Majlis Terdekat',
    ]);

    $laterEvent = Event::factory()->create([
        'title' => 'Majlis Rujukan Lebih Lewat',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDays(7),
    ]);
    $laterEvent->references()->attach($reference->id);

    $nearestEvent = Event::factory()->create([
        'title' => 'Majlis Rujukan Terdekat',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDays(2),
    ]);
    $nearestEvent->references()->attach($reference->id);

    $pastEvent = Event::factory()->create([
        'title' => 'Majlis Rujukan Lalu',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDays(8),
        'starts_at' => now()->subDays(7),
    ]);
    $pastEvent->references()->attach($reference->id);

    $component = Livewire::test('pages.references.index');

    $listedReference = collect($component->instance()->references->items())
        ->firstWhere('id', $reference->id);
    $listedReferenceDate = CarbonImmutable::parse(
        (string) data_get($listedReference, 'next_event_starts_at'),
        'UTC',
    );

    $component
        ->assertSee('data-next-event', false)
        ->assertSee('href="'.route('events.show', $nearestEvent).'"', false)
        ->assertSee(__('Next event'))
        ->assertSee(UserDateTimeFormatter::translatedFormat($listedReferenceDate, 'j M'))
        ->assertDontSee(UserDateTimeFormatter::translatedFormat($listedReferenceDate, 'j M Y'))
        ->assertSee('Majlis Rujukan Terdekat')
        ->assertDontSee('Majlis Rujukan Lebih Lewat')
        ->assertDontSee('Majlis Rujukan Lalu')
        ->assertSee('2 '.__('Upcoming Events'));

    expect($listedReference)->not->toBeNull()
        ->and($listedReference?->next_event_slug)->toBe($nearestEvent->slug)
        ->and($listedReference?->next_event_title)->toBe('Majlis Rujukan Terdekat')
        ->and($listedReference?->next_event_starts_at)->not->toBeNull();
});

it('allows authenticated users to follow and unfollow a reference from the directory card', function () {
    $user = User::factory()->create();
    $reference = Reference::factory()->create([
        'title' => 'Rujukan Ikutan Direktori',
        'status' => 'verified',
    ]);

    $component = Livewire::actingAs($user)
        ->test('pages.references.index')
        ->assertSee('<article', false)
        ->assertSee('data-follow-state="not-following"', false)
        ->assertSee('aria-label="Ikuti"', false)
        ->assertSee('wire:click.stop.prevent="toggleFollow(\''.$reference->id.'\')"', false)
        ->call('toggleFollow', (string) $reference->id)
        ->assertSee('data-follow-state="following"', false)
        ->assertSee('aria-pressed="true"', false);

    expect($user->isFollowing($reference))->toBeTrue();

    $component
        ->call('toggleFollow', (string) $reference->id)
        ->assertSee('data-follow-state="not-following"', false)
        ->assertSee('aria-pressed="false"', false);

    expect($user->isFollowing($reference))->toBeFalse();
});

it('hydrates an existing reference follow in the directory card', function () {
    $user = User::factory()->create();
    $reference = Reference::factory()->create([
        'title' => 'Rujukan Telah Diikuti',
        'status' => 'verified',
    ]);

    $user->follow($reference);

    Livewire::actingAs($user)
        ->test('pages.references.index')
        ->assertSee('data-follow-state="following"', false)
        ->assertSee('aria-pressed="true"', false)
        ->assertSee('fill="currentColor"', false);
});

it('shows a trust badge only on verified reference cards', function () {
    Reference::factory()->create(['title' => 'Rujukan Sah', 'status' => 'verified']);
    Reference::factory()->create(['title' => 'Rujukan Semakan', 'status' => 'pending']);

    $response = get('/rujukan')->assertSuccessful()->assertSee('Rujukan Sah')->assertSee('Rujukan Semakan');

    expect(substr_count($response->getContent(), 'data-testid="reference-verified-badge"'))->toBe(1);
});

it('scopes the reference search and results to the reference-results island', function () {
    get('/rujukan')
        ->assertSuccessful()
        ->assertSee('aria-controls="reference-results"', false)
        ->assertSee('id="reference-results"', false)
        ->assertSee('name=reference-results', false);
});

it('scrolls reference pagination to the results region', function () {
    foreach (range(1, 13) as $index) {
        Reference::factory()->create([
            'title' => sprintf('Rujukan Skrol %02d', $index),
            'status' => 'verified',
        ]);
    }

    get('/rujukan')
        ->assertSuccessful()
        ->assertSee('const targetSelector = &#039;#reference-results&#039;;', false);
});

it('keeps the followed reference scope during typo tolerant search', function () {
    $user = User::factory()->create();
    $followed = Reference::factory()->create([
        'title' => 'Bulugh al-Maram',
        'status' => 'verified',
    ]);
    Reference::factory()->create([
        'title' => 'Bulugh al-Maram Other Edition',
        'status' => 'verified',
    ]);

    $user->follow($followed);

    Livewire::actingAs($user)
        ->test('pages.references.index')
        ->set('followed_only', true)
        ->set('search', 'Bulugh al Mram')
        ->assertSee('Bulugh al-Maram')
        ->assertDontSee('Bulugh al-Maram Other Edition');
});

it('does not match public references through a nonpublic author in direct or fuzzy search', function (): void {
    $author = Person::factory()->create(['name' => 'Zamharir Quthub', 'status' => 'verified']);

    app(ReferenceWorkflow::class)->saveFromAdmin([
        'title' => 'Risalah Mengenal Adab',
        'type' => 'book',
        'record_kind' => 'work',
        'author_ids' => [(string) $author->getKey()],
        'status' => 'verified',
    ]);

    $service = app(ReferenceSearchService::class);
    $query = Reference::query()->active();

    expect($service->applyPublicSearch(clone $query, 'zamharir')->count())->toBe(1)
        ->and($service->applyPublicFuzzySearch(clone $query, 'zamharr')->count())->toBe(1);

    $author->update(['status' => 'rejected']);

    expect($service->applyPublicSearch(clone $query, 'zamharir')->count())->toBe(0)
        ->and($service->applyPublicFuzzySearch(clone $query, 'zamharr')->count())->toBe(0);
});

it('matches inherited author names through public works editions and parts without duplicate rows', function (): void {
    $author = Person::factory()->create(['name' => 'Quthb Zamharir Unique', 'status' => 'verified']);
    $work = Reference::factory()->withAuthors([(string) $author->getKey()])->create(['title' => 'Original Text', 'type' => 'book']);
    $edition = Reference::factory()->edition()->create(['title' => 'Edited Text', 'parent_id' => $work->getKey()]);
    $part = Reference::factory()->part('volume')->create(['title' => 'Text Volume', 'parent_id' => $edition->getKey()]);
    $service = app(ReferenceSearchService::class);

    $matchedIds = $service->applyPublicSearch(Reference::query()->active(), 'zamharir')->pluck('references.id')->all();

    expect($matchedIds)->toEqualCanonicalizing([$work->getKey(), $edition->getKey(), $part->getKey()]);

    $fuzzy = $service->applyPublicFuzzySearch(Reference::query()->active()->select('references.id'), 'zamharr');

    expect(substr_count($fuzzy->toSql(), 'join "persons" as "reference_author_person"'))->toBe(1)
        ->and($fuzzy->pluck('references.id')->all())->toEqualCanonicalizing([$work->getKey(), $edition->getKey(), $part->getKey()])
        ->and((clone $fuzzy)->reorder()->count())->toBe(3);

    $edition->update(['status' => 'rejected']);

    expect($service->applyPublicSearch(Reference::query()->active(), 'zamharir')->pluck('references.id')->all())->toBe([$work->getKey()])
        ->and($fuzzy->pluck('references.id')->all())->toBe([$work->getKey()]);

    $author->update(['status' => 'rejected']);

    expect($fuzzy->pluck('references.id')->all())->toBeEmpty();
});

it('never renders a revoked author or authorship inherited through a nonpublic reference', function (): void {
    $author = Person::factory()->create(['name' => 'Private Author Quthub', 'status' => 'verified']);
    $work = Reference::factory()->withAuthors([(string) $author->getKey()])->create(['title' => 'Reference Visibility Work', 'type' => 'book']);
    $edition = Reference::factory()->edition()->create(['title' => 'Reference Visibility Edition', 'parent_id' => $work->getKey()]);
    $part = Reference::factory()->part('volume')->create(['title' => 'Reference Visibility Part', 'parent_id' => $edition->getKey()]);

    get('/rujukan?search='.urlencode('Reference Visibility'))
        ->assertSuccessful()
        ->assertSee('Private Author Quthub');

    $author->update(['status' => 'rejected']);

    get('/rujukan?search='.urlencode('Reference Visibility'))
        ->assertSuccessful()
        ->assertSee('Reference Visibility Work')
        ->assertDontSee('Private Author Quthub');

    get(route('references.show', $work))
        ->assertSuccessful()
        ->assertDontSee('Private Author Quthub');

    $author->update(['status' => 'verified']);
    $edition->update(['status' => 'rejected']);

    get('/rujukan?search='.urlencode('Reference Visibility Part'))
        ->assertSuccessful()
        ->assertSee('Reference Visibility Part')
        ->assertDontSee('Private Author Quthub');

    get(route('references.show', $part))
        ->assertSuccessful()
        ->assertDontSee('Private Author Quthub');
});

it('preserves repeated-token reference matches without repeating identical SQL predicates', function (): void {
    $reference = Reference::factory()->create(['title' => 'Quthub Study']);
    $service = app(ReferenceSearchService::class);
    $query = $service->applyPublicSearch(Reference::query()->active(), 'quthub quthub');

    expect($query->pluck('references.id')->all())->toBe([$reference->getKey()]);
});

it('evaluates each author-name candidate set once per distinct search pattern', function (): void {
    $author = Person::factory()->create(['name' => 'Quthub CandidateSet', 'status' => 'verified']);
    $work = Reference::factory()->withAuthors([(string) $author->getKey()])->create(['title' => 'Candidate Work', 'type' => 'book']);
    $edition = Reference::factory()->edition()->create(['title' => 'Candidate Edition', 'parent_id' => $work->getKey()]);
    $part = Reference::factory()->part('volume')->create(['title' => 'Candidate Part', 'parent_id' => $edition->getKey()]);
    $query = app(ReferenceSearchService::class)->applyPublicSearch(Reference::query()->active(), 'candidateset');

    expect(substr_count($query->toSql(), 'join "persons" as "reference_author_person"'))->toBe(1)
        ->and($query->pluck('references.id')->all())->toEqualCanonicalizing([$work->getKey(), $edition->getKey(), $part->getKey()]);

    $edition->update(['status' => 'rejected']);

    expect($query->pluck('references.id')->all())->toBe([$work->getKey()]);
});

it('selects an exact ranked reference page and total without repeating author ranking', function (): void {
    config()->set('discovery.search.driver', 'database');
    $first = Reference::factory()->create(['title' => 'Bulugh al Maram Alpha', 'status' => 'verified', 'published_at' => now()]);
    $second = Reference::factory()->create(['title' => 'Bulugh al Maram Beta', 'status' => 'verified', 'published_at' => now()]);
    $directory = app(ReferenceDirectoryQuery::class);
    $paginate = fn (int $page) => $directory->paginate(
        search: 'Bulugh al Mram',
        followedOnly: true,
        followingReferenceIds: [(string) $first->getKey(), (string) $second->getKey()],
        page: $page,
        paginationMeta: ['path' => '/rujukan', 'query' => []],
        perPage: 1,
    );

    DB::enableQueryLog();

    try {
        DB::flushQueryLog();
        $page = $paginate(1);
        $ranked = collect(DB::getQueryLog())->pluck('query')
            ->filter(static fn (string $sql): bool => str_contains($sql, 'fuzzy_author_scores'));
        $next = $paginate(2);
        $empty = $paginate(3);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($page->total())->toBe(2)
        ->and($page->count())->toBe(1)
        ->and($next->total())->toBe(2)
        ->and($next->count())->toBe(1)
        ->and($page->items()[0]->getKey())->not->toBe($next->items()[0]->getKey())
        ->and($empty->total())->toBe(2)
        ->and($empty->items())->toBeEmpty()
        ->and($ranked)->toHaveCount(1)
        ->and($ranked->first())->toContain('count(*) over () as matching_total')
        ->and($page->items()[0]->getAttributes())->not->toHaveKey('matching_total')
        ->and($page->items()[0]->getRawOriginal())->not->toHaveKey('matching_total');
});
