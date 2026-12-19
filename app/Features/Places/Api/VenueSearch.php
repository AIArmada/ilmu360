<?php

declare(strict_types=1);

namespace App\Features\Places\Api;

use App\Shared\Discovery\PublicDiscoveryAdapter;

interface VenueSearch extends PublicDiscoveryAdapter
{
    /**
     * @return list<string>
     */
    public function resolvedPublicSearchIds(string $search): array;
}
