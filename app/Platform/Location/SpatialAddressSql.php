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

    private static function identifier(string $alias): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias) !== 1) {
            throw new InvalidArgumentException('Invalid spatial address alias.');
        }

        return $alias;
    }
}
