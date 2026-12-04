<?php

namespace App\Features\Events\Queries;

use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use App\Features\Events\Models\Event;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\SQLiteConnection;
use InvalidArgumentException;

final readonly class PrimaryOccurrenceSql implements Expression
{
    private function __construct(private string $sql) {}

    public function getValue(Grammar $grammar): string
    {
        return $this->sql;
    }

    public static function forColumn(string $column, ?string $eventsTable = null, bool $publicOnly = false): self
    {
        return new self(self::column($column, $eventsTable, $publicOnly));
    }

    public static function forStartsAtSelect(?string $eventsTable = null): self
    {
        return new self(self::column('starts_at', $eventsTable).' as primary_starts_at');
    }

    public static function forPlannerStartsAt(?string $eventsTable = null): self
    {
        return new self(self::expression('starts_at', $eventsTable, planner: true));
    }

    public static function forPlannerStartsAtSelect(?string $eventsTable = null): self
    {
        return new self(self::expression('starts_at', $eventsTable, planner: true).' as planner_starts_at');
    }

    public static function plannerSortPriority(?string $eventsTable = null): self
    {
        $start = self::expression('starts_at', $eventsTable, planner: true);

        return new self("case when ({$start}) >= ? then 0 when ({$start}) is not null then 1 else 2 end");
    }

    public static function plannerUpcomingSort(?string $eventsTable = null): self
    {
        $start = self::expression('starts_at', $eventsTable, planner: true);

        return new self("case when ({$start}) >= ? then ({$start}) end");
    }

    public static function plannerPastSort(?string $eventsTable = null): self
    {
        $start = self::expression('starts_at', $eventsTable, planner: true);

        return new self("case when ({$start}) < ? then ({$start}) end");
    }

    public static function forEndInstant(?string $eventsTable = null, bool $publicOnly = false): self
    {
        return new self(self::endInstant($eventsTable, $publicOnly));
    }

    public static function forCoalescedEnd(?string $eventsTable = null, bool $publicOnly = false): self
    {
        $endsAt = self::column('ends_at', $eventsTable, $publicOnly);
        $startsAt = self::column('starts_at', $eventsTable, $publicOnly);

        return new self("coalesce({$endsAt}, {$startsAt})");
    }

    public static function forUserTime(int $offsetMinutes, ?string $eventsTable = null, bool $publicOnly = false): self
    {
        return new self(self::startsAtUserTimeExpression($offsetMinutes, $eventsTable, $publicOnly));
    }

    public static function forOccurrenceUserTime(int $offsetMinutes): self
    {
        $column = self::tableIdentifier((new EventOccurrence)->getTable()).'.starts_at';
        $connection = Event::query()->getConnection();

        if (! $connection instanceof PostgresConnection && ! $connection instanceof SQLiteConnection) {
            throw new InvalidArgumentException('Unsupported event schedule database connection.');
        }

        return new self(match ($connection->getDriverName()) {
            'pgsql' => "to_char({$column} + interval '{$offsetMinutes} minutes', 'HH24:MI')",
            'sqlite' => "strftime('%H:%M', datetime({$column}, '{$offsetMinutes} minutes'))",
            default => throw new InvalidArgumentException(sprintf('Unsupported database driver [%s].', $connection->getDriverName())),
        });
    }

    public static function institutionPublicCount(string $eventsTable, string $occurrencesTable, int $statusCount): self
    {
        if ($statusCount < 1) {
            throw new InvalidArgumentException('At least one public event status is required.');
        }

        $eventsTable = self::tableIdentifier($eventsTable);
        $occurrencesTable = self::tableIdentifier($occurrencesTable);
        $placeholders = implode(', ', array_fill(0, $statusCount, '?'));

        $scheduleStatuses = self::sqlStringList(Event::PUBLIC_SCHEDULE_STATUSES);
        $scheduleVisibilities = self::sqlStringList(Event::PUBLIC_SCHEDULE_VISIBILITIES);

        return new self("sum(case when published_at is not null and status in ({$placeholders}) and visibility = ? and exists (select 1 from {$occurrencesTable} where {$occurrencesTable}.event_id = {$eventsTable}.id and {$occurrencesTable}.status in ({$scheduleStatuses}) and {$occurrencesTable}.visibility in ({$scheduleVisibilities})) then 1 else 0 end) as public_count");
    }

    public static function institutionUpcomingCount(string $eventsTable, string $occurrencesTable): self
    {
        $eventsTable = self::tableIdentifier($eventsTable);
        $occurrencesTable = self::tableIdentifier($occurrencesTable);

        return new self("sum(case when exists (select 1 from {$occurrencesTable} where {$occurrencesTable}.event_id = {$eventsTable}.id and {$occurrencesTable}.starts_at is not null and {$occurrencesTable}.starts_at >= ? and {$occurrencesTable}.starts_at <= ?) then 1 else 0 end) as upcoming_count");
    }

    public static function personDashboardStatusPriority(string $eventsTable): self
    {
        $eventsTable = self::tableIdentifier($eventsTable);

        return new self("CASE WHEN {$eventsTable}.status IN ('draft', 'pending', 'needs_changes') THEN 0 ELSE 1 END");
    }

    public static function scheduleTotals(string $table): self
    {
        $end = self::endInstant($table);

        return new self("SUM(CASE WHEN ({$end}) >= ? THEN 1 ELSE 0 END) as upcoming_total, SUM(CASE WHEN ({$end}) < ? THEN 1 ELSE 0 END) as past_total");
    }

    public static function forOccurrenceEnd(string $table): self
    {
        $table = self::tableIdentifier($table);

        return new self("coalesce({$table}.ends_at, {$table}.starts_at)");
    }

    /**
     * @var list<string>
     */
    private const array SupportedColumns = [
        'starts_at',
        'ends_at',
    ];

    public static function column(string $column, ?string $eventsTable = null, bool $publicOnly = false): string
    {
        if (! in_array($column, self::SupportedColumns, true)) {
            throw new InvalidArgumentException("Unsupported primary occurrence column [{$column}].");
        }

        return self::expression($column, $eventsTable, publicOnly: $publicOnly);
    }

    /**
     * End instant of the event schedule: the effective `ends_at` falling back
     * to `starts_at` when an occurrence has no end time.
     *
     * Grouped public submissions hold many occurrences, so their end instant is
     * the latest effective end across every eligible occurrence. An ongoing
     * grouped event therefore stays upcoming until its last eligible
     * occurrence ends instead of falling out of both time scopes.
     */
    public static function endInstant(?string $eventsTable = null, bool $publicOnly = false): string
    {
        $occurrencesTable = self::tableIdentifier((string) config('events.database.tables.event_occurrences', 'event_occurrences'));
        $eventsTable = self::tableIdentifier($eventsTable ?? (new Event)->getTable());

        /** @var PostgresConnection|SQLiteConnection $connection */
        $connection = Event::query()->getConnection();

        $groupKeyExists = self::groupKeyExists($eventsTable, $connection);
        $upcomingStatuses = self::sqlStringList(Event::UPCOMING_SCHEDULE_STATUSES);
        $publicVisibilities = self::sqlStringList(Event::PUBLIC_SCHEDULE_VISIBILITIES);
        $effectiveEnd = "coalesce({$occurrencesTable}.ends_at, {$occurrencesTable}.starts_at)";
        $publicStatuses = self::sqlStringList(Event::PUBLIC_SCHEDULE_STATUSES);
        $primaryEligibility = $publicOnly
            ? " and {$occurrencesTable}.status in ({$publicStatuses}) and {$occurrencesTable}.visibility in ({$publicVisibilities})"
            : '';
        $primaryEffectiveEnd = "(select {$effectiveEnd} from {$occurrencesTable} where {$occurrencesTable}.event_id = {$eventsTable}.id{$primaryEligibility} order by {$occurrencesTable}.starts_at asc, {$occurrencesTable}.created_at asc, {$occurrencesTable}.id asc limit 1)";
        $groupedEffectiveEnd = "(select max({$effectiveEnd}) from {$occurrencesTable} where {$occurrencesTable}.event_id = {$eventsTable}.id and {$occurrencesTable}.status in ({$upcomingStatuses}) and {$occurrencesTable}.visibility in ({$publicVisibilities}))";

        return "(case when {$groupKeyExists} then {$groupedEffectiveEnd} else {$primaryEffectiveEnd} end)";
    }

    private static function expression(string $selectExpression, ?string $eventsTable = null, bool $planner = false, bool $publicOnly = false): string
    {
        $occurrencesTable = self::tableIdentifier((string) config('events.database.tables.event_occurrences', 'event_occurrences'));
        $eventsTable = self::tableIdentifier($eventsTable ?? (new Event)->getTable());

        /** @var PostgresConnection|SQLiteConnection $connection */
        $connection = Event::query()->getConnection();

        $groupKeyExists = self::groupKeyExists($eventsTable, $connection);
        $upcomingStatuses = self::sqlStringList(Event::UPCOMING_SCHEDULE_STATUSES);
        $publicVisibilities = self::sqlStringList(Event::PUBLIC_SCHEDULE_VISIBILITIES);
        $nowUtc = now()->utc()->format('Y-m-d H:i:s');
        $selectExpression = str_replace('#', $occurrencesTable, $selectExpression);
        $eligibility = "{$occurrencesTable}.status in ({$upcomingStatuses}) and {$occurrencesTable}.visibility in ({$publicVisibilities})";

        if ($planner) {
            $excludedStatuses = self::sqlStringList([EventOccurrence::DRAFT, EventOccurrence::ARCHIVED, 'cancelled', 'completed']);
            $publicParent = "({$eventsTable}.status = 'approved' and {$eventsTable}.visibility in ({$publicVisibilities}))";
            $eligibility = "(case when {$publicParent} then ({$eligibility}) else {$occurrencesTable}.status not in ({$excludedStatuses}) end)";
            $groupKeyExists = match ($connection->getDriverName()) {
                'pgsql' => "jsonb_typeof(({$eventsTable}.metadata)::jsonb->'public_submission_group'->'key') = 'string'",
                'sqlite' => "json_type({$eventsTable}.metadata, '$.public_submission_group.key') = 'text'",
                default => throw new InvalidArgumentException('Unsupported event schedule database connection.'),
            };
        }

        $groupedOccurrence = "(select {$selectExpression} from {$occurrencesTable} where {$occurrencesTable}.event_id = {$eventsTable}.id and {$eligibility} and {$occurrencesTable}.starts_at >= '{$nowUtc}' order by {$occurrencesTable}.starts_at asc, {$occurrencesTable}.created_at asc, {$occurrencesTable}.id asc limit 1)";
        $publicScheduleStatuses = self::sqlStringList(Event::PUBLIC_SCHEDULE_STATUSES);
        $primaryEligibility = $publicOnly
            ? " and {$occurrencesTable}.status in ({$publicScheduleStatuses}) and {$occurrencesTable}.visibility in ({$publicVisibilities})"
            : '';
        $managedOccurrence = "(select {$selectExpression} from {$occurrencesTable} where {$occurrencesTable}.event_id = {$eventsTable}.id{$primaryEligibility} order by {$occurrencesTable}.starts_at asc, {$occurrencesTable}.created_at asc, {$occurrencesTable}.id asc limit 1)";

        return "(case when {$groupKeyExists} then {$groupedOccurrence} else {$managedOccurrence} end)";
    }

    public static function startsAtUserTimeExpression(int $offsetMinutes, ?string $eventsTable = null, bool $publicOnly = false): string
    {
        $startsAtSql = self::column('starts_at', $eventsTable, $publicOnly);

        /** @var PostgresConnection|SQLiteConnection $connection */
        $connection = Event::query()->getConnection();

        return match ($connection->getDriverName()) {
            'pgsql' => "to_char(({$startsAtSql}) + interval '{$offsetMinutes} minutes', 'HH24:MI')",
            'sqlite' => "strftime('%H:%M', datetime(({$startsAtSql}), '{$offsetMinutes} minutes'))",
            default => throw new InvalidArgumentException(sprintf('Unsupported database driver [%s].', $connection->getDriverName())),
        };
    }

    private static function groupKeyExists(string $eventsTable, PostgresConnection|SQLiteConnection $connection): string
    {
        return match ($connection->getDriverName()) {
            'pgsql' => "{$eventsTable}.metadata->'public_submission_group'->>'key' is not null",
            'sqlite' => "json_extract({$eventsTable}.metadata, '$.public_submission_group.key') is not null",
            default => throw new InvalidArgumentException(sprintf('Unsupported database driver [%s].', $connection->getDriverName())),
        };
    }

    private static function tableIdentifier(string $table): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\.[A-Za-z_][A-Za-z0-9_]*)*$/D', $table) !== 1) {
            throw new InvalidArgumentException('Invalid event schedule table identifier.');
        }

        return $table;
    }

    /**
     * @param  list<string>  $values
     */
    private static function sqlStringList(array $values): string
    {
        return implode(', ', array_map(
            static fn (string $value): string => "'".str_replace("'", "''", $value)."'",
            $values,
        ));
    }
}
