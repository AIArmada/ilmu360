<?php

declare(strict_types=1);

namespace App\Features\References\Actions\Projection;

use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\References\Api\ReferenceListingCacheVersion;
use App\Features\References\Api\ReferenceSearchCache;

final readonly class InvalidateReferenceContributorDiscoveryAction
{
    public function __construct(
        private ReferenceSearchCache $searchCache,
        private ReferenceListingCacheVersion $listingCache,
        private PublicListingsCacheInvalidator $publicListingsCache,
    ) {}

    public function handle(): void
    {
        $this->searchCache->bumpPublicSearchVersion();
        $this->listingCache->bump();
        $this->publicListingsCache->bustMajlisListing();
        $this->publicListingsCache->bustHomepageStats();
    }
}
