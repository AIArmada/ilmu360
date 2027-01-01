<?php

declare(strict_types=1);

use AIArmada\Events\Contracts\EventRefundEligibility;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceStatus;
use AIArmada\Events\Features\Attendance\Models\EventAttendanceLog;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use App\Features\Events\Models\Event;
use App\Features\Registration\Api\AttendanceCommands;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Features\Registration\Support\ParticipantIdentity;
use App\Models\User;

it('lets permissioned staff check in a participant and reports duplicates idempotently', function (): void {
    $staff = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'metadata' => ['registration' => ['check_in_enabled' => true]],
    ]);
    addTestMember($event, $staff, 'admin');

    $registration = Registration::factory()
        ->for($event)
        ->withPrimaryParticipant('Nadia Participant', 'nadia@example.test')
        ->create(['status' => 'confirmed']);
    $participant = $registration->participants()->firstOrFail();
    $commands = app(AttendanceCommands::class);

    $first = $commands->recordParticipantCheckIn((string) $event->getKey(), (string) $participant->getKey(), (string) $staff->getKey());
    $second = $commands->recordParticipantCheckIn((string) $event->getKey(), (string) $participant->getKey(), (string) $staff->getKey());

    $checkin = EventCheckin::query()->findOrFail($first['checkin_id']);

    expect($first['status'])->toBe('created')
        ->and($second)->toBe(['status' => 'duplicate', 'checkin_id' => $first['checkin_id']])
        ->and($checkin->attendance_type)->toBe(ParticipantAttendanceStatus::Attended->value)
        ->and($checkin->check_in_source)->toBe('staff_manual')
        ->and($checkin->verified_by_user_id)->toBe((string) $staff->getKey())
        ->and(EventAttendanceLog::query()
            ->where('event_attendance_id', $first['checkin_id'])
            ->where('performed_by_id', $staff->getKey())
            ->count())->toBe(1);
});

it('clears attendance evidence when an attended participant is marked absent', function (): void {
    $staff = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(7),
        'metadata' => ['registration' => ['check_in_enabled' => true, 'refunds_enabled' => true]],
    ]);
    addTestMember($event, $staff, 'admin');

    $registration = Registration::factory()
        ->for($event)
        ->withPrimaryParticipant('Corrected Participant', 'corrected@example.test')
        ->create(['status' => 'confirmed', 'total_amount' => 5000]);
    $participant = $registration->participants()->firstOrFail();
    $commands = app(AttendanceCommands::class);
    $eventId = (string) $event->getKey();
    $participantId = (string) $participant->getKey();
    $staffId = (string) $staff->getKey();

    $commands->recordParticipantCheckIn($eventId, $participantId, $staffId);
    $attendanceId = $commands->setParticipantAttendance($eventId, $participantId, ParticipantAttendanceStatus::DidNotAttend->value, $staffId);

    $attendance = EventCheckin::query()->findOrFail($attendanceId);

    expect($attendance->attendance_type)->toBe(ParticipantAttendanceStatus::DidNotAttend->value)
        ->and($attendance->checked_in_at)->toBeNull()
        ->and(data_get($attendance->metadata, 'attendance.original_checked_in_at'))->toBeString()
        ->and(app(EventRefundEligibility::class)->hasAttendanceEvidence((string) $registration->getKey()))->toBeFalse();
});

it('keeps occurrence check-in separate from event attendance', function (): void {
    $staff = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'metadata' => ['registration' => ['check_in_enabled' => true]],
    ]);
    addTestMember($event, $staff, 'admin');

    $registration = Registration::factory()
        ->for($event)
        ->withPrimaryParticipant('Farid Participant', 'farid@example.test')
        ->create(['status' => 'confirmed']);
    $participant = $registration->participants()->firstOrFail();
    $occurrenceId = (string) $event->primaryOccurrence()->value('id');

    $result = app(AttendanceCommands::class)->recordParticipantCheckIn(
        (string) $event->getKey(),
        (string) $participant->getKey(),
        (string) $staff->getKey(),
        $occurrenceId,
    );

    expect(EventCheckin::query()
        ->where('event_registration_participant_id', $participant->getKey())
        ->where('event_occurrence_id', $occurrenceId)
        ->whereNull('event_session_id')
        ->exists())->toBeTrue()
        ->and(EventCheckin::query()
            ->where('event_registration_participant_id', $participant->getKey())
            ->whereNull('event_occurrence_id')
            ->where('id', $result['checkin_id'])
            ->exists())->toBeFalse();
});

it('allows attendance correction and protects identity lookup values', function (): void {
    $staff = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'metadata' => ['registration' => ['check_in_enabled' => false, 'participant_identity' => 'ic']],
    ]);
    addTestMember($event, $staff, 'admin');

    $registration = Registration::factory()
        ->for($event)
        ->withPrimaryParticipant('Hana Identity', 'hana@example.test')
        ->create(['status' => 'confirmed']);
    $participant = $registration->participants()->firstOrFail();
    $protected = ParticipantIdentity::protect('ic', '900101-14-5678');

    expect(ParticipantIdentity::lookupHash('900101-14-5678'))->toBe(ParticipantIdentity::lookupHash('900101-14-5678'))
        ->and($protected)->not->toContain('900101145678');

    $commands = app(AttendanceCommands::class);
    $eventId = (string) $event->getKey();
    $participantId = (string) $participant->getKey();
    $staffId = (string) $staff->getKey();

    $commands->setParticipantAttendance($eventId, $participantId, ParticipantAttendanceStatus::DidNotAttend->value, $staffId);
    $commands->clearAttendance($eventId, $participantId, $staffId);

    $attendance = EventCheckin::query()
        ->where('event_registration_participant_id', $participant->getKey())
        ->latest('created_at')
        ->first();

    expect($attendance?->cancelled_at)->not->toBeNull()
        ->and(EventAttendanceLog::query()
            ->where('event_attendance_id', $attendance?->getKey())
            ->where('action', 'attendance_cleared')
            ->exists())->toBeTrue();
});

