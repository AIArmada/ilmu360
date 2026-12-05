<?php

declare(strict_types=1);

namespace App\Features\Registration\Persistence;

use AIArmada\Events\Features\Registrations\Actions\DeleteRegistrationDependents;
use App\Features\Registration\Models\Registration;

final readonly class RegistrationWriter
{
    public function __construct(private DeleteRegistrationDependents $deletion) {}

    public function delete(Registration $registration): ?bool
    {
        return $this->deletion->deleteRegistration($registration);
    }
}
