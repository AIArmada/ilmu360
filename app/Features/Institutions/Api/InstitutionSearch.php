<?php

declare(strict_types=1);

namespace App\Features\Institutions\Api;

use App\Shared\Discovery\PublicDiscoveryAdapter;

interface InstitutionSearch extends PublicDiscoveryAdapter
{
    /**
     * @return list<string>
     */
    public function resolvedPublicSearchIds(string $search): array;
}
