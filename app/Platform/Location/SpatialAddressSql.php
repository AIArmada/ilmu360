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

    public static function postgisWithin(string $alias): self
    {
        $alias = self::identifier($alias);

        return new self("ST_DWithin({$alias}.location, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, ?)");
    }

    public static function postgisDistance(string $alias, bool $nullable = false): self
    {
        $alias = self::identifier($alias);
        $distance = "(ST_Distance({$alias}.location, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography) / 1000.0)";

        return new self(($nullable ? "case when {$alias}.location is not null then {$distance} end" : $distance).' as distance_km');
    }

    public static function haversineDistance(string $alias, ?string $driver, bool $nullable = false): self
    {
        $alias = self::identifier($alias);
        $distance = GeoDistance::haversineSql("{$alias}.latitude", "{$alias}.longitude", $driver);

        return new self(($nullable ? "case when {$alias}.latitude is not null and {$alias}.longitude is not null then {$distance} end" : $distance).' as distance_km');
    }

    public static function haversineWithin(string $alias, ?string $driver): self
    {
        $alias = self::identifier($alias);
        $distance = GeoDistance::haversineSql("{$alias}.latitude", "{$alias}.longitude", $driver);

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

    public static function eventPostgisWithin(Expression $venue, Expression $exists, Grammar $grammar): self
    {
        $venueSql = $venue->getValue($grammar);
        $existsSql = $exists->getValue($grammar);

        return new self("( (({$venueSql}) is null and institution_addresses.location is not null and ST_DWithin(institution_addresses.location, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, ?)) or (({$venueSql}) is not null and {$existsSql} and venue_addresses.location is not null and ST_DWithin(venue_addresses.location, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, ?)) )");
    }

    public static function eventPostgisDistance(Expression $venue, Expression $exists, Grammar $grammar): self
    {
        $location = self::eventCoordinate($venue, $exists, $grammar, 'location')->sql;

        return new self("(ST_Distance({$location}, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography) / 1000.0) as distance_km");
    }

    public static function coordinateBounds(self $coordinate, ?string $driver): self
    {
        $cast = $driver === 'sqlite' ? 'real' : 'double precision';

        return new self("({$coordinate->sql}) between cast(? as {$cast}) and cast(? as {$cast})");
    }

    public static function eventHaversineDistance(self $latitude, self $longitude, ?string $driver): self
    {
        return new self(GeoDistance::haversineSql($latitude->sql, $longitude->sql, $driver).' as distance_km');
    }

    public static function eventHaversineWithin(self $latitude, self $longitude, ?string $driver): self
    {
        return new self(GeoDistance::haversineSql($latitude->sql, $longitude->sql, $driver).' <= ?');
    }

    private static function identifier(string $alias): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias) !== 1) {
            throw new InvalidArgumentException('Invalid spatial address alias.');
        }

        return $alias;
    }
}
