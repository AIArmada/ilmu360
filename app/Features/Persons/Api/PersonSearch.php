<?php

declare(strict_types=1);

namespace App\Features\Persons\Api;

use App\Features\Persons\Models\Person;
use App\Shared\Discovery\PublicDiscoveryAdapter;

/** @extends PublicDiscoveryAdapter<Person> */
interface PersonSearch extends PublicDiscoveryAdapter
{
    /** @return list<string> */
    public function resolvedPublicSearchIds(string $search): array;
}
