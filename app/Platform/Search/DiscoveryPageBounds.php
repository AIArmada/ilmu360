<?php

declare(strict_types=1);

namespace App\Platform\Search;

final class DiscoveryPageBounds
{
    public static function maxPage(int $perPage): int
    {
        $maxOffset = max(0, (int) config('discovery.pagination.max_offset', 10000));

        return intdiv($maxOffset, max(1, $perPage)) + 1;
    }

    public static function validate(int $page, int $perPage): int
    {
        $page = max(1, $page);

        abort_if($page > self::maxPage($perPage), 422, __('Refine your search or filters to explore more results.'));

        return $page;
    }

    public static function accessibleLastPage(int $lastPage, int $perPage): int
    {
        return min($lastPage, self::maxPage($perPage));
    }
}
