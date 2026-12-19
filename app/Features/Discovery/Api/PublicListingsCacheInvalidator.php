<?php

declare(strict_types=1);

namespace App\Features\Discovery\Api;

interface PublicListingsCacheInvalidator
{
    public function bustHomepageStats(): void;

    public function bustMajlisListing(): void;
}
