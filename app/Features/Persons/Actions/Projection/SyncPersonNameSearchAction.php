<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions\Projection;

use AIArmada\Persons\Features\Identity\Models\PersonName;
use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Persons\Actions\SyncPersonSearchProjectionAction;
use App\Features\Persons\Api\PersonListingCacheVersion;
use App\Features\Persons\Models\Person;

final readonly class SyncPersonNameSearchAction
{
    public function __construct(
        private SyncPersonSearchProjectionAction $projection,
        private PersonListingCacheVersion $listing,
        private PublicListingsCacheInvalidator $publicListings,
    ) {}

    public function handle(PersonName $name): void
    {
        $person = $name->person;

        $person = $person instanceof Person ? $person->fresh() : null;

        if ($person instanceof Person) {
            $this->projection->sync($person);
            $this->listing->bump();
            $this->publicListings->bustMajlisListing();
        }
    }
}
