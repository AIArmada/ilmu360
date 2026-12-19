<?php

declare(strict_types=1);

namespace App\Features\Registration\Queries;

use App\Features\Registration\Api\AdmissionFacts;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Support\Str;

/**
 * Read-side admission facts from the package registration records.
 *
 * Resolution goes through the stable morph alias so the feature never imports
 * the root model class. The query keeps the model's owner scope, matching the
 * previous `$event->registrations()->exists()` behavior exactly.
 */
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
