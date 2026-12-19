<?php

declare(strict_types=1);

namespace App\Features\Institutions\Services;

use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Api\InstitutionSearchCache;
use App\Features\Institutions\Models\Institution;
use App\Platform\Search\DatabaseFuzzyMatcher;
use App\Platform\Search\DirectorySearchAdapter;
use App\Platform\Search\DiscoveryPerformance;
use App\Platform\Search\ScoutRawHitExtractor;
use App\Shared\Contracts\SearchEngineResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** @implements DirectorySearchAdapter<Institution> */
class InstitutionSearchService implements \App\Features\Institutions\Api\InstitutionSearch, DirectorySearchAdapter
{
    public function __construct(
        private readonly InstitutionSearchCache $cache,
        private readonly SearchEngineResolver $engineResolver,
        private readonly ScoutRawHitExtractor $hitExtractor,
        private readonly DatabaseFuzzyMatcher $fuzzyMatcher,
    ) {}

    /**
     * @param  Builder<Institution>  $query
     * @return Builder<Institution>
     */
    public function applySearch(Builder $query, string $search): Builder
    {
        $normalizedSearch = $this->normalizedSearch($search);

        if ($normalizedSearch === null) {
            return $query->whereRaw('1 = 0');
        }

        if (($admission = $this->engineResolver->admitRemoteSearch()) !== null) {
            try {
                $result = $this->applyScoutSearch($query, $normalizedSearch);
                $this->engineResolver->recordRemoteSuccess($admission);

                return $result;
            } catch (Throwable $exception) {
                $this->recordRemoteOutcome($admission, $exception);
                $this->logScoutFallback('Institution Scout search failed, falling back to database search', $exception);
            }
        }

        return $this->applyDatabaseSearch($query, $normalizedSearch);
    }

    /**
     * Apply the same public search strategy as {@see publicSearchIds()}
     * directly to a scoped query.
     *
     * @param  Builder<Institution>  $query
     * @return Builder<Institution>
     */
    public function applyPublicSearch(Builder $query, string $search): Builder
    {
        $normalizedSearch = $this->normalizedSearch($search);

        if ($normalizedSearch === null) {
            return $query->whereRaw('1 = 0');
        }

        return $this->applyDatabaseSearch($query, $normalizedSearch);
    }

