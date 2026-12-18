<?php

declare(strict_types=1);

namespace App\Features\Persons\Services;

use App\Features\Persons\Api\PersonSearch;
use App\Features\Persons\Api\PersonSearchCache;
use App\Features\Persons\Api\PersonSearchMaintenance;
use App\Features\Persons\Api\PersonWorkflow;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Support\PersonSearchText;
use App\Platform\Search\DatabaseFuzzyMatcher;
use App\Platform\Search\DirectorySearchAdapter;
use App\Platform\Search\DiscoveryPerformance;
use App\Platform\Search\ScoutRawHitExtractor;
use App\Shared\Contracts\SearchEngineResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** @implements DirectorySearchAdapter<Person> */
class PersonSearchService implements DirectorySearchAdapter, PersonSearch, PersonSearchMaintenance
{
    public function __construct(
        private readonly PersonWorkflow $personWorkflow,
        private readonly PersonSearchCache $personSearchCache,
        private readonly SearchEngineResolver $engineResolver,
        private readonly ScoutRawHitExtractor $hitExtractor,
        private readonly DatabaseFuzzyMatcher $fuzzyMatcher,
    ) {}

    public function buildSearchableName(
        ?string $name,
    ): string {
        return PersonSearchText::searchableName($name);
    }

    public function buildSearchableText(Person $person): string
    {
        return PersonSearchText::searchableText($person);
    }

