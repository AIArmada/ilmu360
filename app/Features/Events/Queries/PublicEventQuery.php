<?php

declare(strict_types=1);

namespace App\Features\Events\Queries;

use AIArmada\Events\Data\EventVisibility;
use App\Features\Events\Models\Event;
use Illuminate\Database\Eloquent\Builder;

final class PublicEventQuery
{
    /**
     * @template T of Builder<Event>
     *
     * @param  T  $query
     * @param  list<string>|null  $occurrenceIds
     * @return T
     */
    public static function constrain(Builder $query, bool $requireOccurrence = true, ?array $occurrenceIds = null): Builder
    {
        $table = $query->getModel()->getTable();

        $query
            ->whereIn("{$table}.status", Event::PUBLIC_STATUSES)
            ->where("{$table}.visibility", EventVisibility::Public->value)
            ->whereNotNull("{$table}.published_at");

        if ($requireOccurrence) {
            $query->whereHas('occurrences', function (Builder $occurrences) use ($occurrenceIds): void {
                $occurrences
                    ->whereIn('status', Event::PUBLIC_SCHEDULE_STATUSES)
                    ->whereIn('visibility', Event::PUBLIC_SCHEDULE_VISIBILITIES);

                if ($occurrenceIds !== null) {
                    $occurrences->whereKey($occurrenceIds);
                }
            });
        }

        return $query;
    }
}
