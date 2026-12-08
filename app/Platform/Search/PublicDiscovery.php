<?php

declare(strict_types=1);

namespace App\Platform\Search;

use App\Shared\Discovery\PublicDiscoveryAdapter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;

final class PublicDiscovery
{
    /**
     * @template TModel of Model
     * @param  Builder<TModel>  $base
     * @param  Builder<TModel>  $directBase
     * @param  PublicDiscoveryAdapter<TModel>  $adapter
     * @param  'institusi'|'penceramah'|'rujukan'|'tempat'  $surface
     * @return LengthAwarePaginator<int, TModel>
     */
    public function paginate(
        Request $request,
        string $search,
        int $perPage,
        Builder $base,
        Builder $directBase,
        PublicDiscoveryAdapter $adapter,
        string $surface,
    ): LengthAwarePaginator {
        $page = max(1, $request->integer('page', 1));
        $meta = ['path' => Paginator::resolveCurrentPath(), 'query' => $request->query()];
        $normalizedSearch = $adapter->normalizedSearch($search);

        if ($normalizedSearch === null) {
            return DirectoryPageQuery::paginate((clone $directBase)->whereRaw('1 = 0'), $page, $perPage, $meta, $surface)
                ->appends($request->query());
        }

        $directQuery = $adapter->applyPublicSearch(clone $directBase, $normalizedSearch);
        $directMatches = DirectoryPageQuery::paginate($directQuery, $page, $perPage, $meta, $surface)
            ->appends($request->query());

        if ($directMatches->total() > 0 || mb_strlen($normalizedSearch) < 3) {
            return $directMatches;
        }

        $fuzzyQuery = $adapter->applyPublicFuzzySearch(clone $base, $normalizedSearch);

        return DirectoryPageQuery::paginate($fuzzyQuery, $page, $perPage, $meta, $surface)
            ->appends($request->query());
    }
}
