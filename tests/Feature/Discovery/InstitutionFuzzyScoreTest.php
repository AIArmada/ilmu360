<?php

declare(strict_types=1);

use App\Features\Institutions\Api\Enums\InstitutionNameType;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Services\InstitutionSearchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

it('matches institution fuzzy search through alias names with a set-based score query', function (): void {
    $aliased = Institution::factory()->create([
        'name' => 'Masjid Negara',
        'status' => 'verified',
    ]);
    $aliased->names()->create([
        'name_type' => InstitutionNameType::Nickname,
        'full_name' => 'Masjid Wilayah Persekutuan',
        'language_code' => 'ms',
        'is_primary' => true,
    ]);
    $plain = Institution::factory()->create([
        'name' => 'Surau Al-Ikhlas',
        'status' => 'verified',
    ]);

    $scopedIds = static function (string $search): array {
        $query = Institution::query()
            ->whereIn('status', InstitutionStatus::publiclyVisibleValues());

        /** @var Builder<Institution> $query */
        return app(InstitutionSearchService::class)->scopedFuzzySearchIds($query, $search);
    };

    DB::enableQueryLog();
    $aliasTypoIds = $scopedIds('Masjid Wilayh Persekutuan');
    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();

    expect($aliasTypoIds)->toContain((string) $aliased->id)
        ->and($aliasTypoIds)->not->toContain((string) $plain->id)
        ->and($queries->contains(static fn (array $query): bool => str_contains($query['query'], 'institution_names.institution_id = institutions.id')))->toBeFalse()
        ->and($queries->contains(static fn (array $query): bool => str_contains($query['query'], '"institution_name_scores"."score" >= ?')
            && str_contains($query['query'], 'max(institution_name_scores.score) as alias_score')
            && str_contains($query['query'], 'group by "institution_name_scores"."institution_id"')))->toBeTrue()
        ->and($scopedIds('Masjid Negra'))->toContain((string) $aliased->id)
        ->and($scopedIds('Masjid Negara')[0] ?? null)->toBe((string) $aliased->id);
});