    /**
     * @param  Builder<Institution>  $query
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
            ->orderBy($model->qualifyColumn('name'))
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
     * @param  Builder<Institution>  $query
     * @return Builder<Institution>
     */
    private function applyDatabaseSearch(Builder $query, string $normalizedSearch): Builder
    {
        $searchTokens = $this->fuzzyMatcher->tokens($normalizedSearch, 2);

        return $query->where(function (Builder $innerQuery) use ($normalizedSearch, $searchTokens): void {
            $innerQuery->searchNameOrNickname($normalizedSearch);

            if (count($searchTokens) < 2) {
                return;
            }

            $innerQuery->orWhere(function (Builder $tokenQuery) use ($searchTokens): void {
                foreach ($searchTokens as $token) {
                    $tokenQuery->where(function (Builder $tokenMatchQuery) use ($token): void {
                        $tokenMatchQuery->searchNameOrNickname($token);
                    });
                }
            });
        });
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
        $remote = $this->remotePublicSearchIds($normalizedSearch, fuzzy: false);

        if ($remote['ids'] !== null) {
            return $remote['ids'];
        }

        $reason = $remote['reason'];

        $ids = $this->cache->rememberPublicSearchIds($normalizedSearch, fn (): array => $this->publicSearchIdsFromDatabase($normalizedSearch));
        DiscoveryPerformance::directoryCandidates('institusi', 'direct', 'postgresql', $reason, (hrtime(true) - $started) / 1_000_000, count($ids));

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
    private function publicSearchIdsFromDatabase(string $normalizedSearch): array
    {
        return array_values(Institution::query()
            ->whereIn('status', InstitutionStatus::publiclyVisibleValues())
            ->select('institutions.id')
            ->tap(fn (Builder $query): Builder => $this->applyDatabaseSearch($query, $normalizedSearch))
            ->orderBy('name')
            ->pluck('institutions.id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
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
        $remote = $this->remotePublicSearchIds($normalizedSearch, fuzzy: true);

        if ($remote['ids'] !== null) {
            return $remote['ids'];
        }

        $reason = $remote['reason'];

        $ids = $this->cache->rememberPublicFuzzySearchIds($normalizedSearch, fn (): array => $this->publicFuzzySearchIdsFromDatabase($normalizedSearch));
        DiscoveryPerformance::directoryCandidates('institusi', 'fuzzy', 'postgresql', $reason, (hrtime(true) - $started) / 1_000_000, count($ids));

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function publicFuzzySearchIdsFromDatabase(string $normalizedSearch): array
    {
        return $this->scopedFuzzySearchIds(
            Institution::query()->whereIn('status', InstitutionStatus::publiclyVisibleValues()),
            $normalizedSearch,
        );
    }

    /**
     * @param  Builder<Institution>  $query
     * @return list<string>
     */
    public function scopedFuzzySearchIds(Builder $query, string $normalizedSearch): array
    {
        return array_values($this->applyPublicFuzzySearch((clone $query)->select('institutions.id'), $normalizedSearch)
            ->pluck('institutions.id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @param  Builder<Institution>  $query
     * @return Builder<Institution>
     */
    public function applyPublicFuzzySearch(Builder $query, string $normalizedSearch): Builder
    {
        $threshold = $this->fuzzyMatcher->rankThreshold($normalizedSearch);
        $aliasScores = DB::query()
            ->fromSub(
                DB::table('institution_names')
                    ->select('institution_id')
                    ->selectRaw('strict_word_similarity(?, lower(full_name)) as score', [$normalizedSearch]),
                'institution_name_scores',
            )
            ->where('institution_name_scores.score', '>=', $threshold)
            ->groupBy('institution_name_scores.institution_id')
            ->select('institution_name_scores.institution_id')
            ->selectRaw('max(institution_name_scores.score) as alias_score');

        return $query
            ->reorder()
            ->leftJoinSub($aliasScores, 'institution_alias_scores', 'institution_alias_scores.institution_id', '=', 'institutions.id')
            ->whereRaw(
                'greatest(strict_word_similarity(?, lower(institutions.name)), coalesce(institution_alias_scores.alias_score, 0)) >= ?',
                [$normalizedSearch, $threshold],
            )
            ->orderByRaw(
                'greatest(strict_word_similarity(?, lower(institutions.name)), coalesce(institution_alias_scores.alias_score, 0)) desc',
                [$normalizedSearch],
            )
            ->orderByRaw('case when lower(institutions.name) = ? then 0 else 1 end', [$normalizedSearch])
            ->orderByRaw("length(coalesce(institutions.name, ''))")
            ->orderBy('institutions.name')
            ->orderBy('institutions.id');
    }

    /**
     * @param  Builder<Institution>  $query
     * @param  array<string, mixed>  $options
     * @return Builder<Institution>
     */
    protected function applyScoutSearch(Builder $query, string $search, array $options = []): Builder
    {
        $ids = $this->searchIdsWithScout(
            $search,
            $this->engineResolver->usesTypesense()
                ? ['num_typos' => 0, ...$options]
                : $options,
        );

        if ($ids === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn($query->getModel()->qualifyColumn('id'), $ids);
    }

    /**
     * @return array{ids: ?list<string>, reason: 'local_selected'|'remote_selected'|'remote_error'|'remote_empty'}
     */
    public function remotePublicSearchIds(string $normalizedSearch, bool $fuzzy = false): array
    {
        $gate = app(\App\Platform\Search\Typesense\DiscoverySearchGate::class);

        if ($gate->applies()) {
            $limit = $this->engineResolver->resultLimit();
            $options = [
                'query_by' => 'display_name,name,nicknames,search_text',
                'filter_by' => 'status:=[verified,pending]',
                ...($fuzzy ? ['prioritize_exact_match' => true] : ['num_typos' => 0]),
            ];
            $ids = $gate->validatedIds(
                \App\Platform\Search\Typesense\DiscoverySurface::Institutions,
                static fn (int $perPage, int $page): array => Institution::search($normalizedSearch)
                    ->options([...$options, 'per_page' => $perPage, 'page' => $page])
                    ->paginateRaw($perPage, 'page', $page)
                    ->items(),
                Institution::makeAllSearchableQuery(),
                $limit,
            );

            return $ids === null
                ? ['ids' => null, 'reason' => 'local_selected']
                : ['ids' => $ids, 'reason' => 'remote_selected'];
        }

        if (($admission = $this->engineResolver->admitRemoteSearch()) === null) {
            return ['ids' => null, 'reason' => 'local_selected'];
        }

        $started = hrtime(true);
        $mode = $fuzzy ? 'fuzzy' : 'direct';

        try {
            $engine = $this->engineResolver->usesTypesense() ? 'typesense' : 'other_scout';
            $options = $engine === 'typesense'
                ? [
                    'filter_by' => 'status:=[verified,pending]',
                    ...($fuzzy ? ['prioritize_exact_match' => true] : ['num_typos' => 0]),
                ]
                : [];

            $ids = $this->searchIdsWithScout($normalizedSearch, $options);
            $this->engineResolver->recordRemoteSuccess($admission);

            DiscoveryPerformance::directoryCandidates('institusi', $mode, $engine, 'remote_selected', (hrtime(true) - $started) / 1_000_000, count($ids));

            return ['ids' => $ids, 'reason' => 'remote_selected'];
        } catch (Throwable $exception) {
            $this->recordRemoteOutcome($admission, $exception);
            $this->logScoutFallback(
                $fuzzy ? 'Institution Scout fuzzy search failed, falling back to database fuzzy search' : 'Institution Scout public search failed, falling back to database search',
                $exception,
            );

            return ['ids' => null, 'reason' => 'remote_error'];
        }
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
                'query_by' => 'display_name,name,nicknames,search_text',
                'per_page' => $limit,
                ...$options,
            ]
            : ['per_page' => $limit, ...$options];

        if ($this->engineResolver->usesTypesense()) {
            return $this->hitExtractor->collectTypesenseIds(
                $limit,
                static fn (int $perPage, int $page): array => Institution::search($search)
                    ->options([...$scoutOptions, 'per_page' => $perPage, 'page' => $page])
                    ->paginateRaw($perPage, 'page', $page)
                    ->items(),
            );
        }

        $rawResults = Institution::search($search)
            ->options($scoutOptions)
            ->raw();

        return $this->hitExtractor->extractIds($rawResults);
    }

    protected function logScoutFallback(string $message, Throwable $exception): void
    {
        Log::warning($message, [
            'exception_type' => $exception::class,
        ]);
    }

    public function bustPublicSearchCache(): void
    {
        $this->cache->bumpPublicSearchVersion();
    }

    public function normalizedSearch(string $search): ?string
    {
        return $this->fuzzyMatcher->normalize($search);
    }

    private function recordRemoteOutcome(string $admission, Throwable $exception): void
    {
        if (app(\App\Platform\Search\Typesense\TypesenseErrorClassifier::class)->isInvalidQuery($exception)) {
            app(\App\Platform\Search\ScoutSearchEngineResolver::class)->recordRemoteInvalidQuery($admission);

            return;
        }

        $this->engineResolver->recordRemoteFailure($admission);
    }
}
