<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use App\Features\Persons\Models\Person;
use App\Features\References\Api\ReferenceListingCacheVersion;
use App\Features\References\Api\ReferenceSearchCache;

final readonly class InvalidateAuthoredReferenceDiscoveryAction
{
    public function __construct(
        private ReferenceSearchCache $referenceSearchCache,
        private ReferenceListingCacheVersion $referenceListingCacheVersion,
    ) {}

    public function handle(Person $person): void
    {
        if ($person->wasChanged(['name', 'middle_name', 'family_name', 'slug', 'status'])) {
            $this->referenceSearchCache->bumpPublicSearchVersion();
            $this->referenceListingCacheVersion->bump();
        }
    }
}
