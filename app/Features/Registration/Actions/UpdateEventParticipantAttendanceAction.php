<?php

declare(strict_types=1);

namespace App\Features\Registration\Actions;

use AIArmada\Events\Features\Attendance\Actions\UpdateParticipantAttendanceAction;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceData;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceStatus;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use App\Features\ShareTracking\Api\ParticipationAttribution;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class UpdateEventParticipantAttendanceAction
{
    public function __construct(
        private UpdateParticipantAttendanceAction $attendance,
        private ParticipationAttribution $attribution,
    ) {}

    public function handle(
        string $eventId,
        string $participantId,
        string $status,
        string $actorId,
        ?string $occurrenceId = null,
        ?string $sessionId = null,
        ?string $note = null,
        string $source = 'manual_attendance',
    ): string {
        [$event, $data] = $this->authorize($eventId, $participantId, $actorId, $occurrenceId, $sessionId, $note, $source);
        $decision = ParticipantAttendanceStatus::tryFrom($status);

        if ($decision === null) {
            throw new InvalidArgumentException('The selected attendance status is invalid.');
        }

        return $event->getConnection()->transaction(function () use ($data, $decision): string {
            $result = $this->attendance->handle($data, $decision);

            if ($result->reversesCheckIn()) {
                $this->attribution->reverseCheckIn(
                    checkinId: $result->attendanceId,
                    reason: 'attendance_corrected',
                    actorId: $data->actorId,
                );
            }

            return $result->attendanceId;
        });
    }

    public function clear(
        string $eventId,
        string $participantId,
        string $actorId,
        ?string $occurrenceId = null,
        ?string $sessionId = null,
        ?string $note = null,
        string $source = 'manual_attendance',
    ): void {
        [$event, $data] = $this->authorize($eventId, $participantId, $actorId, $occurrenceId, $sessionId, $note, $source);

        $event->getConnection()->transaction(function () use ($data): void {
            $result = $this->attendance->clear($data);

            if ($result instanceof \AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceMutation && $result->reversesCheckIn()) {
                $this->attribution->reverseCheckIn(
                    checkinId: $result->attendanceId,
                    reason: 'attendance_cleared',
                    actorId: $data->actorId,
                );
            }
        });
    }

    /** @return array{PackageEvent, ParticipantAttendanceData} */
    private function authorize(
        string $eventId,
        string $participantId,
        string $actorId,
        ?string $occurrenceId,
        ?string $sessionId,
        ?string $note,
        string $source,
    ): array {
        foreach ([$eventId, $participantId, $actorId] as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Invalid attendance identifier.');
            }
        }

        $eventClass = MorphModelResolver::resolve('event');
        $userClass = MorphModelResolver::resolve('user');

        /** @var PackageEvent $event */
        $event = $eventClass::query()->findOrFail($eventId);

        /** @var Model&Authenticatable $actor */
        $actor = $userClass::query()->findOrFail($actorId);

        Gate::forUser($actor)->authorize('manageAttendance', $event);

        return [$event, new ParticipantAttendanceData(
            eventId: $eventId,
            participantId: $participantId,
            actorId: $actorId,
            actorType: $actor->getMorphClass(),
            occurrenceId: $occurrenceId,
            sessionId: $sessionId,
            note: $note,
            source: $source,
        )];
    }
}
