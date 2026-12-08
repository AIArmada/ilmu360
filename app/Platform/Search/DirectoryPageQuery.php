<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Illuminate\Database\Eloquent\Builder;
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
        );

        return new LengthAwarePaginator($items, $total, $perPage, $page, $paginationMeta);
    }
}
