<?php

declare(strict_types=1);

namespace App\Features\Persons\Observers;

use App\Features\Persons\Actions\GuardPersonDeletionAction;
use App\Features\Persons\Actions\PreparePersonSaveAction;
use App\Features\Persons\Models\Person;
use App\Features\References\Api\ReferenceListingCacheVersion;
use App\Features\References\Api\ReferenceSearchCache;

final readonly class PersonLifecycleObserver
{
    public function __construct(
        private GuardPersonDeletionAction $guardDeletion,
        private PreparePersonSaveAction $prepareSave,
        private ReferenceSearchCache $referenceSearchCache,
        private ReferenceListingCacheVersion $referenceListingCacheVersion,
    ) {}

    public function deleting(Person $person): void
    {
        $this->guardDeletion->handle($person);
    }

    public function saving(Person $person): void
    {
        $this->prepareSave->handle($person);
    }

    public function updated(Person $person): void
    {
        if ($person->wasChanged(['name', 'middle_name', 'family_name', 'slug', 'status'])) {
            $this->referenceSearchCache->bumpPublicSearchVersion();
            $this->referenceListingCacheVersion->bump();
        }
    }
}
