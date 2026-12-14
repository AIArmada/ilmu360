<?php

use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use AIArmada\Persons\Enums\AssignmentStatus;
use AIArmada\Persons\Enums\Gender;
use AIArmada\Persons\Enums\PersonNameType;
use AIArmada\Persons\Features\Identity\Models\PersonName;
use AIArmada\Persons\Features\Titles\Models\Title;
use AIArmada\Persons\Features\Titles\Models\TitleAssignment;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SubmitPerson;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Actions\Authoring\SyncEventKeyPeopleAction;
use App\Features\Events\Api\EventScheduleReads;
use App\Features\Events\Models\Event;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Services\PersonSearchService;
use App\Models\User;
use App\Platform\Language\Models\Language;
use Carbon\CarbonImmutable;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\get;

it('can search persons case-insensitively', function () {
    // Create persons with different cases
    $searchService = app(PersonSearchService::class);

    $person = Person::factory()->create([
        'name' => 'Samad Al-Bakri',
        'status' => 'verified',
    ]);

    $searchService->syncPersonRecord($person);

    Person::factory()->create([
        'name' => 'Ahmad Bin Ali',
        'status' => 'verified',
    ]);

    // Test with exact name
    get('/penceramah?search=Samad')
        ->assertSuccessful()
        ->assertSee('Samad')
        ->assertDontSee('Ahmad');

    // Test with lowercase name (should find Samad because of ILIKE fix)
    get('/penceramah?search=samad')
        ->assertSuccessful()
        ->assertSee('Samad')
        ->assertDontSee('Ahmad');
});

it('does not fuzzy-match a short query against a partial token like "al"', function () {
    $searchService = app(PersonSearchService::class);

    $alBakri = Person::factory()->create([
        'name' => 'Zulkifli Mohamad Al-Bakri',
        'status' => 'verified',
    ]);
    $searchService->syncPersonRecord($alBakri);

    $binAli = Person::factory()->create([
        'name' => 'Ahmad Bin Ali',
        'status' => 'verified',
    ]);
    $searchService->syncPersonRecord($binAli);

    get('/penceramah?search=ali')
        ->assertSuccessful()
        ->assertSee('Ahmad')
        ->assertDontSee('Zulkifli');
});

it('can search persons by formatted honorific and prenominal titles', function () {
    $person = Person::factory()->create([
        'name' => 'Aisyah Binti Hassan',
        'status' => 'verified',
    ]);

    $syeikhulMaqari = Title::query()->where('short_form', 'Syeikhul Maqari')->firstOrFail();

    TitleAssignment::query()->create([
        'titleable_type' => $person->getMorphClass(),
        'titleable_id' => $person->getKey(),
        'title_id' => $syeikhulMaqari->getKey(),
        'status' => AssignmentStatus::Active,
    ]);

    app(PersonSearchService::class)->syncPersonRecord($person->fresh());

    Person::factory()->create([
        'name' => 'Fatimah Binti Omar',
        'status' => 'verified',
    ]);

    get('/penceramah?search='.urlencode('syeikhul maqari'))
        ->assertSuccessful()
        ->assertSee('Aisyah Binti Hassan')
        ->assertDontSee('Fatimah Binti Omar');
});

it('can search persons by alternate names and refreshes when they change', function () {
    $person = Person::factory()->create([
        'name' => 'Muhammad Zaid Hassan',
        'status' => 'verified',
    ]);

    $alternateName = PersonName::query()->create([
        'person_id' => $person->getKey(),
        'name_type' => PersonNameType::Display,
        'full_name' => 'Ustaz Lama',
        'language_code' => 'ms',
        'is_primary' => false,
    ]);

    get('/penceramah?search='.urlencode('Lama'))
        ->assertSuccessful()
        ->assertSee('Muhammad Zaid Hassan');

    $alternateName->update(['full_name' => 'Ustaz Baharu']);

    get('/penceramah?search='.urlencode('Baharu'))
        ->assertSuccessful()
        ->assertSee('Muhammad Zaid Hassan');

    get('/penceramah?search='.urlencode('Lama'))
        ->assertSuccessful()
        ->assertDontSee('Muhammad Zaid Hassan');
});

it('filters by active status on public person index', function () {
    Person::factory()->create([
        'name' => 'Active Person',
        'status' => 'verified',
    ]);

    Person::factory()->create([
        'name' => 'Inactive Person',
        'status' => 'inactive',
    ]);

    get('/penceramah')
        ->assertSuccessful()
        ->assertSee('Active Person')
        ->assertDontSee('Inactive Person');
});

it('shows the total person count on the person index', function () {
    $searchService = app(PersonSearchService::class);
    $searchPrefix = 'Jumlah Penceramah Ujian';

    Person::factory()->count(2)->create([
        'name' => $searchPrefix,
        'status' => 'verified',
    ])->each(fn ($p) => $searchService->syncPersonRecord($p));

    get('/penceramah?search='.urlencode($searchPrefix))
        ->assertSuccessful()
        ->assertSee('Temui penceramah')
        ->assertSee('data-material="results-summary"', false)
        ->assertSee('2 penceramah ditemui');
});

