<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use App\Features\Persons\Models\Person;
use RuntimeException;

final readonly class DeletePersonAction
{
    public function handle(Person $person): void
    {
        if (! $person->delete()) {
            throw new RuntimeException('Person deletion was vetoed.');
        }
    }
}
