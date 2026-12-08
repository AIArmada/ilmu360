<?php

declare(strict_types=1);

namespace App\Features\Persons\Observers;

use AIArmada\Persons\Features\Identity\Models\PersonName;
use App\Features\Persons\Actions\Projection\SyncPersonNameSearchAction;

final readonly class PersonNameObserver
{
    public function __construct(private SyncPersonNameSearchAction $effects) {}

    public function saved(PersonName $name): void
    {
        if ($name->wasRecentlyCreated || $name->wasChanged()) {
            $this->effects->handle($name);
        }
    }

    public function deleted(PersonName $name): void
    {
        $this->effects->handle($name);
    }
}
