<?php

declare(strict_types=1);

namespace App\Features\References\Services;

use AIArmada\References\Enums\ReferenceContributorRole;
use App\Features\Persons\Api\PersonLookup;
use App\Features\References\Api\ReferenceSearchCache;
use App\Features\References\Models\Reference;
use App\Features\References\Queries\PublicAuthorIdsPredicate;
use App\Features\References\Queries\ReferenceRankPredicate;
use App\Features\References\Support\ReferenceScopedSearch;
use App\Platform\Search\DatabaseFuzzyMatcher;
use App\Platform\Search\DirectorySearchAdapter;
use App\Platform\Search\DiscoveryPerformance;
use App\Platform\Search\ScoutRawHitExtractor;
use App\Shared\Contracts\SearchEngineResolver;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * @implements ReferenceScopedSearch<Reference>
 * @implements DirectorySearchAdapter<Reference>
 */
class ReferenceSearchService implements \App\Features\References\Api\ReferenceSearch, DirectorySearchAdapter, ReferenceScopedSearch
{
    private const string PUBLIC_TYPESENSE_FILTER = 'status:=[verified,pending] && published_at:>0';

    public function __construct(
        private readonly ReferenceSearchCache $referenceSearchCache,
        private readonly PersonLookup $personLookup,
        private readonly SearchEngineResolver $engineResolver,
        private readonly ScoutRawHitExtractor $hitExtractor,
        private readonly DatabaseFuzzyMatcher $fuzzyMatcher,
    ) {}

    /**
     * @param  Builder<Reference>  $query
     * @return Builder<Reference>
     */
    public function applySearch(Builder $query, string $search): Builder
    {
        $normalizedSearch = $this->normalizedSearch($search);

        if ($normalizedSearch === null) {
            return $query->whereRaw('1 = 0');
        }

        if ($this->engineResolver->isRemoteEngineAvailable()) {
            try {
                return $this->applyScoutSearch($query, $normalizedSearch);
            } catch (Throwable $exception) {
                $this->logScoutFallback('Reference Scout search failed, falling back to database search', $exception);
            }
        }

        return $this->applyDatabaseSearch($query, $normalizedSearch);
    }

    /**
     * @param  Builder<Reference>  $query
     * @return Builder<Reference>
     */
    public function applyPublicSearch(Builder $query, string $search): Builder
    {
        $normalizedSearch = $this->normalizedSearch($search);

        if ($normalizedSearch === null) {
            return $query->whereRaw('1 = 0');
        }

        return $this->applyDatabaseSearch($query, $normalizedSearch, publicOnly: true);
    }

    /**
     * @param  Builder<Reference>  $query
     * @return list<string>
     */
    public function scopedSearchIds(Builder $query, string $search): array
    {
        $normalizedSearch = $this->normalizedSearch($search);

        if ($normalizedSearch === null) {
            return [];
        }

        $model = $query->getModel();
        $keyColumn = $model->qualifyColumn($model->getKeyName());

        $ids = (clone $query)
            ->select($keyColumn)
            ->tap(fn (Builder $builder): Builder => $this->applySearch($builder, $normalizedSearch))
            ->orderBy($model->qualifyColumn('title'))
            ->pluck($keyColumn)
            ->map(static fn (mixed $id): string => (string) $id)
            ->values()
            ->all();

        if ($ids !== [] || mb_strlen($normalizedSearch) < 3) {
            return array_values($ids);
        }

        return $this->scopedFuzzySearchIds($query, $normalizedSearch);
    }

