<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions\Projection;

use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Institutions\Api\InstitutionListingCacheVersion;
use App\Features\Institutions\Api\InstitutionSearchCache;

final readonly class InvalidateInstitutionNameDiscoveryAction
{
    public function __construct(
        private InstitutionSearchCache $searchCache,
        private InstitutionListingCacheVersion $listingCache,
        private PublicListingsCacheInvalidator $publicListingsCache,
    ) {}

    public function handle(): void
    {
        $this->searchCache->bumpPublicSearchVersion();
        $this->listingCache->bump();
        $this->publicListingsCache->bustMajlisListing();
    }
}