it('allows authenticated users to follow and unfollow a speaker from the directory card', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'name' => 'Directory Follow Speaker',
        'status' => 'verified',
    ]);

    $component = Livewire::actingAs($user)
        ->test('pages.persons.index')
        ->assertSee('<article', false)
        ->assertSee('data-follow-state="not-following"', false)
        ->assertSee('aria-label="Ikuti"', false)
        ->assertSee('wire:click.stop.prevent="toggleFollow(\''.$person->id.'\')"', false)
        ->call('toggleFollow', (string) $person->id)
        ->assertSee('data-follow-state="following"', false)
        ->assertSee('aria-pressed="true"', false);

    expect($user->isFollowing($person))->toBeTrue();

    $component
        ->call('toggleFollow', (string) $person->id)
        ->assertSee('data-follow-state="not-following"', false)
        ->assertSee('aria-pressed="false"', false);

    expect($user->isFollowing($person))->toBeFalse();
});

it('hydrates an existing speaker follow in the directory card', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'name' => 'Already Followed Speaker',
        'status' => 'verified',
    ]);

    $user->follow($person);

    Livewire::actingAs($user)
        ->test('pages.persons.index')
        ->assertSee('data-follow-state="following"', false)
        ->assertSee('aria-pressed="true"', false)
        ->assertSee('fill="currentColor"', false);
});

it('filters the person directory to followed speakers', function () {
    $user = User::factory()->create();
    $followedPerson = Person::factory()->create([
        'name' => 'Followed Speaker Filter',
        'status' => 'verified',
    ]);
    $otherPerson = Person::factory()->create([
        'name' => 'Other Speaker Filter',
        'status' => 'verified',
    ]);

    $user->follow($followedPerson);

    Livewire::actingAs($user)
        ->test('pages.persons.index')
        ->set('followed_only', true)
        ->assertSee('Followed Speaker Filter')
        ->assertDontSee('Other Speaker Filter')
        ->assertSee('data-followed-filter', false)
        ->assertSee('aria-pressed="true"', false);
});

it('hides the suggestion button when a filter returns no speakers', function () {
    $user = User::factory()->create();
    $suggestionLink = 'inline-flex h-11 items-center justify-center gap-2.5 rounded-xl border-2 border-emerald-200';

    Livewire::actingAs($user)
        ->test('pages.persons.index')
        ->assertSee($suggestionLink, false)
        ->set('followed_only', true)
        ->assertSee(__('Clear filters'))
        ->assertDontSee($suggestionLink, false);
});

it('keeps the followed speaker filter active across search', function () {
    $user = User::factory()->create();
    $followedPerson = Person::factory()->create([
        'name' => 'Followed Search Speaker',
        'status' => 'verified',
    ]);
    $otherPerson = Person::factory()->create([
        'name' => 'Other Search Speaker',
        'status' => 'verified',
    ]);

    $user->follow($followedPerson);
    app(PersonSearchService::class)->syncPersonRecord($followedPerson);
    app(PersonSearchService::class)->syncPersonRecord($otherPerson);

    Livewire::actingAs($user)
        ->test('pages.persons.index')
        ->set('followed_only', true)
        ->set('search', 'Speaker')
        ->assertSee('Followed Search Speaker')
        ->assertDontSee('Other Search Speaker')
        ->assertSee('data-search-query="Speaker"', false);
});

it('ignores the followed speaker filter for guests', function () {
    Person::factory()->create([
        'name' => 'Guest Followed Speaker',
        'status' => 'verified',
    ]);

    get('/penceramah?followed_only=1')
        ->assertSuccessful()
        ->assertSee('Guest Followed Speaker');
});

it('redirects guests to login when trying to follow from a directory card', function () {
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    Livewire::test('pages.persons.index')
        ->call('toggleFollow', (string) $person->id)
        ->assertRedirect(route('login', ['redirect' => route('persons.index', absolute: false)]));
});

it('uses a stable random person order instead of alphabetical sorting', function () {
    $this->travelTo('2026-12-08 10:00:00');

    $firstAlphabetical = Person::factory()->create([
        'id' => '019a0000-0000-7000-8000-000000000001',
        'name' => 'Adam Penceramah Rawak',
        'status' => 'verified',
    ]);

    $secondAlphabetical = Person::factory()->create([
        'id' => '019a0000-0000-7000-8000-000000000002',
        'name' => 'Zaid Penceramah Rawak',
        'status' => 'verified',
    ]);

    $component = Livewire::test('pages.persons.index');

    $orderedIds = collect($component->instance()->persons->items())
        ->pluck('id')
        ->all();

    $expectedOrder = [$secondAlphabetical->id, $firstAlphabetical->id];

    expect(array_values(array_intersect($orderedIds, [$firstAlphabetical->id, $secondAlphabetical->id])))
        ->toBe($expectedOrder)
        ->and($expectedOrder)->not->toBe([$firstAlphabetical->id, $secondAlphabetical->id]);
});

