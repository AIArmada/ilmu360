<?php

declare(strict_types=1);

namespace App\Features\Places\Services;

use App\Features\Places\Api\VenueSearch;
use App\Features\Places\Api\VenueSearchCache;
use App\Features\Places\Models\Venue;
use App\Platform\Search\DatabaseFuzzyMatcher;
use App\Platform\Search\DirectorySearchAdapter;
use Illuminate\Database\Eloquent\Builder;

/** @implements DirectorySearchAdapter<Venue> */
class VenueSearchService implements DirectorySearchAdapter, VenueSearch
{
    public function __construct(
        private readonly VenueSearchCache $cache,
        private readonly DatabaseFuzzyMatcher $fuzzyMatcher,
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
}
