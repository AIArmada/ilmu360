<?php

declare(strict_types=1);

namespace App\Features\Discovery\Api;

interface SearchFilterLabels
{
    /** @param list<array<string, mixed>> $filters */
    public function prime(array $filters): void;

    public function label(string $filterKey, string $id): ?string;
}