it('sorts the directory alphabetically by given name when sort=name', function () {
    $alpha = Person::factory()->create(['name' => 'Aminah Binti Yusof', 'status' => 'verified']);
    $mid = Person::factory()->create(['name' => 'Mohd Faiz', 'status' => 'verified']);
    $zed = Person::factory()->create(['name' => 'Zarith Sofea', 'status' => 'verified']);

    $component = Livewire::test('pages.persons.index')->set('sort', 'name');

    $ordered = collect($component->instance()->persons->items())
        ->pluck('name')
        ->filter(static fn (string $name): bool => in_array($name, [$alpha->name, $mid->name, $zed->name], true))
        ->values()
        ->all();

    expect($ordered)->toBe([$alpha->name, $mid->name, $zed->name]);
});

it('filters the public directory by active speaker title', function () {
    $title = Title::query()->where('short_form', 'Ustazah')->firstOrFail();
    $matchingPerson = Person::factory()->create([
        'name' => 'Title Filter Match',
        'status' => 'verified',
    ]);
    $otherPerson = Person::factory()->create([
        'name' => 'Title Filter Other',
        'status' => 'verified',
    ]);

    $matchingPerson->titleAssignments()->delete();
    $otherPerson->titleAssignments()->delete();

    TitleAssignment::query()->create([
        'titleable_type' => $matchingPerson->getMorphClass(),
        'titleable_id' => $matchingPerson->getKey(),
        'title_id' => $title->getKey(),
        'status' => AssignmentStatus::Active,
    ]);

    Livewire::test('pages.persons.index')
        ->set('title_id', (string) $title->getKey())
        ->assertSee('Title Filter Match')
        ->assertDontSee('Title Filter Other');
});

it('filters the public directory by speaker language', function () {
    $language = Language::query()->firstOrFail();
    $matchingPerson = Person::factory()->create([
        'name' => 'Language Filter Match',
        'status' => 'verified',
    ]);
    $otherPerson = Person::factory()->create([
        'name' => 'Language Filter Other',
        'status' => 'verified',
    ]);

    $matchingPerson->languages()->sync([$language->getKey()]);
    $otherPerson->languages()->sync([]);

    Livewire::test('pages.persons.index')
        ->set('language_id', (string) $language->getKey())
        ->assertSee('Language Filter Match')
        ->assertDontSee('Language Filter Other');
});

