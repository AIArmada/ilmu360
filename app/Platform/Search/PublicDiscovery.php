<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;

final class PublicDiscovery
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $base
     * @param  Builder<TModel>  $directBase
     * @param  DirectorySearchAdapter<TModel>  $adapter
     * @param  'institusi'|'penceramah'|'rujukan'|'tempat'  $surface
     * @return LengthAwarePaginator<int, TModel>
     */
    public function paginate(
        Request $request,
        string $search,
        int $perPage,
        Builder $base,
        Builder $directBase,
        DirectorySearchAdapter $adapter,
        string $surface,
        ?string $rotationSeed = null,
        bool $upcomingFirst = false,
    ): LengthAwarePaginator {
        $page = DiscoveryPageBounds::validate($request->integer('page', 1), $perPage);
        $meta = ['path' => Paginator::resolveCurrentPath(), 'query' => $request->query()];
        $normalizedSearch = $adapter->normalizedSearch($search);

        if ($normalizedSearch === null) {
            return DirectoryPageQuery::paginate((clone $directBase)->whereRaw('1 = 0'), $page, $perPage, $meta, $surface)
                ->appends($request->query());
        }

        $directQuery = $adapter->applyPublicSearch(clone $directBase, $normalizedSearch);
        $directMatches = match (true) {
            $rotationSeed !== null && $surface === 'institusi' => DirectoryRotation::paginate($directQuery, 'institutions.id', $rotationSeed, $page, $perPage, $meta, $surface),
            $rotationSeed !== null && $surface === 'penceramah' => DirectoryRotation::paginate($directQuery, 'persons.id', $rotationSeed, $page, $perPage, $meta, $surface),
            default => DirectoryPageQuery::paginate($directQuery, $page, $perPage, $meta, $surface),
        };

        $directMatches->appends($request->query());

        if ($directMatches->total() > 0 || mb_strlen($normalizedSearch) < 3) {
            return $directMatches;
        }

        $fuzzyQuery = $adapter->applyPublicFuzzySearch(clone $base, $normalizedSearch);

        if ($upcomingFirst) {
            $fuzzyQuery->reorder()->orderByDesc('events_count')->orderBy('persons.id');
        }

        return DirectoryPageQuery::paginate($fuzzyQuery, $page, $perPage, $meta, $surface)
            ->appends($request->query());
    }
}