it('removes the legacy frontend participant workspace route', function (): void {
    $event = Event::factory()->create();

    expect(Route::has('dashboard.events.participants'))->toBeFalse();

    $this->actingAs(User::factory()->create())
        ->get('/dashboard/majlis/'.$event->getKey().'/peserta')
        ->assertNotFound();
});

it('does not attach an occurrence-specific pass to event-wide attendance', function (): void {
    $staff = User::factory()->create();
    $event = Event::factory()->create();
    addTestMember($event, $staff, 'admin');
    $registration = Registration::factory()->for($event)->withPrimaryParticipant('Scoped Participant', 'scoped@example.test')->create(['status' => 'confirmed']);
    $participant = $registration->participants()->firstOrFail();
    $occurrenceId = (string) $event->primaryOccurrence()->value('id');

    $pass = Pass::factory()->forHost($event)->create([
        'registration_type' => $registration->getMorphClass(),
        'registration_id' => $registration->getKey(),
        'occurrence_id' => $occurrenceId,
    ]);
    PassHolder::factory()->create([
        'pass_id' => $pass->getKey(),
        'holder_type' => $participant->getMorphClass(),
        'holder_id' => $participant->getKey(),
    ]);

    $commands = app(AttendanceCommands::class);
    $id = $commands->setParticipantAttendance((string) $event->getKey(), (string) $participant->getKey(), ParticipantAttendanceStatus::DidNotAttend->value, (string) $staff->getKey());

    expect(EventCheckin::query()->findOrFail($id)->pass_id)->toBeNull();

    $scopedId = $commands->setParticipantAttendance((string) $event->getKey(), (string) $participant->getKey(), ParticipantAttendanceStatus::DidNotAttend->value, (string) $staff->getKey(), $occurrenceId);

    expect(EventCheckin::query()->findOrFail($scopedId)->pass_id)->toBe($pass->getKey());
});

it('rejects staff check-in for an occurrence belonging to another event', function (): void {
    $staff = User::factory()->create();
    $event = Event::factory()->create();
    $other = Event::factory()->create();
    addTestMember($event, $staff, 'admin');
    $registration = Registration::factory()->for($event)->withPrimaryParticipant('Scoped Participant', 'scoped@example.test')->create(['status' => 'confirmed']);
    $participant = $registration->participants()->firstOrFail();

    expect(fn () => app(AttendanceCommands::class)->recordParticipantCheckIn(
        (string) $event->getKey(),
        (string) $participant->getKey(),
        (string) $staff->getKey(),
        (string) $other->primaryOccurrence()->value('id'),
    ))->toThrow(InvalidArgumentException::class)
        ->and(EventCheckin::query()->where('event_registration_participant_id', $participant->getKey())->exists())->toBeFalse();
});

it('does not record attendance corrections or logs when saving the attendance is vetoed', function (): void {
    $staff = User::factory()->create();
    $event = Event::factory()->create();
    addTestMember($event, $staff, 'admin');
    $registration = Registration::factory()->for($event)->withPrimaryParticipant('Participant', 'attendance-veto@example.test')->create(['status' => 'confirmed']);
    $participant = $registration->participants()->firstOrFail();
    $commands = app(AttendanceCommands::class);
    $eventId = (string) $event->getKey();
    $participantId = (string) $participant->getKey();
    $staffId = (string) $staff->getKey();
    $id = $commands->setParticipantAttendance($eventId, $participantId, ParticipantAttendanceStatus::Attended->value, $staffId);
    Illuminate\Support\Facades\Event::listen('eloquent.saving: '.EventCheckin::class, static fn (EventCheckin $checkin): ?bool => $checkin->getKey() === $id ? false : null);

    expect(fn () => $commands->setParticipantAttendance($eventId, $participantId, ParticipantAttendanceStatus::DidNotAttend->value, $staffId))
        ->toThrow(RuntimeException::class, 'Attendance persistence failed.')
        ->and(fn () => $commands->clearAttendance($eventId, $participantId, $staffId))
        ->toThrow(RuntimeException::class, 'Attendance persistence failed.')
        ->and(EventCheckin::query()->findOrFail($id)->attendance_type)->toBe(ParticipantAttendanceStatus::Attended->value)
        ->and(EventAttendanceLog::query()->where('event_attendance_id', $id)->count())->toBe(1);
});

it('guards malformed participant identifiers and scope checks', function (): void {
    $staff = User::factory()->create();
    $event = Event::factory()->create(['metadata' => ['registration' => ['check_in_enabled' => true]]]);
    addTestMember($event, $staff, 'admin');

    expect(fn () => app(AttendanceCommands::class)->recordParticipantCheckIn(
        (string) $event->getKey(),
        'invalid',
        (string) $staff->getKey(),
    ))->toThrow(Throwable::class);
});
