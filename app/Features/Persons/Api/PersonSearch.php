<?php

declare(strict_types=1);

namespace App\Features\Persons\Api;

use App\Shared\Discovery\PublicDiscoveryAdapter;

interface PersonSearch extends PublicDiscoveryAdapter
{
    /** @return list<string> */
    public function resolvedPublicSearchIds(string $search): array;
}
