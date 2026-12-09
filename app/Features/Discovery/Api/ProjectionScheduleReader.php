<?php

declare(strict_types=1);

namespace App\Features\Discovery\Api;

use App\Features\Discovery\Api\Data\ProjectionSchedulePage;

interface ProjectionScheduleReader
{
    /**
     * @param  array<string, mixed>  $filters
     */
    public function supports(?string $query, array $filters, ?float $latitude, ?float $longitude): bool;

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(
        ?string $query,
        array $filters,
        int $page,
        int $perPage,
        string $sort,
        ?float $latitude,
        ?float $longitude,
        ?float $radiusKm,
    ): ProjectionSchedulePage;
}
