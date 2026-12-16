<?php

namespace App\Features\Events\Queries;

use App\Features\Events\Models\Event;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Builder as QueryBuilder;
use InvalidArgumentException;

final readonly class PrimaryLocationSql implements Expression
{
    private function __construct(private string $sql) {}

    public function getValue(Grammar $grammar): string
    {
        return $this->sql;
    }

    public static function effectiveVenue(string $eventsTable): self
    {
        $eventsTable = self::identifier($eventsTable);
        $primaryVenue = self::venueId($eventsTable);

        return new self("coalesce({$eventsTable}.default_venue_id, {$primaryVenue})");
    }

    public static function effectiveOccurrenceVenue(string $eventsTable, string $eventLocationAlias, string $occurrenceLocationAlias): self
    {
        $eventsTable = self::identifier($eventsTable);
        $eventLocationAlias = self::identifier($eventLocationAlias);
        $occurrenceLocationAlias = self::identifier($occurrenceLocationAlias);

        return new self("coalesce({$occurrenceLocationAlias}.venue_id, {$eventsTable}.default_venue_id, {$eventLocationAlias}.venue_id)");
    }

    public static function selectedOccurrenceRowsQuery(): QueryBuilder
    {
        return (new Event)->getConnection()->table(self::table())
            ->select(['event_id', 'event_occurrence_id', 'venue_id'])
            ->distinct('event_id', 'event_occurrence_id')
            ->whereNotNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->where('status', 'active')
            ->where('visibility', 'public')
            ->whereNotNull('venue_id')
            ->orderBy('event_id')
            ->orderBy('event_occurrence_id')
            ->orderByRaw("case when location_role = 'primary' then 0 else 1 end")
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    public static function venueExists(string $eventsTable, string $venueTable): self
    {
        return self::venueExistsFor(self::effectiveVenue($eventsTable), $venueTable);
    }

    public static function venueExistsFor(self $effectiveVenue, string $venueTable): self
    {
        $venueTable = self::identifier($venueTable);

        $venueSql = $effectiveVenue->sql;

        return new self("exists (select 1 from {$venueTable} where {$venueTable}.id = ({$venueSql}))");
    }

    private static function identifier(string $table): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\.[A-Za-z_][A-Za-z0-9_]*)*$/D', $table) !== 1) {
            throw new InvalidArgumentException('Invalid primary location table identifier.');
        }

        return $table;
    }

    /**
     * Canonical event-level primary ordering shared by the Event::primaryLocation
     * relation, the nearby scalar subquery, and the location filter constraints:
     * sort_order, created_at, id. The selected row may carry a null venue id;
     * callers must not skip it, matching the PHP resolver exactly.
     */
    public static function table(): string
    {
        return self::identifier((string) config('events.database.tables.event_locations', 'event_locations'));
    }

    public static function venueId(?string $eventsTable = null): string
    {
        $locationTable = self::table();
        $eventsTable = self::identifier($eventsTable ?? (new Event)->getTable());

        return "(select {$locationTable}.venue_id from {$locationTable}"
            ." where {$locationTable}.event_id = {$eventsTable}.id"
            .self::selectedScopeSql($locationTable)
            .self::selectedOrderSql($locationTable).' limit 1)';
    }

    /**
     * Scalar id of the selected canonical primary row, correlated to the
     * given locations table reference. Through-relations pin their
     * intermediate row to this id BEFORE joining venues, so a leading row
     * with a null or missing venue resolves null instead of silently
     * matching a later primary row's venue through the inner join.
     */
    public static function selectedId(string $locationsTable): string
    {
        $table = self::table();

        return "(select selected.id from {$table} as selected"
            ." where selected.event_id = {$locationsTable}.event_id"
            .self::selectedScopeSql('selected')
            .self::selectedOrderSql('selected').' limit 1)';
    }

    public static function selectedIdQuery(string $locationsTable): QueryBuilder
    {
        return (new Event)->getConnection()->table(self::table().' as selected')
            ->select('selected.id')
            ->whereColumn('selected.event_id', "{$locationsTable}.event_id")
            ->whereNull('selected.event_occurrence_id')
            ->whereNull('selected.event_session_id')
            ->where('selected.location_role', 'primary')
            ->where('selected.status', 'active')
            ->where('selected.visibility', 'public')
            ->orderBy('selected.sort_order')
            ->orderBy('selected.created_at')
            ->orderBy('selected.id')
            ->limit(1);
    }

    private static function selectedScopeSql(string $alias): string
    {
        return " and {$alias}.event_occurrence_id is null"
            ." and {$alias}.event_session_id is null"
            ." and {$alias}.location_role = 'primary'"
            ." and {$alias}.status = 'active'"
            ." and {$alias}.visibility = 'public'";
    }

    private static function selectedOrderSql(string $alias): string
    {
        return " order by {$alias}.sort_order asc, {$alias}.created_at asc, {$alias}.id asc";
    }

    public static function selectedRowsQuery(): QueryBuilder
    {
        return (new Event)->getConnection()->table(self::table())
            ->select(['event_id', 'id', 'venue_id'])
            ->distinct('event_id')
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->where('location_role', 'primary')
            ->where('status', 'active')
            ->where('visibility', 'public')
            ->orderBy('event_id')
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    public static function constrainToSelected(QueryBuilder $query): void
    {
        $table = self::table();

        $query->whereNull("{$table}.event_occurrence_id")
            ->whereNull("{$table}.event_session_id")
            ->where("{$table}.location_role", 'primary')
            ->where("{$table}.status", 'active')
            ->where("{$table}.visibility", 'public')
            ->whereIn("{$table}.id", function (QueryBuilder $subquery) use ($table): void {
                $subquery->select('selected.id')
                    ->from("{$table} as selected")
                    ->whereColumn('selected.event_id', "{$table}.event_id")
                    ->whereNull('selected.event_occurrence_id')
                    ->whereNull('selected.event_session_id')
                    ->where('selected.location_role', 'primary')
                    ->where('selected.status', 'active')
                    ->where('selected.visibility', 'public')
                    ->orderBy('selected.sort_order')
                    ->orderBy('selected.created_at')
                    ->orderBy('selected.id')
                    ->limit(1);
            });
    }
}
