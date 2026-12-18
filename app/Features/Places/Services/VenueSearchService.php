<?php

declare(strict_types=1);

namespace App\Features\Places\Services;

use App\Features\Places\Api\VenueSearch;
use App\Features\Places\Api\VenueSearchCache;
use App\Features\Places\Models\Venue;
use App\Platform\Search\DatabaseFuzzyMatcher;
use App\Platform\Search\DirectorySearchAdapter;
use App\Platform\Search\DiscoveryPerformance;
use App\Platform\Search\ScoutRawHitExtractor;
use App\Shared\Contracts\SearchEngineResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/** @implements DirectorySearchAdapter<Venue> */
class VenueSearchService implements DirectorySearchAdapter, VenueSearch
{
    public function __construct(
        private readonly VenueSearchCache $cache,
        private readonly DatabaseFuzzyMatcher $fuzzyMatcher,
        private readonly SearchEngineResolver $engineResolver,
        private readonly ScoutRawHitExtractor $hitExtractor,
    ) {}

    public function normalizedSearch(string $search): ?string
    {
        return $this->fuzzyMatcher->normalize($search);
    }

    /**
     * @param  Builder<Venue>  $query
     * @return Builder<Venue>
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
     * @return list<string>
     */
    public function publicSearchIds(string $search): array
    {
        $normalizedSearch = $this->normalizedSearch($search);

        if ($normalizedSearch === null) {
            return [];
        }

        return $this->cache->rememberPublicSearchIds($normalizedSearch, fn (): array => array_values(Venue::query()
            ->publiclyVisible()
            ->where('venues.status', 'verified')
            ->select('venues.id')
            ->tap(fn (Builder $query): Builder => $this->applyDatabaseSearch($query, $normalizedSearch))
            ->orderBy('venues.name')
            ->orderBy('venues.id')
            ->pluck('venues.id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all()));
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

        return $this->cache->rememberPublicFuzzySearchIds($normalizedSearch, fn (): array => $this->scopedFuzzySearchIds(
            Venue::query()->publiclyVisible()->where('venues.status', 'verified'),
            $normalizedSearch,
        ));
    }

    /**
     * @param  Builder<Venue>  $query
     * @return list<string>
     */
    public function scopedFuzzySearchIds(Builder $query, string $normalizedSearch): array
    {
        return array_values($this->applyPublicFuzzySearch((clone $query)->select('venues.id'), $normalizedSearch)
            ->pluck('venues.id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @param  Builder<Venue>  $query
     * @return Builder<Venue>
     */
    public function applyPublicFuzzySearch(Builder $query, string $normalizedSearch): Builder
    {
        return $query
            ->reorder()
            ->whereRaw(
                "greatest(strict_word_similarity(?, lower(venues.name)), strict_word_similarity(?, lower(replace(venues.slug, '-', ' ')))) >= ?",
                [$normalizedSearch, $normalizedSearch, $this->fuzzyMatcher->rankThreshold($normalizedSearch)],
            )
            ->orderByRaw(
                "greatest(strict_word_similarity(?, lower(venues.name)), strict_word_similarity(?, lower(replace(venues.slug, '-', ' ')))) desc",
                [$normalizedSearch, $normalizedSearch],
            )
            ->orderByRaw('case when lower(venues.name) = ? then 0 else 1 end', [$normalizedSearch])
            ->orderBy('venues.name')
            ->orderBy('venues.id');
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
                'query_by' => 'name,search_text,institution_names,facility_names,slug',
                'filter_by' => 'status:=verified',
                ...($fuzzy ? ['prioritize_exact_match' => true] : ['num_typos' => 0]),
            ];
            $ids = $gate->validatedIds(
                \App\Platform\Search\Typesense\DiscoverySurface::Venues,
                static fn (int $perPage, int $page): array => Venue::search($normalizedSearch)
                    ->options([...$options, 'per_page' => $perPage, 'page' => $page])
                    ->paginateRaw($perPage, 'page', $page)
                    ->items(),
                Venue::makeAllSearchableQuery(),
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

        try {
            $engine = $this->engineResolver->usesTypesense() ? 'typesense' : 'other_scout';
            $options = $engine === 'typesense'
                ? [
                    'query_by' => 'name,search_text,institution_names,facility_names,slug',
                    'filter_by' => 'status:=verified',
                    ...($fuzzy ? ['prioritize_exact_match' => true] : ['num_typos' => 0]),
                    'per_page' => $this->engineResolver->resultLimit(),
                ]
                : ['per_page' => $this->engineResolver->resultLimit()];

            $ids = $engine === 'typesense'
                ? $this->hitExtractor->collectTypesenseIds(
                    $this->engineResolver->resultLimit(),
                    static fn (int $perPage, int $page): array => Venue::search($normalizedSearch)
                        ->options([...$options, 'per_page' => $perPage, 'page' => $page])
                        ->paginateRaw($perPage, 'page', $page)
                        ->items(),
                )
                : $this->hitExtractor->extractIds(Venue::search($normalizedSearch)->options($options)->raw());

            $this->engineResolver->recordRemoteSuccess($admission);
            DiscoveryPerformance::directoryCandidates('tempat', $fuzzy ? 'fuzzy' : 'direct', $engine, 'remote_selected', (hrtime(true) - $started) / 1_000_000, count($ids));

            return ['ids' => $ids, 'reason' => 'remote_selected'];
        } catch (Throwable $exception) {
            $this->recordRemoteOutcome($admission, $exception);
            Log::warning('Venue Scout search failed, falling back to database search', ['exception_type' => $exception::class]);

            return ['ids' => null, 'reason' => 'remote_error'];
        }
    }

    public function bustPublicSearchCache(): void
    {
        $this->cache->bumpPublicSearchVersion();
    }

    /**
     * @param  Builder<Venue>  $query
     * @return Builder<Venue>
     */
    private function applyDatabaseSearch(Builder $query, string $normalizedSearch): Builder
    {
        $collapsedWildcardSearch = '%'.str_replace(' ', '%', $normalizedSearch).'%';
        $searchTokens = $this->fuzzyMatcher->tokens($normalizedSearch, 2);

        return $query->where(function (Builder $innerQuery) use ($normalizedSearch, $collapsedWildcardSearch, $searchTokens): void {
            $this->applySingleTermDatabaseSearch($innerQuery, $normalizedSearch, $collapsedWildcardSearch);

            if (count($searchTokens) < 2) {
                return;
            }

            $innerQuery->orWhere(function (Builder $tokenQuery) use ($searchTokens): void {
                foreach ($searchTokens as $token) {
                    $tokenQuery->where(function (Builder $singleTokenQuery) use ($token): void {
                        $this->applySingleTermDatabaseSearch($singleTokenQuery, $token, "%{$token}%");
                    });
                }
            });
        });
    }

    /**
     * @param  Builder<Venue>  $query
     */
    private function applySingleTermDatabaseSearch(Builder $query, string $term, string $wildcardTerm): void
    {
        $query
            ->whereRaw('lower(venues.name::text) like ?', [mb_strtolower("%{$term}%")])
            ->when($wildcardTerm !== "%{$term}%", static fn (Builder $builder): Builder => $builder->orWhereRaw('lower(venues.name::text) like ?', [mb_strtolower($wildcardTerm)]))
            ->orWhereLike('venues.slug', "%{$term}%")
            ->orWhereLike('venues.description', "%{$term}%")
            ->when($wildcardTerm !== "%{$term}%", static fn (Builder $builder): Builder => $builder->orWhereLike('venues.description', $wildcardTerm))
            ->orWhereHas('addresses', static function (Builder $addressQuery) use ($term, $wildcardTerm): void {
                $addressQuery
                    ->whereLike('line1', "%{$term}%")
                    ->when($wildcardTerm !== "%{$term}%", static fn (Builder $builder): Builder => $builder->orWhereLike('line1', $wildcardTerm))
                    ->orWhereLike('line2', "%{$term}%")
                    ->orWhereLike('postcode', "%{$term}%")
                    ->orWhereLike('city', "%{$term}%")
                    ->orWhereLike('state', "%{$term}%")
                    ->orWhereLike('country', "%{$term}%");
            });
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