it('filters the public directory by Malaysian state', function () {
    $selangor = createTestPackageGeography('Directory Selangor');
    $johor = createTestPackageGeography('Directory Johor');
    $matchingPerson = Person::factory()->create([
        'name' => 'State Filter Match',
        'status' => 'verified',
    ]);
    $otherPerson = Person::factory()->create([
        'name' => 'State Filter Other',
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($matchingPerson, $selangor['address']);
    syncPrimaryAddressForTest($otherPerson, $johor['address']);

    Livewire::test('pages.persons.index')
        ->set('state_id', (string) $selangor['state']->getKey())
        ->assertSee('State Filter Match')
        ->assertDontSee('State Filter Other');
});

it('renders the denormalized primary address state in the public directory', function (): void {
    $stateName = 'Negeri Paparan Direktori';
    $geography = createTestPackageGeography($stateName);
    $person = Person::factory()->create([
        'name' => 'Directory State Display',
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($person, $geography['address']);

    Livewire::test('pages.persons.index')
        ->assertSee('Directory State Display')
        ->assertSee($stateName);
});

it('resets pagination when filters change and preserves filter query strings', function () {
    $title = Title::query()->where('short_form', 'Ustazah')->firstOrFail();

    foreach (range(1, 13) as $index) {
        $person = Person::factory()->create([
            'name' => "Pagination Filter Match {$index}",
            'status' => 'verified',
        ]);

        $person->titleAssignments()->delete();

        TitleAssignment::query()->create([
            'titleable_type' => $person->getMorphClass(),
            'titleable_id' => $person->getKey(),
            'title_id' => $title->getKey(),
            'status' => AssignmentStatus::Active,
        ]);
    }

    $titleId = (string) $title->getKey();

    $component = Livewire::test('pages.persons.index')
        ->call('setPage', 2)
        ->assertSet('paginators.page', 2)
        ->set('title_id', $titleId)
        ->assertSet('paginators.page', 1)
        ->assertSet('title_id', $titleId);

    expect($component->instance()->persons->url(2))
        ->toContain('title_id='.$titleId);

    get('/penceramah?title_id='.urlencode($titleId))
        ->assertSuccessful()
        ->assertSee(trans_choice(':count active filter|:count active filters', 1, ['count' => 1]));
});

it('preserves direct remote search service relevance order', function () {
    $firstPerson = Person::factory()->create([
        'name' => 'Ranked Search First',
        'status' => 'verified',
    ]);
    $secondPerson = Person::factory()->create([
        'name' => 'Ranked Search Second',
        'status' => 'verified',
    ]);

    $searchService = Mockery::mock(PersonSearchService::class);
    $searchService->shouldReceive('normalizedSearch')->with('ranked')->andReturn('ranked');
    $searchService->shouldReceive('remotePublicSearchIds')
        ->once()
        ->with('ranked')
        ->andReturn(['ids' => [(string) $secondPerson->getKey(), (string) $firstPerson->getKey()], 'reason' => 'remote_selected']);
    app()->instance(PersonSearchService::class, $searchService);

    $component = Livewire::test('pages.persons.index')
        ->set('search', 'ranked');

    expect(collect($component->instance()->persons->items())
        ->pluck('id')
        ->map(static fn (mixed $id): string => (string) $id)
        ->all())->toBe([
            (string) $secondPerson->getKey(),
            (string) $firstPerson->getKey(),
        ]);
});

it('preserves fuzzy remote search service relevance order', function () {
    $firstPerson = Person::factory()->create([
        'name' => 'Fuzzy Search First',
        'status' => 'verified',
    ]);
    $secondPerson = Person::factory()->create([
        'name' => 'Fuzzy Search Second',
        'status' => 'verified',
    ]);

    $searchService = Mockery::mock(PersonSearchService::class);
    $searchService->shouldReceive('normalizedSearch')->with('fuzzy')->andReturn('fuzzy');
    $searchService->shouldReceive('remotePublicSearchIds')
        ->once()
        ->with('fuzzy')
        ->andReturn(['ids' => null, 'reason' => 'remote_empty']);
    $searchService->shouldReceive('applyPublicSearch')
        ->once()
        ->andReturnUsing(static fn (Builder $query): Builder => $query->whereRaw('1 = 0'));
    $searchService->shouldReceive('remotePublicSearchIds')
        ->once()
        ->with('fuzzy', true)
        ->andReturn(['ids' => [(string) $secondPerson->getKey(), (string) $firstPerson->getKey()], 'reason' => 'remote_selected']);
    app()->instance(PersonSearchService::class, $searchService);

    $component = Livewire::test('pages.persons.index')
        ->set('search', 'fuzzy');

    expect(collect($component->instance()->persons->items())
        ->pluck('id')
        ->map(static fn (mixed $id): string => (string) $id)
        ->all())->toBe([
            (string) $secondPerson->getKey(),
            (string) $firstPerson->getKey(),
        ]);
});

it('exposes directory status semantics and aligned loading skeleton markup', function () {
    Person::factory()->create([
        'name' => 'Accessible Directory Speaker',
        'status' => 'verified',
    ]);

    get('/penceramah')
        ->assertSuccessful()
        ->assertSee('data-art-direction="living-majlis"', false)
        ->assertDontSee('data-testid="person-directory-folio"', false)
        ->assertSee('data-material="translucent-control"', false)
        ->assertDontSee('data-material="opaque-folio"', false)
        ->assertSee('data-material="opaque-card"', false)
        ->assertSee('living-majlis-field', false)
        ->assertDontSee('living-majlis-folio', false)
        ->assertSee('id="person-results"', false)
        ->assertSee('aria-live="polite"', false)
        ->assertSee('aria-busy', false)
        ->assertSee('data-search-query=""', false)
        ->assertSee('wire:loading.delay.short', false)
        ->assertSee('wire:target="search"', false)
        ->assertSee(__('Searching…'))
        ->assertSee('aria-pressed="true"', false)
        ->assertSee(__('Verified'))
        ->assertSee('0 '.__('Upcoming Events'))
        ->assertDontSee(__('View profile & majlis'))
        ->assertDontSee('mt-4 flex items-center gap-2.5 text-xs text-slate-500', false)
        ->assertSee('motion-reduce:animate-none', false)
        ->assertSee('sm:aspect-[3/4]', false);
});

it('translates the speaker directory heading for supported locales', function (string $locale, string $expectedHeading) {
    app()->setLocale($locale);

    get('/penceramah')
        ->assertSuccessful()
        ->assertSee($expectedHeading);
})->with([
    ['ms', 'Direktori Penceramah Islam'],
    ['en', 'Islamic speaker directory'],
    ['jv', 'Direktori penceramah Islam'],
]);

it('renders translated search placeholder on person index', function () {
    app()->setLocale('ms');

    get('/penceramah')
        ->assertSuccessful()
        ->assertSee(__('Cari nama penceramah…'));
});

it('uses a short debounce for live speaker search', function () {
    get('/penceramah')
        ->assertSuccessful()
        ->assertSee('wire:model.live.debounce.150ms="search"', false);
});

it('renders the search clear control as an icon button instead of text', function () {
    Person::factory()->create([
        'name' => 'Samad Al-Bakri',
        'status' => 'verified',
    ]);

    get('/penceramah?search=samad')
        ->assertSuccessful()
        ->assertSee('aria-label="'.__('Kosongkan carian').'"', false)
        ->assertDontSee('aria-label="Clear"', false);
});

it('shows add-missing-person call to action on person index', function () {
    get('/penceramah')
        ->assertSuccessful()
        ->assertSee(__('Know a speaker who is missing?'))
        ->assertSee(__('Help the community find more teachers and preachers.'))
        ->assertSee(__('Suggest a speaker'));
});

it('supports fuzzy search with minor typos', function () {
    $searchService = app(PersonSearchService::class);

    $p1 = Person::factory()->create([
        'name' => 'Samad Al-Bakri',
        'status' => 'verified',
    ]);

    $searchService->syncPersonRecord($p1);

    Person::factory()->create([
        'name' => 'Sulaiman Hasan',
        'status' => 'verified',
    ]);

    get('/penceramah?search=Smad')
        ->assertSuccessful()
        ->assertSee('Samad')
        ->assertDontSee('Sulaiman');
});

it('matches partial person names within a larger token', function () {
    $searchService = app(PersonSearchService::class);

    $p1 = Person::factory()->create([
        'name' => 'Datuk Ustazah Dr Norhafizah Musa',
        'status' => 'verified',
    ]);

    $searchService->syncPersonRecord($p1);

    Person::factory()->create([
        'name' => 'Ustaz Hafiz Rahman',
        'status' => 'verified',
    ]);

    get('/penceramah?search=hafizah')
        ->assertSuccessful()
        ->assertSee('Datuk Ustazah Dr Norhafizah Musa');
});

it('shows the empty state when person search has no public matches', function () {
    Person::factory()->create([
        'name' => 'Zayd',
        'status' => 'pending',
    ]);

    get('/penceramah?search=ammar')
        ->assertSuccessful()
        ->assertSee(__('No speakers found'))
        ->assertSee(__('No profile matches ":search". Try a different spelling or the full name.', ['search' => 'ammar']))
        ->assertDontSee('0 penceramah ditemui');
});

it('shows a neutral state while a speaker search is too short', function () {
    $searchService = Mockery::mock(PersonSearchService::class);
    $searchService->shouldNotReceive('remotePublicSearchIds');
    $searchService->shouldNotReceive('applyPublicSearch');
    app()->instance(PersonSearchService::class, $searchService);

    get('/penceramah?search=Ka')
        ->assertSuccessful()
        ->assertSee(__('Continue typing to search'))
        ->assertSee(__('Type at least 3 characters to search.'))
        ->assertDontSee(__('No speakers found'));
});

it('lists pending speakers without an unverified badge and includes them in search', function () {
    $person = Person::factory()->create([
        'name' => 'Penceramah Menunggu Semakan',
        'status' => 'pending',
    ]);

    get('/penceramah')
        ->assertSuccessful()
        ->assertSee('Penceramah Menunggu Semakan')
        ->assertDontSee('Belum disahkan');

    Livewire::test('pages.persons.index', ['search' => 'Penceramah Menunggu Semakan'])
        ->assertSee('Penceramah Menunggu Semakan');
});

it('updates search results live when query changes', function () {
    $searchService = app(PersonSearchService::class);

    $p1 = Person::factory()->create([
        'name' => 'Samad Al-Bakri',
        'status' => 'verified',
    ]);

    $searchService->syncPersonRecord($p1);

    Person::factory()->create([
        'name' => 'Ahmad Bin Ali',
        'status' => 'verified',
    ]);

    Livewire::test('pages.persons.index')
        ->set('search', 'Smad')
        ->assertSee('Samad')
        ->assertDontSee('Ahmad');
});

it('does not repeat status predicates across person search queries', function () {
    $person = Person::factory()->create([
        'name' => 'Public Search Predicate Person',
        'status' => 'verified',
    ]);

    $searchService = app(PersonSearchService::class);
    $searchService->syncPersonRecord($person);
    $searchService->bustPublicSearchCache();

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->toRawSql();
    });

    get('/penceramah?search='.urlencode('Public Search Predicate Person'))
        ->assertSuccessful()
        ->assertSee('Public Search Predicate Person');

    $personQueries = collect($queries)
        ->filter(static fn (string $query): bool => str_contains($query, 'from "persons"'));

    expect($personQueries)->not->toBeEmpty()
        ->and($personQueries->every(
            static fn (string $query): bool => ! str_contains($query, '"status" =') || ! str_contains($query, '"status" in'),
        ))->toBeTrue();
});

it('refreshes cached person title search results after person updates', function () {
    $searchService = app(PersonSearchService::class);
    $person = Person::factory()->create([
        'name' => 'Nurul Akma',
        'status' => 'verified',
    ]);

    $ustazah = Title::query()->where('short_form', 'Ustazah')->firstOrFail();
    $hafizah = Title::query()->where('short_form', 'Hafizah')->firstOrFail();

    $assignment = TitleAssignment::query()->create([
        'titleable_type' => $person->getMorphClass(),
        'titleable_id' => $person->getKey(),
        'title_id' => $ustazah->getKey(),
        'status' => AssignmentStatus::Active,
    ]);

    $searchService->syncPersonRecord($person->fresh());

    expect($searchService->publicSearchIds('ustazah'))
        ->toContain((string) $person->id);

    $assignment->delete();

    TitleAssignment::query()->create([
        'titleable_type' => $person->getMorphClass(),
        'titleable_id' => $person->getKey(),
        'title_id' => $hafizah->getKey(),
        'status' => AssignmentStatus::Active,
    ]);

    $searchService->syncPersonRecord($person->fresh());

    expect($searchService->publicSearchIds('ustazah'))
        ->not->toContain((string) $person->id)
        ->and($searchService->publicSearchIds('hafizah'))
        ->toContain((string) $person->id);

    $updatedSearchResults = Livewire::test('pages.persons.index')
        ->set('search', 'hafizah')
        ->instance()
        ->persons;

    expect(collect($updatedSearchResults->items())->pluck('id')->all())
        ->toContain((string) $person->id);
});

it('reindexes person search when a title assignment changes', function () {
    $person = Person::factory()->create([
        'name' => 'Aisyah Binti Hassan',
        'status' => 'verified',
    ]);

    $title = Title::query()->where('short_form', 'Syeikhul Maqari')->firstOrFail();

    expect(app(PersonSearchService::class)->publicSearchIds('syeikhul maqari'))
        ->not->toContain((string) $person->id);

    TitleAssignment::query()->create([
        'titleable_type' => $person->getMorphClass(),
        'titleable_id' => $person->getKey(),
        'title_id' => $title->getKey(),
        'status' => AssignmentStatus::Active,
    ]);

    expect(app(PersonSearchService::class)->publicSearchIds('syeikhul maqari'))
        ->toContain((string) $person->id);
});

it('refreshes cached person search results when a person becomes verified', function () {
    $person = Person::factory()->create([
        'name' => 'Person Menunggu Pengesahan',
        'status' => 'rejected',
    ]);
    $searchService = app(PersonSearchService::class);

    expect($searchService->publicSearchIds('menunggu pengesahan'))
        ->not->toContain((string) $person->id);

    $person->update(['status' => 'verified']);

    expect($searchService->publicSearchIds('menunggu pengesahan'))
        ->toContain((string) $person->id);
});

it('allows users to submit a missing person from person index with pending status', function () {
    $personName = 'Cadangan Baru';

    $user = User::factory()->create();
    $country = ensureTestMalaysiaCountry();

    Livewire::actingAs($user)
        ->test(SubmitPerson::class)
        ->set('data.name', $personName)
        ->set('data.gender', 'male')
        ->set('data.address.country_id', (string) $country->getKey())
        ->call('submit')
        ->assertRedirect(route('contributions.submission-success', ['subjectType' => ContributionSubjectType::Person->publicRouteSegment()]))
        ->assertHasNoErrors();

    expect(session('contribution_submission_name'))->toBe($personName);

    get(route('contributions.submission-success', ['subjectType' => ContributionSubjectType::Person->publicRouteSegment()]))
        ->assertOk()
        ->assertSee($personName);

    $person = Person::query()
        ->where('name', $personName)
        ->with('addresses')
        ->first();

    expect($person)->not->toBeNull()
        ->and($person?->status)->toBe('pending')
        ->and((string) $person?->status)->toBeIn(['verified', 'pending'])
        ->and($person?->primaryAddress()?->country_id)->toBe((string) $country->getKey());
});

it('rejects duplicate person submissions when name gender and titles all match', function () {
    $user = User::factory()->create();
    $country = ensureTestMalaysiaCountry();

    $person = Person::factory()->create([
        'name' => 'Ustaz Samad Hassan',
        'gender' => 'male',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($person, [
        'country_id' => (string) $country->getKey(),
    ]);

    Livewire::actingAs($user)
        ->test(SubmitPerson::class)
        ->set('data.name', 'Ustaz   Samad   Hassan')
        ->set('data.gender', 'male')
        ->set('data.address.country_id', (string) $country->getKey())
        ->call('submit')
        ->assertHasErrors(['data.name']);

    expect(Person::query()->where('name', 'Ustaz Samad Hassan')->count())->toBe(1)
        ->and(ContributionRequest::query()->count())->toBe(0);
});

it('redirects guests to login when opening add person form', function () {
    get(route('contributions.submit-person'))
        ->assertRedirect(route('login'));
});

it('counts only upcoming public occurrences on the person index cards', function () {
    $this->seed(EventRoleSeeder::class);

    $person = Person::factory()->create([
        'name' => 'Person Dengan Majlis Akan Datang',
        'status' => 'verified',
    ]);

    $upcomingEvent = Event::factory()->create([
        'title' => 'Majlis Penceramah Terdekat',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHour(),
        'starts_at' => now()->addDays(3),
    ]);

    $pastEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHour(),
        'starts_at' => now()->subDays(3),
    ]);

    $pastAndUpcomingEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHour(),
        'starts_at' => now()->subDays(2),
    ]);

    $pastAndUpcomingEvent->occurrences()->create([
        'starts_at' => now()->addDays(4),
        'ends_at' => now()->addDays(4)->addHours(2),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]);

    app(SyncEventKeyPeopleAction::class)->syncEvent(
        $upcomingEvent,
        [(string) $person->getKey()],
    );
    app(SyncEventKeyPeopleAction::class)->syncEvent(
        $pastEvent,
        [(string) $person->getKey()],
    );
    app(SyncEventKeyPeopleAction::class)->syncEvent(
        $pastAndUpcomingEvent,
        [(string) $person->getKey()],
    );
    $upcomingEvent->refresh();

    $component = Livewire::test('pages.persons.index')
        ->assertSee('Person Dengan Majlis Akan Datang');

    $listedPerson = collect($component->instance()->persons->items())
        ->firstWhere('id', $person->id);
    $listedPersonDate = CarbonImmutable::parse(
        (string) data_get($listedPerson, 'next_event_starts_at'),
        'UTC',
    );

    expect($listedPerson)->not->toBeNull()
        ->and((int) $listedPerson?->events_count)->toBe(2)
        ->and($listedPerson?->next_event_slug)->toBe($upcomingEvent->slug)
        ->and($listedPerson?->next_event_title)->toBe('Majlis Penceramah Terdekat')
        ->and($listedPerson?->next_event_starts_at)->not->toBeNull();

    $component
        ->assertSee('data-next-event', false)
        ->assertSee('href="'.route('events.show', $upcomingEvent).'"', false)
        ->assertSee(UserDateTimeFormatter::translatedFormat($listedPersonDate, 'j M'))
        ->assertDontSee(UserDateTimeFormatter::translatedFormat($listedPersonDate, 'j M Y'))
        ->assertSee('data-follow-icon="speaker"', false);
});

