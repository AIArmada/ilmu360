<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;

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
