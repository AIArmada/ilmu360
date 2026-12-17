<?php

declare(strict_types=1);

namespace App\Platform\Location;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class DirectoryAddressAreaPredicate
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $addressQuery
     * @param  list<array{role: string, id: string}>  $pairs
     */
    public static function apply(Builder $addressQuery, array $pairs): void
    {
        $distinctPairs = array_values(array_unique($pairs, SORT_REGULAR));

        if ($distinctPairs === []) {
            return;
        }

        $addressQuery->whereHas('areaAssignments', static function (Builder $assignments) use ($distinctPairs): void {
            $assignments->where(static function (Builder $matching) use ($distinctPairs): void {
                foreach ($distinctPairs as $pair) {
                    $matching->orWhere(static fn (Builder $assignment): Builder => $assignment
                        ->where('role', $pair['role'])
                        ->where('address_area_id', $pair['id']));
                }
            })
                ->select('address_id')
                ->groupBy('address_id')
                ->havingRaw('count(distinct (role, address_area_id)) = ?', [count($distinctPairs)]);
        });
    }
}