it('can filter the person directory to speakers with upcoming public events', function () {
    $this->seed(EventRoleSeeder::class);

    $upcomingSpeaker = Person::factory()->create([
        'name' => 'Speaker Dengan Majlis Akan Datang',
        'status' => 'verified',
    ]);
    $pastSpeaker = Person::factory()->create([
        'name' => 'Speaker Tanpa Majlis Akan Datang',
        'status' => 'verified',
    ]);
    $unlistedSpeaker = Person::factory()->create([
        'name' => 'Speaker Dengan Majlis Tidak Disenaraikan',
        'status' => 'verified',
    ]);

    $upcomingEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHour(),
        'starts_at' => now()->addDays(3),
    ]);
    $pastEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHour(),
        'starts_at' => now()->subDays(3),
    ]);
    $unlistedEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'unlisted',
        'published_at' => now()->subHour(),
        'starts_at' => now()->addDays(3),
    ]);

    app(SyncEventKeyPeopleAction::class)->syncEvent($upcomingEvent, [(string) $upcomingSpeaker->getKey()]);
    app(SyncEventKeyPeopleAction::class)->syncEvent($pastEvent, [(string) $pastSpeaker->getKey()]);
    app(SyncEventKeyPeopleAction::class)->syncEvent($unlistedEvent, [(string) $unlistedSpeaker->getKey()]);

    $component = Livewire::test('pages.persons.index')
        ->call('toggleUpcomingOnly');

    $listedIds = collect($component->instance()->persons->items())
        ->pluck('id')
        ->map(static fn (mixed $id): string => (string) $id)
        ->all();

    expect($component->instance()->upcoming_only)->toBeTrue()
        ->and($listedIds)->toContain((string) $upcomingSpeaker->getKey())
        ->and($listedIds)->not->toContain((string) $pastSpeaker->getKey())
        ->and($listedIds)->not->toContain((string) $unlistedSpeaker->getKey());
});

