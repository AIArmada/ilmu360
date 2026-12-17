<?php

declare(strict_types=1);

namespace App\Platform\Search;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Shared\Cache\DiscoveryCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Throwable;

final class DirectoryPageQuery
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @param  'institusi'|'penceramah'|'rujukan'|'tempat'  $surface
     * @return LengthAwarePaginator<int, TModel>
     */
    public static function paginate(Builder $query, int $page, int $perPage, array $paginationMeta, string $surface): LengthAwarePaginator
    {
        $page = DiscoveryPageBounds::validate($page, $perPage);
        $started = hrtime(true);
        $items = (clone $query)->forPage($page, $perPage)->get();

        return self::complete($query, $items, $page, $perPage, $paginationMeta, $surface, $started);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  Builder<TModel>  $hydrationQuery
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @param  'institusi'|'rujukan'|'tempat'  $surface
     * @return LengthAwarePaginator<int, TModel>
     */
    public static function paginateSearch(Builder $query, Builder $hydrationQuery, int $page, int $perPage, array $paginationMeta, string $surface, string $search, bool $cacheable = true, bool $ranked = false): LengthAwarePaginator
    {
        $page = DiscoveryPageBounds::validate($page, $perPage);

        if (! $cacheable || ! (bool) config('discovery.cache.enabled', true) || $page !== 1 || $perPage > 50 || mb_strlen($search) > 200 || OwnerContext::resolve() instanceof Model || $query->getModel()->getConnection()->transactionLevel() > 0) {
            return self::paginateLiveSearch($query, $page, $perPage, $paginationMeta, $surface, $ranked);
        }

        $started = hrtime(true);
        $versionKey = match ($surface) {
            'institusi' => config('discovery.cache.versions.institutions_search', 'discovery:v:institutions:search'),
            'rujukan' => config('discovery.cache.versions.references_search', 'discovery:v:references:search'),
            default => config('discovery.cache.versions.venues_search', 'discovery:v:venues:search'),
        };

        if (! is_string($versionKey) || $versionKey === '') {
            return self::paginateLiveSearch($query, $page, $perPage, $paginationMeta, $surface, $ranked);
        }

        $model = $query->getModel();
        $column = $model->qualifyColumn($model->getKeyName());
        $selection = (clone $query)->withoutEagerLoads()->select($column)->toBase();
        $key = 'discovery:directory:search-page:'.$surface.':'.hash('sha256', serialize([
            $selection->toSql(), $selection->getBindings(), $perPage,
        ]));
        $cache = app(DiscoveryCache::class);

        try {
            $generation = $cache->version($versionKey);
        } catch (Throwable) {
            return self::paginateLiveSearch($query, $page, $perPage, $paginationMeta, $surface, $ranked);
        }

        $countMs = 0.0;
        $countExecuted = false;

        /** @var array{ids: list<string>, total: int} $result */
        $result = $cache->remember(
            $versionKey,
            $key,
            (int) config('discovery.cache.ttls.search_public', 300),
            static function () use ($selection, $query, $column, $perPage, $ranked, &$countMs, &$countExecuted): array {
                if ($ranked) {
                    $countExecuted = true;

                    return self::rankedPageSelection($query, $perPage);
                }

                $ids = (clone $selection)->limit($perPage)->pluck($column)
                    ->map(static fn (mixed $id): string => (string) $id)->values()->all();
                $countStarted = hrtime(true);
                $countExecuted = count($ids) === $perPage;
                $total = $countExecuted ? (clone $query)->reorder()->count() : count($ids);
                $countMs = (hrtime(true) - $countStarted) / 1_000_000;

                return ['ids' => $ids, 'total' => $total];
            },
        );

        $positions = array_flip($result['ids']);
        $items = $result['ids'] === []
            ? $model->newCollection()
            : (clone $hydrationQuery)->whereIn($column, $result['ids'])->get()
                ->sortBy(static fn (Model $item): int => $positions[(string) $item->getKey()] ?? PHP_INT_MAX)->values();

        try {
            $currentGeneration = $cache->existingVersion($versionKey);
        } catch (Throwable) {
            $currentGeneration = null;
        }

        if ($currentGeneration !== $generation || $items->count() !== count($result['ids'])) {
            return self::paginateLiveSearch($query, $page, $perPage, $paginationMeta, $surface, $ranked);
        }

        DiscoveryPerformance::directoryPage($surface, max(0.0, (hrtime(true) - $started) / 1_000_000 - $countMs), $countMs, $items->count(), $result['total'], $countExecuted);

        return new LengthAwarePaginator($items, $result['total'], $perPage, $page, $paginationMeta);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @param  'institusi'|'rujukan'|'tempat'  $surface
     * @return LengthAwarePaginator<int, TModel>
     */
    private static function paginateLiveSearch(Builder $query, int $page, int $perPage, array $paginationMeta, string $surface, bool $ranked): LengthAwarePaginator
    {
        if (! $ranked) {
            return self::paginate($query, $page, $perPage, $paginationMeta, $surface);
        }

        $started = hrtime(true);
        $selection = clone $query;

        if ($selection->getQuery()->columns === null) {
            $selection->select($selection->getModel()->qualifyColumn('*'));
        }

        $items = $selection->selectRaw('count(*) over () as matching_total')->forPage($page, $perPage)->get();
        $first = $items->first();
        $total = $first instanceof Model
            ? (int) $first->getAttribute('matching_total')
            : ($page === 1 ? 0 : (clone $query)->reorder()->count());

        foreach ($items as $item) {
            $item->offsetUnset('matching_total');
            $item->syncOriginal();
        }

        DiscoveryPerformance::directoryPage($surface, (hrtime(true) - $started) / 1_000_000, 0.0, $items->count(), $total, true);

        return new LengthAwarePaginator($items, $total, $perPage, $page, $paginationMeta);
    }

    /**
     * @param  Builder<*>  $query
     * @return array{ids: list<string>, total: int}
     */
    private static function rankedPageSelection(Builder $query, int $perPage): array
    {
        $model = $query->getModel();
        $column = $model->qualifyColumn($model->getKeyName());
        $rows = (clone $query)->withoutEagerLoads()->select($column.' as discovery_id')->toBase()
            ->selectRaw('count(*) over () as matching_total')
            ->limit($perPage)
            ->get();
        $first = $rows->first();
        $total = $first !== null ? (int) $first->matching_total : 0;

        return [
            'ids' => array_values($rows->map(static fn (object $row): string => (string) $row->discovery_id)->all()),
            'total' => $total,
        ];
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  Collection<int, TModel>  $items
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @param  'institusi'|'penceramah'|'rujukan'|'tempat'  $surface
     * @return LengthAwarePaginator<int, TModel>
     */
    public static function complete(Builder $query, Collection $items, int $page, int $perPage, array $paginationMeta, string $surface, int|float $started, ?float $eagerHydrationMs = null): LengthAwarePaginator
    {
        $countStarted = hrtime(true);
        $inferredTotal = $items->count() < $perPage && ($page === 1 || $items->isNotEmpty());
        $total = $inferredTotal
            ? ($page - 1) * $perPage + $items->count()
            : (clone $query)->reorder()->count();

        DiscoveryPerformance::directoryPage(
            $surface,
            ($countStarted - $started) / 1_000_000,
            (hrtime(true) - $countStarted) / 1_000_000,
            $items->count(),
            $total,
            ! $inferredTotal,
            $eagerHydrationMs,
        );

        return new LengthAwarePaginator($items, $total, $perPage, $page, $paginationMeta);
    }

    /**
     * @template TModel of Model
     *
     * @param  LengthAwarePaginator<int, TModel>  $paginator
     * @param  'institusi'|'penceramah'|'rujukan'|'tempat'  $surface
     * @return LengthAwarePaginator<int, TModel>
     */
    public static function recordResult(LengthAwarePaginator $paginator, string $surface, int|float $started): LengthAwarePaginator
    {
        DiscoveryPerformance::directoryResult($surface, (hrtime(true) - $started) / 1_000_000, $paginator->total(), $paginator->count());

        return $paginator;
    }
}
