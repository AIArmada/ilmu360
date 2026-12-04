<?php

declare(strict_types=1);

namespace App\Features\Registration\Support;

use AIArmada\Events\Features\Registrations\Models\EventRegistrationParticipant;
use AIArmada\Events\Platform\ModelResolver;

final class ParticipantAttendancePass
{
    public static function resolve(EventRegistrationParticipant $participant, ?string $occurrenceId, ?string $sessionId): ?string
    {
        $query = $participant->passes();
        $registrationClass = ModelResolver::registrationClass();
        $occurrenceClass = ModelResolver::occurrenceClass();
        $sessionClass = ModelResolver::sessionClass();
        $occurrenceType = (new $occurrenceClass)->getMorphClass();
        $sessionType = (new $sessionClass)->getMorphClass();

        $query->where('registration_type', (new $registrationClass)->getMorphClass())
            ->where('registration_id', $participant->event_registration_id);

        foreach ([
            ['occurrence_id', $occurrenceType, $occurrenceId],
            ['session_id', $sessionType, $sessionId],
        ] as [$column, $type, $id]) {
            $query->where(function ($scope) use ($column, $type, $id): void {
                $scope->where(function ($unscoped) use ($column, $type, $id): void {
                    $unscoped->whereNull($column)
                        ->where(function ($ticketable) use ($type, $id): void {
                            $ticketable->where('ticketable_type', '<>', $type);

                            if ($id !== null) {
                                $ticketable->orWhere('ticketable_id', $id);
                            }
                        });
                });

                if ($id !== null) {
                    $scope->orWhere($column, $id);
                }
            });
        }

        $pass = $query
            ->orderByRaw('CASE WHEN session_id IS NOT NULL OR ticketable_type = ? THEN 0 WHEN occurrence_id IS NOT NULL OR ticketable_type = ? THEN 1 ELSE 2 END', [$sessionType, $occurrenceType])
            ->orderBy($query->getRelated()->getQualifiedKeyName())
            ->first();

        return $pass?->getKey() !== null ? (string) $pass->getKey() : null;
    }
}
