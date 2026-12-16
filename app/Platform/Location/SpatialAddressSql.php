<?php

declare(strict_types=1);

namespace App\Platform\Location;

use AIArmada\Addressing\Support\GeoDistance;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use InvalidArgumentException;

final readonly class SpatialAddressSql implements Expression
{
    private function __construct(private string $sql) {}

    public function getValue(Grammar $grammar): string
    {
        return $this->sql;
    }

    public static function effectiveVenueSelect(Expression $venue, Grammar $grammar): self
    {
        return new self('('.$venue->getValue($grammar).') as venue_id');
    }

    public static function effectiveOwnerIdSelect(Expression $venue, string $eventsTable, Grammar $grammar): self
    {
        $eventsTable = self::identifier($eventsTable);

        return new self('coalesce(('.$venue->getValue($grammar).'), '.$eventsTable.'.institution_id) as owner_id');
    }

    public static function effectiveOwnerTypeSelect(Expression $venue, Grammar $grammar): self
    {
        return new self('case when ('.$venue->getValue($grammar).') is null then ? else ? end as owner_type');
    }

    public static function postgisWithin(string $alias): self
    {
        $alias = self::identifier($alias);

        return new self("ST_DWithin({$alias}.location, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, ?, false)");
    }

    public static function postgisDistance(string $alias, bool $nullable = false): self
    {
        $alias = self::identifier($alias);
        $distance = "(ST_Distance({$alias}.location, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, false) / 1000.0)";

        return new self(($nullable ? "case when {$alias}.location is not null then {$distance} end" : $distance).' as distance_km');
    }

    public static function haversineDistance(string $alias, bool $nullable = false): self
    {
        $alias = self::identifier($alias);
        $distance = GeoDistance::haversineSql("{$alias}.latitude", "{$alias}.longitude");

        return new self(($nullable ? "case when {$alias}.latitude is not null and {$alias}.longitude is not null then {$distance} end" : $distance).' as distance_km');
    }

    public static function haversineWithin(string $alias): self
    {
        $alias = self::identifier($alias);
        $distance = GeoDistance::haversineSql("{$alias}.latitude", "{$alias}.longitude");

        return new self("{$distance} <= ?");
    }

    public static function missingCoordinates(string $alias, bool $postgis): self
    {
        $alias = self::identifier($alias);
        $missing = $postgis ? "{$alias}.location is null" : "{$alias}.latitude is null or {$alias}.longitude is null";

        return new self("case when {$missing} then 1 else 0 end");
    }

    public static function eventCoordinate(Expression $venue, Expression $exists, Grammar $grammar, string $coordinate): self
    {
        if (! in_array($coordinate, ['location', 'latitude', 'longitude'], true)) {
            throw new InvalidArgumentException('Invalid event address coordinate.');
        }

        $venueSql = $venue->getValue($grammar);
        $existsSql = $exists->getValue($grammar);

        return new self("case when ({$venueSql}) is null then institution_addresses.{$coordinate} when {$existsSql} then venue_addresses.{$coordinate} end");
    }

    public static function coordinateBounds(self $coordinate): self
    {
        return new self("({$coordinate->sql}) between cast(? as double precision) and cast(? as double precision)");
    }

    public static function eventHaversineDistance(self $latitude, self $longitude): self
    {
        return new self(GeoDistance::haversineSql($latitude->sql, $longitude->sql).' as distance_km');
    }

    public static function eventHaversineWithin(self $latitude, self $longitude): self
    {
        return new self(GeoDistance::haversineSql($latitude->sql, $longitude->sql).' <= ?');
    }

    private static function identifier(string $alias): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias) !== 1) {
            throw new InvalidArgumentException('Invalid spatial address alias.');
        }

        return $alias;
    }
}