    /**
     * @return list<string>
     */
    public function publicSearchIds(string $search): array
    {
        $normalizedSearch = $this->normalizedSearch($search);

        if ($normalizedSearch === null) {
            return [];
        }

        $started = hrtime(true);
        $reason = 'local_selected';

        if ($this->engineResolver->isRemoteEngineAvailable()) {
            try {
                $engine = $this->engineResolver->usesTypesense() ? 'typesense' : 'other_scout';
                $options = $engine === 'typesense'
                    ? [
                        'filter_by' => self::PUBLIC_TYPESENSE_FILTER,
                        'num_typos' => 0,
                    ]
                    : [];

                $scoutIds = $this->searchIdsWithScout($normalizedSearch, $options);
                $this->engineResolver->recordRemoteSuccess();
                DiscoveryPerformance::directoryCandidates('rujukan', 'direct', $engine, 'remote_selected', (hrtime(true) - $started) / 1_000_000, count($scoutIds));

                return $scoutIds;
            } catch (Throwable $exception) {
                $reason = 'remote_error';
                $this->engineResolver->recordRemoteFailure();
                $this->logScoutFallback('Reference Scout public search failed, falling back to database search', $exception);
            }
        }

        $ids = $this->referenceSearchCache->rememberPublicSearchIds($normalizedSearch, fn (): array => $this->publicSearchIdsFromDatabase($normalizedSearch));
        DiscoveryPerformance::directoryCandidates('rujukan', 'direct', 'postgresql', $reason, (hrtime(true) - $started) / 1_000_000, count($ids));

        return $ids;
    }

    /**
     * @return list<string>
     */
    public function resolvedPublicSearchIds(string $search): array
    {
        $normalizedSearch = $this->normalizedSearch($search);

        if ($normalizedSearch === null) {
            return [];
        }

        $ids = $this->publicSearchIds($normalizedSearch);

        if ($ids !== [] || mb_strlen($normalizedSearch) < 3) {
            return $ids;
        }

        return $this->publicFuzzySearchIds($normalizedSearch);
    }