    /**
     * @param  Builder<Person>  $query
     * @return Builder<Person>
     */
    public function applyIndexedSearch(Builder $query, string $search): Builder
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
                $this->logScoutFallback('Person Scout search failed, falling back to local search', $exception);
            }
        }

        return $this->applyIndexedSearchWithLocalIndex($query, $normalizedSearch);
    }

    /**
     * @param  Builder<Person>  $query
     * @return Builder<Person>
     */
    public function applyPublicSearch(Builder $query, string $search): Builder
    {
        $normalizedSearch = $this->normalizedSearch($search);

        if ($normalizedSearch === null) {
            return $query->whereRaw('1 = 0');
        }

        return $this->applyIndexedSearchWithLocalIndex($query, $normalizedSearch);
    }

    /**
     * @param  Builder<Person>  $query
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
            ->tap(fn (Builder $builder): Builder => $this->applyIndexedSearch($builder, $normalizedSearch))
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
     * @param  Builder<Person>  $query
     * @return Builder<Person>
     */
    private function applyIndexedSearchWithLocalIndex(Builder $query, string $search): Builder
    {
        $searchTokens = $this->fuzzyMatcher->tokens($search, 2);

        if ($searchTokens === []) {
            return $query->whereRaw('1 = 0');
        }

        $qualifiedPersonId = $query->getModel()->qualifyColumn('id');

        return $query->where(function (Builder $personQuery) use ($search, $searchTokens, $qualifiedPersonId): void {
            $personQuery->where(function (Builder $indexedQuery) use ($searchTokens, $qualifiedPersonId): void {
                foreach ($searchTokens as $token) {
                    $indexedQuery->whereExists(function ($termQuery) use ($qualifiedPersonId, $token): void {
                        $termQuery->selectRaw('1')
                            ->from('person_search_terms')
                            ->whereColumn('person_search_terms.person_id', $qualifiedPersonId)
                            ->whereRaw('lower(person_search_terms.term::text) like ?', ['%'.mb_strtolower($token).'%']);
                    });
                }
            })->orWhere(function (Builder $unindexedQuery) use ($search, $qualifiedPersonId): void {
                $unindexedQuery->whereNotExists(function ($termQuery) use ($qualifiedPersonId): void {
                    $termQuery->selectRaw('1')
                        ->from('person_search_terms')
                        ->whereColumn('person_search_terms.person_id', $qualifiedPersonId);
                });

                $this->applyDatabaseNameSearch($unindexedQuery, $search);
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

        $ids = $this->personSearchCache->rememberPublicSearchIds($normalizedSearch, fn (): array => $this->publicSearchIdsFromLocalSearch($normalizedSearch));
        DiscoveryPerformance::directoryCandidates('penceramah', 'direct', 'postgresql', $reason, (hrtime(true) - $started) / 1_000_000, count($ids));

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
    private function publicSearchIdsFromLocalSearch(string $normalizedSearch): array
    {
        return array_values(Person::query()
            ->whereIn('status', ['verified', 'pending'])
            ->select('persons.id')
            ->tap(fn (Builder $query): Builder => $this->applyIndexedSearchWithLocalIndex($query, $normalizedSearch))
            ->orderBy('family_name')
            ->orderBy('name')
            ->pluck('persons.id')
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

        $ids = $this->personSearchCache->rememberPublicFuzzySearchIds($normalizedSearch, fn (): array => $this->scopedFuzzySearchIds(
            Person::query()->whereIn('status', ['verified', 'pending']),
            $normalizedSearch,
        ));
        DiscoveryPerformance::directoryCandidates('penceramah', 'fuzzy', 'postgresql', $reason, (hrtime(true) - $started) / 1_000_000, count($ids));

        return $ids;
    }

    /**
     * @param  Builder<Person>  $query
     * @return list<string>
     */
    public function scopedFuzzySearchIds(Builder $query, string $normalizedSearch): array
    {
        return array_values($this->applyPublicFuzzySearch((clone $query)->select('persons.id'), $normalizedSearch)
            ->pluck('persons.id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @param  Builder<Person>  $query
     * @return Builder<Person>
     */
    public function applyPublicFuzzySearch(Builder $query, string $normalizedSearch): Builder
    {
        $query->reorder();

        if (mb_strlen($normalizedSearch) <= 3) {
            $query->whereLike('persons.searchable_name', "%{$normalizedSearch}%");
        }

        return $query
            ->whereRaw(
                'greatest(strict_word_similarity(?, lower(persons.searchable_name)), strict_word_similarity(?, lower(persons.name)), strict_word_similarity(?, lower(persons.family_name))) >= ?',
                [$normalizedSearch, $normalizedSearch, $normalizedSearch, $this->fuzzyMatcher->rankThreshold($normalizedSearch)],
            )
            ->orderByRaw(
                'greatest(strict_word_similarity(?, lower(persons.searchable_name)), strict_word_similarity(?, lower(persons.name)), strict_word_similarity(?, lower(persons.family_name))) desc',
                [$normalizedSearch, $normalizedSearch, $normalizedSearch],
            )
            ->orderByRaw('case when lower(persons.searchable_name) = ? then 0 else 1 end', [$normalizedSearch])
            ->orderByRaw("length(coalesce(persons.searchable_name, ''))")
            ->orderBy('persons.searchable_name')
            ->orderBy('persons.id');
    }

    /**
     * @param  Builder<Person>  $query
     * @return Builder<Person>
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

    /**
     * @return array{ids: ?list<string>, reason: 'local_selected'|'remote_selected'|'remote_error'|'remote_empty'}
     */
    public function remotePublicSearchIds(string $normalizedSearch, bool $fuzzy = false): array
    {
        $gate = app(\App\Platform\Search\Typesense\DiscoverySearchGate::class);

        if ($gate->applies()) {
            $limit = $this->engineResolver->resultLimit();
            $options = [
                'query_by' => 'formatted_name,search_text,name',
                'filter_by' => 'status:=[verified,pending]',
                ...($fuzzy ? ['prioritize_exact_match' => true] : ['num_typos' => 0]),
            ];
            $ids = $gate->validatedIds(
                \App\Platform\Search\Typesense\DiscoverySurface::Persons,
                static fn (int $perPage, int $page): array => Person::search($normalizedSearch)
                    ->options([...$options, 'per_page' => $perPage, 'page' => $page])
                    ->paginateRaw($perPage, 'page', $page)
                    ->items(),
                Person::makeAllSearchableQuery(),
                $limit,
            );

            if ($ids === null) {
                return ['ids' => null, 'reason' => 'local_selected'];
            }

            if (! $fuzzy && $ids === []) {
                return ['ids' => null, 'reason' => 'remote_empty'];
            }

            return ['ids' => $ids, 'reason' => 'remote_selected'];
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

            if (! $fuzzy && $ids === []) {
                return ['ids' => null, 'reason' => 'remote_empty'];
            }

            DiscoveryPerformance::directoryCandidates('penceramah', $mode, $engine, 'remote_selected', (hrtime(true) - $started) / 1_000_000, count($ids));

            return ['ids' => $ids, 'reason' => 'remote_selected'];
        } catch (Throwable $exception) {
            $this->recordRemoteOutcome($admission, $exception);
            $this->logScoutFallback(
                $fuzzy ? 'Person Scout fuzzy search failed, falling back to local fuzzy search' : 'Person Scout public search failed, falling back to local search',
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
                'query_by' => 'formatted_name,search_text,name',
                'per_page' => $limit,
                ...$options,
            ]
            : ['per_page' => $limit, ...$options];

        if ($this->engineResolver->usesTypesense()) {
            return $this->hitExtractor->collectTypesenseIds(
                $limit,
                static fn (int $perPage, int $page): array => Person::search($search)
                    ->options([...$scoutOptions, 'per_page' => $perPage, 'page' => $page])
                    ->paginateRaw($perPage, 'page', $page)
                    ->items(),
            );
        }

        $rawResults = Person::search($search)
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

    public function syncPersonRecord(Person $person): void
    {
        $this->personWorkflow->syncSearchProjection((string) $person->getKey());
    }

    public function reindexAll(int $chunkSize = 100): int
    {
        return $this->personWorkflow->reindexSearch($chunkSize);
    }

    public function purgePersonRecord(Person $person): void
    {
        $this->personWorkflow->purgeSearchProjection((string) $person->getKey());
    }

    public function bustPublicSearchCache(): void
    {
        $this->personSearchCache->bumpPublicSearchVersion();
    }

    public function normalizedSearch(string $search): ?string
    {
        return $this->fuzzyMatcher->normalize($search);
    }

    /**
     * @param  Builder<Person>  $query
     * @return Builder<Person>
     */
    private function applyDatabaseNameSearch(Builder $query, string $search): Builder
    {
        $normalizedSearch = trim($search);

        if ($normalizedSearch === '') {
            return $query;
        }

        $collapsedSearch = preg_replace('/\s+/u', ' ', $normalizedSearch) ?? '';
        $collapsedWildcardSearch = '%'.str_replace(' ', '%', $collapsedSearch).'%';
        $searchTokens = array_values(array_filter(explode(' ', $collapsedSearch), static fn (string $token): bool => $token !== ''));

        $qualifiedPersonId = $query->getModel()->qualifyColumn('id');

        return $query->where(function (Builder $personQuery) use ($collapsedSearch, $collapsedWildcardSearch, $qualifiedPersonId, $searchTokens): void {
            $personQuery->where(function (Builder $nameQuery) use ($collapsedSearch, $collapsedWildcardSearch, $qualifiedPersonId): void {
                $nameQuery->whereLike('name', "%{$collapsedSearch}%")
                    ->orWhereLike('family_name', "%{$collapsedSearch}%")
                    ->orWhereLike(DB::raw("concat(coalesce(name, ''), ' ', coalesce(family_name, ''))"), $collapsedWildcardSearch)
                    ->orWhereExists(function ($alternateNameQuery) use ($collapsedSearch, $qualifiedPersonId): void {
                        $alternateNameQuery->selectRaw('1')
                            ->from('person_names')
                            ->whereColumn('person_names.person_id', $qualifiedPersonId)
                            ->whereLike('person_names.full_name', "%{$collapsedSearch}%");
                    });
            });

            foreach ($searchTokens as $token) {
                if (mb_strlen($token) < 2) {
                    continue;
                }

                $personQuery->orWhereLike('name', "%{$token}%")
                    ->orWhereLike('family_name', "%{$token}%")
                    ->orWhereExists(function ($alternateNameQuery) use ($qualifiedPersonId, $token): void {
                        $alternateNameQuery->selectRaw('1')
                            ->from('person_names')
                            ->whereColumn('person_names.person_id', $qualifiedPersonId)
                            ->whereLike('person_names.full_name', "%{$token}%");
                    });
            }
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