it('renders gender-aware placeholders for speakers without profile images', function (?Gender $gender, string $variant, ?string $asset) {
    $person = Person::factory()->create([
        'name' => 'No Image Speaker',
        'gender' => $gender,
        'status' => 'verified',
    ]);

    $response = get('/penceramah')
        ->assertSuccessful()
        ->assertSee($person->formatted_name)
        ->assertSee('data-placeholder="speaker-image"', false)
        ->assertSee('data-placeholder-variant="'.$variant.'"', false);

    if ($asset !== null) {
        $response
            ->assertSee('src="'.asset($asset).'"', false)
            ->assertSee('width="300"', false)
            ->assertSee('height="400"', false);
    } else {
        $response->assertDontSee('src="'.asset('images/placeholders/person-male-portrait.webp').'"', false)
            ->assertDontSee('src="'.asset('images/placeholders/person-female-portrait.webp').'"', false);
    }
})->with([
    [Gender::Male, 'male', 'images/placeholders/person-male-portrait.webp'],
    [Gender::Female, 'female', 'images/placeholders/person-female-portrait.webp'],
    [null, 'neutral', null],
]);

it('renders profile-quality avatar URLs on the person index cards', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $person = Person::factory()->create([
        'name' => 'Kazim Elias',
        'status' => 'verified',
    ]);

    app(PersonSearchService::class)->syncPersonRecord($person);

    $person->addMedia(UploadedFile::fake()->image('kazim.jpg', 1200, 1200))
        ->toMediaCollection('profile');

    get('/penceramah?search=kazim')
        ->assertSuccessful()
        ->assertSee($person->public_main_url, false)
        ->assertDontSee('data-placeholder="speaker-image"', false);
});

