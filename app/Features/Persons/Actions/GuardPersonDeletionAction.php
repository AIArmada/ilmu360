<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use AIArmada\References\Actions\GuardContributorDeletionAction;
use AIArmada\References\Exceptions\ContributorInUseException;
use App\Features\Persons\Models\Person;
use Illuminate\Validation\ValidationException;

final readonly class GuardPersonDeletionAction
{
    public function __construct(
        private GuardContributorDeletionAction $guard,
    ) {}

    public function handle(Person $person): void
    {
        try {
            $this->guard->handle($person);
        } catch (ContributorInUseException) {
            throw ValidationException::withMessages([
                'person' => __('This person is linked as a reference contributor and cannot be deleted.'),
            ]);
        }
    }
}
