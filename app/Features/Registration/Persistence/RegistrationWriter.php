<?php

declare(strict_types=1);

namespace App\Features\Registration\Persistence;

use App\Features\Registration\Models\Registration;

final readonly class RegistrationWriter
{
    public function delete(Registration $registration): ?bool
    {
        return $registration->delete();
    }
}