it('shows a trust badge only on verified penceramah cards', function () {
    Person::factory()->create(['name' => 'Profil Sah', 'status' => 'verified']);
    Person::factory()->create(['name' => 'Profil Semakan', 'status' => 'pending']);

    $response = get('/penceramah')->assertSuccessful()->assertSee('Profil Sah')->assertSee('Profil Semakan');

    expect(substr_count($response->getContent(), 'data-testid="verified-badge"'))->toBe(1);
});

it('scopes the speaker search and results to the person-results island', function () {
    get('/penceramah')
        ->assertSuccessful()
        ->assertSee('aria-controls="person-results"', false)
        ->assertSee('id="person-results"', false)
        ->assertSee('name=person-results', false);
});

it('scrolls person pagination to the results region', function () {
    foreach (range(1, 13) as $index) {
        Person::factory()->create([
            'name' => sprintf('Penceramah Skrol %02d', $index),
            'status' => 'verified',
        ]);
    }

    get('/penceramah')
        ->assertSuccessful()
        ->assertSee('const targetSelector = &#039;#person-results&#039;;', false);
});

it('keeps the followed speaker scope during typo tolerant search', function () {
    $user = User::factory()->create();
    $followed = Person::factory()->create([
        'name' => 'Ahmad Fauzi',
        'status' => 'verified',
    ]);
    $other = Person::factory()->create([
        'name' => 'Ahmad Hafiz',
        'status' => 'verified',
    ]);

    $user->follow($followed);
    app(PersonSearchService::class)->syncPersonRecord($followed);
    app(PersonSearchService::class)->syncPersonRecord($other);

    Livewire::actingAs($user)
        ->test('pages.persons.index')
        ->set('followed_only', true)
        ->set('search', 'Ahmda')
        ->assertSee('Ahmad Fauzi')
        ->assertDontSee('Ahmad Hafiz');
});

