<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @template TModel of Model
 *
 * @extends LengthAwarePaginator<int, TModel>
 */
final class DirectoryContinuationPaginator extends LengthAwarePaginator
{
    /** @param LengthAwarePaginator<int, TModel> $paginator */
    public function __construct(
        LengthAwarePaginator $paginator,
        public readonly string $directorySeed,
        public readonly ?string $nextCursor,
        public readonly bool $isContinuation,
    ) {
        parent::__construct(
            $paginator->getCollection(),
            $paginator->total(),
            $paginator->perPage(),
            $paginator->currentPage(),
            $paginator->getOptions(),
        );
    }
}
