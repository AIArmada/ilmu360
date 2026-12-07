<?php

declare(strict_types=1);

namespace App\Features\Registration\Actions;

use AIArmada\Events\Features\Attendance\Actions\RecordParticipantCheckInAction;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceData;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use App\Features\ShareTracking\Api\ParticipationAttribution;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class RecordEventParticipantCheckInAction
{
    public function __construct(
        private RecordParticipantCheckInAction $checkIns,
        private ParticipationAttribution $attribution,
    ) {}

    /** @return array{status: 'created'|'duplicate', checkin_id: string} */
    public function handle(
        string $eventId,
        string $participantId,
        string $staffId,
        ?string $occurrenceId = null,
        ?string $sessionId = null,
    ): array {
        foreach ([$eventId, $participantId, $staffId, $occurrenceId, $sessionId] as $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new InvalidArgumentException('Invalid attendance identifier.');
            }
        }

        $eventClass = MorphModelResolver::resolve('event');
        $userClass = MorphModelResolver::resolve('user');

        /** @var PackageEvent $event */
        $event = $eventClass::query()->findOrFail($eventId);

        /** @var Model & Authenticatable $staff */
        $staff = $userClass::query()->findOrFail($staffId);

        Gate::forUser($staff)->authorize('manageAttendance', $event);

        return $event->getConnection()->transaction(function () use ($eventId, $participantId, $staff, $occurrenceId, $sessionId): array {
            $result = $this->checkIns->handle(new ParticipantAttendanceData(
                eventId: $eventId,
                participantId: $participantId,
                actorId: (string) $staff->getKey(),
                actorType: $staff->getMorphClass(),
                occurrenceId: $occurrenceId,
                sessionId: $sessionId,
                source: 'staff_manual',
            ));

            if ($result->created) {
                $this->attribution->recordStaffCheckIn(
                    checkinId: $result->attendanceId,
                    eventId: $eventId,
                    staffId: (string) $staff->getKey(),
                    registrationId: $result->registrationId,
                );
            }

            return [
                'status' => $result->created ? 'created' : 'duplicate',
                'checkin_id' => $result->attendanceId,
            ];
        });
    }
}
