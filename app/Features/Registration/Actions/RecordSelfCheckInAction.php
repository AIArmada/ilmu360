<?php

declare(strict_types=1);

namespace App\Features\Registration\Actions;

use AIArmada\Events\Contracts\EventCheckInService;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use App\Features\Registration\Api\AttendanceCommands;
use App\Features\Registration\Api\AttendanceState;
use App\Features\Registration\Api\CheckInNotifier;
use App\Features\Registration\Models\Registration;
use App\Features\ShareTracking\Api\ParticipationAttribution;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Implements the application's attendance command boundary.
 *
 * Self check-in is implemented here. The vendor EventCheckInService remains
 * the canonical external attendance writer (event_attendances and
 * event_attendance_logs); this action is the app-side aggregate entry point
 * that resolves caller identities through morph aliases, keeps the check-in
 * and share-attribution write in one transaction, and notifies only when this
 * call created the attendance row. Staff-assisted check-in and attendance
 * corrections delegate to their owning staff actions.
 */
final readonly class RecordSelfCheckInAction implements AttendanceCommands
{
    use AsAction;

    public function __construct(
        private EventCheckInService $checkIns,
        private AttendanceState $attendanceState,
        private ParticipationAttribution $attribution,
        private CheckInNotifier $notifier,
        private RecordEventParticipantCheckInAction $participantCheckIns,
        private UpdateEventParticipantAttendanceAction $staffAttendance,
    ) {}

    /**
     * @return array{status: 'created'|'duplicate', checkin_id: string}
     */
    public function recordSelfCheckIn(
        string $eventId,
        string $userId,
        ?string $registrationId,
        string $method,
        ?object $request = null,
    ): array {
        if (! Str::isUuid($eventId) || ! Str::isUuid($userId)) {
            throw ValidationException::withMessages(['check_in' => __('The selected event or account is invalid.')]);
        }

        $eventClass = MorphModelResolver::resolve('event');
        $userClass = MorphModelResolver::resolve('user');
        $checkinClass = MorphModelResolver::resolve('checkin');

        /** @var PackageEvent $event */
        $event = $eventClass::query()->findOrFail($eventId);

        $user = $userClass::query()->findOrFail($userId);

        /** @var array{status: 'created'|'duplicate', checkin_id: string} $resultData */
        $resultData = DB::transaction(function () use ($event, $user, $registrationId, $method, $request, $checkinClass): array {
            $state = $this->attendanceState->forUser((string) $event->getKey(), (string) $user->getKey());

            if (! $state['available']) {
                throw ValidationException::withMessages(['check_in' => $state['reason'] ?? __('Check-in is not available.')]);
            }

            if (($state['registration_id'] !== null && $registrationId === null)
                || $method !== ($registrationId === null ? 'self_reported' : 'registered_self_checkin')) {
                throw ValidationException::withMessages(['check_in' => __('The selected check-in method is invalid.')]);
            }

            if ($registrationId !== null && (! Str::isUuid($registrationId) || ! Registration::query()
                ->whereKey($registrationId)
                ->where('event_id', $event->getKey())
                ->where('registrant_type', $user->getMorphClass())
                ->where('registrant_id', $user->getKey())
                ->whereIn('status', config('events.lifecycle.registration.check_in_allowed_statuses', ['confirmed']))
                ->lockForUpdate()
                ->first(['id']))) {
                throw ValidationException::withMessages(['registration_id' => __('The selected registration is invalid.')]);
            }

            $result = $this->checkIns->checkInWithResult([
                'event_id' => $event->getKey(),
                'event_registration_id' => $registrationId,
                'event_occurrence_id' => $event->primaryOccurrence?->getKey(),
                'attendee_type' => $user->getMorphClass(),
                'attendee_id' => $user->getKey(),
                'attendance_type' => 'check_in',
                'check_in_source' => $method,
            ]);

            $checkin = $checkinClass::query()->findOrFail($result->attendance->id);

            /** @var array{status: 'created'|'duplicate', checkin_id: string} $data */
            $data = [
                'status' => $result->created ? 'created' : 'duplicate',
                'checkin_id' => (string) $checkin->getKey(),
            ];

            if ($data['status'] !== 'created') {
                return $data;
            }

            $linkedRegistrationId = $checkin->getAttribute('event_registration_id');

            if (is_string($linkedRegistrationId) && $linkedRegistrationId !== '') {
                $this->attribution->recordInheritedCheckIn(
                    checkinId: (string) $checkin->getKey(),
                    eventId: (string) $event->getKey(),
                    actorId: (string) $user->getKey(),
                    registrationId: $linkedRegistrationId,
                );
            } else {
                $this->attribution->recordCheckIn(
                    checkinId: (string) $checkin->getKey(),
                    eventId: (string) $event->getKey(),
                    actorId: (string) $user->getKey(),
                    request: $request,
                );
            }

            return $data;
        });

        if ($resultData['status'] === 'created') {
            DB::afterCommit(fn () => $this->notifier->notifyConfirmed($resultData['checkin_id']));
        }

        return $resultData;
    }

    /**
     * @return array{status: 'created'|'duplicate', checkin_id: string}
     */
    public function recordParticipantCheckIn(
        string $eventId,
        string $participantId,
        string $staffId,
        ?string $occurrenceId = null,
        ?string $sessionId = null,
    ): array {
        return $this->participantCheckIns->handle(
            eventId: $eventId,
            participantId: $participantId,
            staffId: $staffId,
            occurrenceId: $occurrenceId,
            sessionId: $sessionId,
        );
    }

    public function setParticipantAttendance(
        string $eventId,
        string $participantId,
        string $status,
        string $actorId,
        ?string $occurrenceId = null,
        ?string $sessionId = null,
        ?string $note = null,
        string $source = 'manual_attendance',
    ): string {
        return $this->staffAttendance->handle(
            eventId: $eventId,
            participantId: $participantId,
            status: $status,
            actorId: $actorId,
            occurrenceId: $occurrenceId,
            sessionId: $sessionId,
            note: $note,
            source: $source,
        );
    }

    public function clearAttendance(
        string $eventId,
        string $participantId,
        string $actorId,
        ?string $occurrenceId = null,
        ?string $sessionId = null,
        ?string $note = null,
        string $source = 'manual_attendance',
    ): void {
        $this->staffAttendance->clear(
            eventId: $eventId,
            participantId: $participantId,
            actorId: $actorId,
            occurrenceId: $occurrenceId,
            sessionId: $sessionId,
            note: $note,
            source: $source,
        );
    }
}
