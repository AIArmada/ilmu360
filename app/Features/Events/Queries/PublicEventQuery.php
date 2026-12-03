<?php

declare(strict_types=1);

namespace App\Features\Events\Queries;

use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\Models\Event;
use Illuminate\Database\Eloquent\Builder;

final class PublicEventQuery
{
    /**
     * @template T of Builder<Event>
     *
     * @param  T  $query
     * @return T
     */
    public static function constrain(Builder $query): Builder
    {
        $table = $query->getModel()->getTable();

        $query
            ->whereIn("{$table}.status", Event::PUBLIC_STATUSES)
            ->where("{$table}.visibility", EventVisibility::Public->value)
            ->whereNotNull("{$table}.published_at")
            ->whereHas('occurrences', function (Builder $occurrences): void {
                $occurrences
                    ->whereIn('status', Event::PUBLIC_SCHEDULE_STATUSES)
                    ->whereIn('visibility', Event::PUBLIC_SCHEDULE_VISIBILITIES);
            });

        return $query;
    }
}