it('continues rotated speaker browsing beyond the numbered cap and resets on filter change', function (): void {
    config()->set('discovery.pagination.max_offset', 12);
    config()->set('discovery.search.driver', 'database');
    Person::factory()->count(25)->create(['status' => 'verified', 'speaker_status' => 'active']);

    $component = Livewire::test('pages.persons.index');
    $firstIds = collect($component->instance()->persons->items())->pluck('id')->all();
    $component->call('gotoPage', 2);
    $secondIds = collect($component->instance()->persons->items())->pluck('id')->all();
    $component->call('continueDirectory')->assertSee(__('Start again'));
    $last = $component->instance()->persons;
    $ids = [...$firstIds, ...$secondIds, ...collect($last->items())->pluck('id')->all()];

    expect($last->currentPage())->toBe(3)
        ->and($ids)->toHaveCount(25)
        ->and(array_unique($ids))->toBe($ids);

    $component->set('sort', 'name')->assertSet('directory_cursor', null);
    expect($component->instance()->persons->currentPage())->toBe(1);
});

it('does not disclose private or unrelated occurrence involvements in public speaker facts', function (): void {
    $public = Person::factory()->create(['status' => 'verified', 'speaker_status' => 'active']);
    $private = Person::factory()->create(['status' => 'verified', 'speaker_status' => 'active']);
    $pastOnly = Person::factory()->create(['status' => 'verified', 'speaker_status' => 'active']);
    $replaced = Person::factory()->create(['status' => 'verified', 'speaker_status' => 'active']);
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHour(),
        'starts_at' => now()->subDays(2),
    ]);
    $past = $event->occurrences()->firstOrFail();
    $future = $event->occurrences()->create([
        'starts_at' => now()->addDays(4),
        'ends_at' => now()->addDays(4)->addHours(2),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]);

    foreach ([
        [$public, $future->getKey(), 'public', 'active'],
        [$private, $future->getKey(), 'private', 'active'],
        [$pastOnly, $past->getKey(), 'public', 'active'],
        [$replaced, $future->getKey(), 'public', 'replaced'],
    ] as [$person, $occurrenceId, $visibility, $status]) {
        App\Features\Events\Models\EventKeyPerson::query()->create([
            'event_id' => $event->getKey(),
            'event_occurrence_id' => $occurrenceId,
            'involveable_type' => 'person',
            'involveable_id' => $person->getKey(),
            'role_code' => 'speaker',
            'status' => $status,
            'visibility' => $visibility,
        ]);
    }

    $facts = app(EventScheduleReads::class)->personDirectoryFacts([
        (string) $public->getKey(),
        (string) $private->getKey(),
        (string) $pastOnly->getKey(),
        (string) $replaced->getKey(),
    ]);

    expect($facts[(string) $public->getKey()]['events_count'])->toBe(1)
        ->and($facts[(string) $private->getKey()]['events_count'])->toBe(0)
        ->and($facts[(string) $private->getKey()]['next_event_title'])->toBeNull()
        ->and($facts[(string) $pastOnly->getKey()]['events_count'])->toBe(0)
        ->and($facts[(string) $replaced->getKey()]['events_count'])->toBe(0)
        ->and($facts[(string) $replaced->getKey()]['next_event_title'])->toBeNull();

    $component = Livewire::test('pages.persons.index')->call('toggleUpcomingOnly');
    $ids = collect($component->instance()->persons->items())->pluck('id')->all();

    expect($ids)->toContain((string) $public->getKey())
        ->and($ids)->not->toContain((string) $private->getKey(), (string) $pastOnly->getKey(), (string) $replaced->getKey());
});