    /**
     * @return list<string>
     */
    public function publicFuzzySearchIds(string $search): array
    {
        $normalizedSearch = $this->normalizedSearch($search);

        if ($normalizedSearch === null) {
            return [];
        }

        $started = hrtime(true);
        $reason = 'local_selected';

        if ($this->engineResolver->isRemoteEngineAvailable()) {
            try {
                $engine = $this->engineResolver->usesTypesense() ? 'typesense' : 'other_scout';
                $options = $engine === 'typesense'
                    ? [
                        'filter_by' => self::PUBLIC_TYPESENSE_FILTER,
                        'prioritize_exact_match' => true,
                    ]
                    : [];

                $scoutIds = $this->searchIdsWithScout($normalizedSearch, $options);
                $this->engineResolver->recordRemoteSuccess();
                DiscoveryPerformance::directoryCandidates('rujukan', 'fuzzy', $engine, 'remote_selected', (hrtime(true) - $started) / 1_000_000, count($scoutIds));

                return $scoutIds;
            } catch (Throwable $exception) {
                $reason = 'remote_error';
                $this->engineResolver->recordRemoteFailure();
                $this->logScoutFallback('Reference Scout fuzzy search failed, falling back to database fuzzy search', $exception);
            }
        }

        $ids = $this->referenceSearchCache->rememberPublicFuzzySearchIds($normalizedSearch, fn (): array => $this->publicFuzzySearchIdsFromDatabase($normalizedSearch));
        DiscoveryPerformance::directoryCandidates('rujukan', 'fuzzy', 'postgresql', $reason, (hrtime(true) - $started) / 1_000_000, count($ids));

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function publicSearchIdsFromDatabase(string $normalizedSearch): array
    {
        return array_values(Reference::query()
            ->active()
            ->select('references.id')
            ->tap(fn (Builder $query): Builder => $this->applyDatabaseSearch($query, $normalizedSearch, publicOnly: true))
            ->orderBy('references.title')
            ->pluck('references.id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @return list<string>
     */
    private function publicFuzzySearchIdsFromDatabase(string $normalizedSearch): array
    {
        return $this->scopedFuzzySearchIds(Reference::query()->active(), $normalizedSearch);
    }

    /**
     * @param  Builder<Reference>  $query
     * @return list<string>
     */
    public function scopedFuzzySearchIds(Builder $query, string $normalizedSearch): array
    {
        return array_values($this->applyPublicFuzzySearch((clone $query)->select('references.id'), $normalizedSearch)
            ->pluck('references.id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @param  Builder<Reference>  $query
     * @return Builder<Reference>
     */
    public function applyPublicFuzzySearch(Builder $query, string $normalizedSearch): Builder
    {
        $rank = $this->fuzzyRank($normalizedSearch);

        return $query
            ->reorder()
            ->whereRaw(new ReferenceRankPredicate($rank), [...$rank->getBindings(), $this->fuzzyMatcher->rankThreshold($normalizedSearch)])
            ->orderByDesc($rank)
            ->orderByRaw('case when lower("references".title) = ? then 0 else 1 end', [$normalizedSearch])
            ->orderBy('references.title')
            ->orderBy('references.id');
    }

    private function fuzzyRank(string $search): QueryBuilder
    {
        $contributorsTable = (string) config('references.database.tables.reference_contributors', 'reference_contributors');
        $publicReferences = Reference::query()->active()->select('references.id');
        $parent = DB::table('references as reference_author_parent')
            ->whereColumn('reference_author_parent.id', 'references.parent_id')
            ->whereIn('reference_author_parent.id', $publicReferences)
            ->select('reference_author_parent.parent_id');

        $publicAuthors = $this->personLookup->publicAuthorIdsSql();
        $authorRank = DB::table($contributorsTable.' as reference_author_link')
            ->join('persons as reference_author_person', 'reference_author_person.id', '=', 'reference_author_link.contributor_id')
            ->where('reference_author_link.role', ReferenceContributorRole::Author->value)
            ->where('reference_author_link.contributor_type', $this->personLookup->personMorphType())
            ->whereIn('reference_author_link.reference_id', $publicReferences)
            ->whereRaw(new PublicAuthorIdsPredicate($publicAuthors), $publicAuthors->bindings)
            ->where(function (QueryBuilder $owner) use ($parent): void {
                $owner->whereColumn('reference_author_link.reference_id', 'references.id')
                    ->orWhereColumn('reference_author_link.reference_id', 'references.parent_id')
                    ->orWhere('reference_author_link.reference_id', '=', $parent);
            })
            ->selectRaw("max(strict_word_similarity(?, lower(concat_ws(' ', reference_author_person.name, reference_author_person.middle_name, reference_author_person.family_name)))) as score", [$search]);

        return DB::query()->fromSub($authorRank, 'author_rank')
            ->selectRaw(
                'greatest(strict_word_similarity(?, lower("references".title)), strict_word_similarity(?, lower("references".publisher)), strict_word_similarity(?, lower("references".edition_label)), strict_word_similarity(?, "references".edition_number::text), strict_word_similarity(?, lower("references".isbn)), strict_word_similarity(?, lower("references".language)), strict_word_similarity(?, "references".year::text), author_rank.score)',
                [$search, $search, $search, $search, $search, $search, $search],
            );
    }

    /**
     * @param  Builder<Reference>  $query
     * @return Builder<Reference>
     */
    private function applyDatabaseSearch(Builder $query, string $normalizedSearch, bool $publicOnly = false): Builder
    {
        $literalSearch = '%'.$normalizedSearch.'%';
        $collapsedWildcardSearch = '%'.str_replace(' ', '%', $normalizedSearch).'%';
        $searchTokens = array_values(array_filter(
            explode(' ', $normalizedSearch),
            static fn (string $token): bool => $token !== '' && (mb_strlen($token) >= 2 || ctype_digit($token))
        ));

        return $query->where(function (Builder $innerQuery) use ($normalizedSearch, $literalSearch, $collapsedWildcardSearch, $searchTokens, $publicOnly): void {
            $innerQuery->whereRaw('lower("references".title::text) like ?', [mb_strtolower($literalSearch)]);

            if ($collapsedWildcardSearch !== $literalSearch) {
                $innerQuery->orWhereRaw('lower("references".title::text) like ?', [mb_strtolower($collapsedWildcardSearch)]);
            }

            $innerQuery->orWhereAuthorNameLike($literalSearch, $publicOnly)
                ->orWhereLike('references.publisher', "%{$normalizedSearch}%")
                ->orWhereLike('references.description', "%{$normalizedSearch}%")
                ->orWhereLike('references.edition_label', "%{$normalizedSearch}%")
                ->orWhereLike($this->numericSearchColumn('edition_number'), "%{$normalizedSearch}%")
                ->orWhereLike('references.isbn', "%{$normalizedSearch}%")
                ->orWhereLike('references.language', "%{$normalizedSearch}%")
                ->orWhereLike($this->numericSearchColumn('year'), "%{$normalizedSearch}%")
                ->orWherePartTextLike("%{$normalizedSearch}%");

            if (preg_match('/^(?:cetakan|edisi|edition)\s+(\d+)$/i', $normalizedSearch, $editionMatch) === 1) {
                $innerQuery->orWhere('references.edition_number', (int) $editionMatch[1]);
            }

            if (count($searchTokens) < 2) {
                return;
            }

            $innerQuery->orWhere(function (Builder $tokenQuery) use ($searchTokens, $publicOnly): void {
                foreach (array_unique($searchTokens) as $token) {
                    $tokenQuery->where(function (Builder $singleTokenQuery) use ($token, $publicOnly): void {
                        $singleTokenQuery
                            ->whereRaw('lower("references".title::text) like ?', [mb_strtolower("%{$token}%")])
                            ->orWhereAuthorNameLike("%{$token}%", $publicOnly)
                            ->orWhereLike('references.publisher', "%{$token}%")
                            ->orWhereLike('references.description', "%{$token}%")
                            ->orWhereLike('references.edition_label', "%{$token}%")
                            ->orWhereLike($this->numericSearchColumn('edition_number'), "%{$token}%")
                            ->orWhereLike('references.isbn', "%{$token}%")
                            ->orWhereLike('references.language', "%{$token}%")
                            ->orWhereLike($this->numericSearchColumn('year'), "%{$token}%")
                            ->orWherePartTextLike("%{$token}%");
                    });
                }
            });
        });
    }

    private function numericSearchColumn(string $column): ExpressionContract
    {
        return new Expression(match ($column) {
            'edition_number' => 'CAST("references"."edition_number" AS TEXT)',
            'year' => 'CAST("references"."year" AS TEXT)',
            default => throw new \InvalidArgumentException('Unsupported numeric reference search column.'),
        });
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    protected function searchIdsWithScout(string $search, array $options = []): array
    {
        $limit = $this->engineResolver->resultLimit();

        $scoutOptions = $this->engineResolver->usesTypesense()
            ? [
                'query_by' => 'title,authors,search_text',
                'per_page' => $limit,
                ...$options,
            ]
            : ['per_page' => $limit, ...$options];

        if ($this->engineResolver->usesTypesense()) {
            return $this->hitExtractor->collectTypesenseIds(
                $limit,
                static fn (int $perPage, int $page): array => Reference::search($search)
                    ->options([...$scoutOptions, 'per_page' => $perPage, 'page' => $page])
                    ->paginateRaw($perPage, 'page', $page)
                    ->items(),
            );
        }

        $rawResults = Reference::search($search)
            ->options($scoutOptions)
            ->raw();

        return $this->hitExtractor->extractIds($rawResults);
    }

    /**
     * @param  Builder<Reference>  $query
     * @return Builder<Reference>
     */
    protected function applyScoutSearch(Builder $query, string $search): Builder
    {
        $ids = $this->searchIdsWithScout(
            $search,
            $this->engineResolver->usesTypesense() ? ['num_typos' => 0] : [],
        );

        if ($ids === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn($query->getModel()->qualifyColumn('id'), $ids);
    }

    protected function logScoutFallback(string $message, Throwable $exception): void
    {
        Log::warning($message, [
            'exception_type' => $exception::class,
        ]);
    }

    public function bustPublicSearchCache(): void
    {
        $this->referenceSearchCache->bumpPublicSearchVersion();
    }

    public function normalizedSearch(string $search): ?string
    {
        return $this->fuzzyMatcher->normalize($search);
    }
}
