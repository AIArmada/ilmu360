<?php

declare(strict_types=1);

namespace App\Features\Events\Observers;

use AIArmada\Events\Features\Venues\Models\EventLocation;
use App\Features\Discovery\Api\PublicListingsCacheInvalidator;

final readonly class EventLocationObserver
{
    public function __construct(private PublicListingsCacheInvalidator $listings) {}

    public function saved(): void
    {
        $this->listings->bustMajlisListing();
    }

    public function deleted(): void
    {
        $this->listings->bustMajlisListing();
    }
}
