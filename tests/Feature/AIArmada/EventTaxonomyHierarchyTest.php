<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Events\Contracts\EventTaxonomyHierarchy;
use AIArmada\Events\Features\Taxonomy\Actions\ManageEventTermAction;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\Events\Features\Taxonomy\Models\EventTermPolicy;
use App\Features\Events\Api\EventCategoryCatalog;
use App\Features\Events\Api\EventCategoryPolicyResolver;
use App\Models\User;
use Database\Seeders\AIArmada\FoundationSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

use function Pest\Laravel\seed;

it('seeds a flat activity-first event category vocabulary', function (): void {
    seed(FoundationSeeder::class);

    $hierarchy = app(EventTaxonomyHierarchy::class);
    $lecture = EventTerm::query()->where('code', 'kuliah_ceramah')->firstOrFail();

    expect($hierarchy->options('event_category'))
        ->toHaveKey((string) $lecture->getKey(), 'Kuliah / Ceramah')
        ->toHaveCount(8)
        ->and(EventTerm::query()->where('code', 'ilmu')->exists())->toBeFalse()
        ->and(EventTerm::query()->where('code', 'kelas_daurah')->exists())->toBeFalse()
        ->and(EventTerm::query()
            ->where('event_taxonomy_id', $lecture->event_taxonomy_id)
            ->whereNull('parent_id')->count())->toBe(8);
});

it('applies activity policies to the new category terms', function (): void {
    seed(FoundationSeeder::class);

    $catalog = app(EventCategoryCatalog::class);
    $lecture = EventTerm::query()
        ->where('event_taxonomy_id', $catalog->taxonomyId())
        ->where('code', 'kuliah_ceramah')
        ->firstOrFail();
    $community = EventTerm::query()
        ->where('event_taxonomy_id', $catalog->taxonomyId())
        ->where('code', 'komuniti_kebajikan')
        ->firstOrFail();

    expect(app(EventCategoryPolicyResolver::class)->requiresSpeaker([(string) $lecture->getKey()]))
        ->toBeTrue()
        ->and(app(EventCategoryPolicyResolver::class)->requiresPhysicalDelivery([(string) $community->getKey()]))
        ->toBeTrue();
});

it('validates the flat category IDs before minimizing them', function (): void {
    seed(FoundationSeeder::class);

    $catalog = app(EventCategoryCatalog::class);
    $lecture = EventTerm::query()
        ->where('event_taxonomy_id', $catalog->taxonomyId())
        ->where('code', 'kuliah_ceramah')
        ->firstOrFail();
    $ids = [(string) $lecture->getKey()];

    expect(Validator::make(
        ['event_category_ids' => $ids],
        ['event_category_ids.*' => ['uuid', Rule::in($catalog->validTermIds($ids))]],
    )->passes())->toBeTrue()
        ->and($catalog->validateTermIds($ids))->toBe([(string) $lecture->getKey()]);
});

it('publishes names of selected event categories without leaking event term models', function (): void {
    seed(FoundationSeeder::class);

    $category = EventTerm::query()->where('code', 'kuliah_ceramah')->firstOrFail();

    expect(app(EventCategoryCatalog::class)->termNames([(string) $category->getKey()]))
        ->toBe(['Kuliah / Ceramah'])
        ->and(app(EventCategoryCatalog::class)->termCodes([(string) $category->getKey()]))->toBe(['kuliah_ceramah']);
});

it('hides an inactive taxonomy from active hierarchy reads', function (): void {
    seed(FoundationSeeder::class);

    EventTaxonomy::query()->where('code', 'event_category')->update(['is_active' => false]);

    expect(app(EventTaxonomyHierarchy::class)->options('event_category'))->toBeEmpty();
});

it('seeds policy rows for terms with requires_speaker', function (): void {
    seed(FoundationSeeder::class);

    $term = EventTerm::query()->where('code', 'kuliah_ceramah')->firstOrFail();

    expect(EventTermPolicy::query()
        ->where('event_term_id', (string) $term->getKey())
        ->where('policy_code', 'requires_speaker')
        ->where('is_enabled', true)
        ->exists()
    )->toBeTrue();
});

it('seeds policy rows for terms with requires_physical_delivery', function (): void {
    seed(FoundationSeeder::class);

    $term = EventTerm::query()->where('code', 'komuniti_kebajikan')->firstOrFail();

    expect(EventTermPolicy::query()
        ->where('event_term_id', (string) $term->getKey())
        ->where('policy_code', 'requires_physical_delivery')
        ->where('is_enabled', true)
        ->exists()
    )->toBeTrue();
});

it('rejects cross-taxonomy parents through the canonical term writer', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $firstTaxonomy = EventTaxonomy::factory()->create(['is_hierarchical' => true]);
    $secondTaxonomy = EventTaxonomy::factory()->create(['is_hierarchical' => true]);
    $parent = EventTerm::factory()->create(['event_taxonomy_id' => $firstTaxonomy->getKey()]);

    expect(fn () => app(ManageEventTermAction::class)->save((string) $secondTaxonomy->getKey(), null, [
        'code' => 'cross-taxonomy-child',
        'name' => 'Cross taxonomy child',
        'parent_id' => $parent->getKey(),
    ], $admin))->toThrow(ValidationException::class)
        ->and(EventTerm::query()->where('code', 'cross-taxonomy-child')->exists())->toBeFalse()
        ->and($parent->children()->exists())->toBeFalse();
});

it('denies taxonomy term writes for ordinary members', function (): void {
    $member = User::factory()->create();
    $taxonomy = EventTaxonomy::factory()->create();

    expect(fn () => app(ManageEventTermAction::class)->save((string) $taxonomy->getKey(), null, [
        'code' => 'unauthorized-term',
        'name' => 'Unauthorized term',
    ], $member))->toThrow(AuthorizationException::class)
        ->and(EventTerm::query()->where('code', 'unauthorized-term')->exists())->toBeFalse();
});
