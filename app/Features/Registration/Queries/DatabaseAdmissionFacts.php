<?php

declare(strict_types=1);

namespace App\Features\Registration\Queries;

use App\Features\Registration\Api\AdmissionFacts;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Support\Str;

final readonly class DatabaseAdmissionFacts implements AdmissionFacts
{
    public function hasRegistrations(string $eventId): bool
    {
        $registration = MorphModelResolver::resolve('registration');

        return Str::isUuid($eventId) && $registration::query()
            ->where('event_id', $eventId)
            ->exists();
    }
}
