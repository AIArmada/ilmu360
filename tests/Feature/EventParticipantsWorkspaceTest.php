<?php

use AIArmada\Events\Contracts\EventRefundEligibility;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceStatus;
use AIArmada\Events\Features\Attendance\Models\EventAttendanceLog;
use AIArmada\Membership\Actions\RemoveMemberAction;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use App\Features\Events\Models\Event;
use App\Features\Registration\Api\AttendanceCommands;
use App\Features\Registration\EntryPoints\Livewire\Pages\Dashboard\Events\Participants;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Features\Registration\Support\ParticipantIdentity;
use App\Models\User;
use Livewire\Livewire;

it('honours the event setting when live self check-in is disabled', function () {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'metadata' => ['registration' => ['check_in_enabled' => false]],
        'starts_at' => now('Asia/Kuala_Lumpur')->addHour()->utc(),
    ]);
    $event->accessPolicy()->delete();

    Livewire::actingAs($user)
        ->test('pages.events.show', ['event' => $event])
        ->call('checkIn')
        ->assertSet('isCheckedIn', false);

    expect(EventCheckin::query()->where('event_id', $event->getKey())->where('attendee_id', $user->getKey())->exists())->toBeFalse();
});

it('lets a permissioned staff member check in a participant at event scope', function () {
    $staff = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'metadata' => [
            'registration' => [
                'check_in_enabled' => true,
            ],
        ],
    ]);
    addTestMember($event, $staff, 'viewer');

    $registration = Registration::factory()
        ->for($event)
        ->withPrimaryParticipant('Nadia Participant', 'nadia@example.test')
        ->create(['status' => 'confirmed']);
    $participant = $registration->participants()->firstOrFail();

    Livewire::actingAs($staff)
        ->test(Participants::class, ['event' => $event])
        ->call('checkInParticipant', (string) $participant->getKey())
        ->assertDispatched('app-toast');

    $checkin = EventCheckin::query()
        ->where('event_registration_participant_id', $participant->getKey())
        ->whereNull('event_occurrence_id')
        ->first();

    expect($checkin)->not->toBeNull()
        ->and($checkin?->attendance_type)->toBe(ParticipantAttendanceStatus::Attended->value)
        ->and($checkin?->check_in_source)->toBe('staff_manual')
        ->and($checkin?->verified_by_user_id)->toBe((string) $staff->getKey())
        ->and(EventAttendanceLog::query()
            ->where('event_attendance_id', $checkin?->getKey())
            ->where('performed_by_id', $staff->getKey())
            ->exists())->toBeTrue();
});

it('reports a repeated event-scope check-in as a duplicate', function () {
    $staff = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'metadata' => ['registration' => ['check_in_enabled' => true]],
    ]);
    addTestMember($event, $staff, 'viewer');

    $registration = Registration::factory()
        ->for($event)
        ->withPrimaryParticipant('Repeat Participant', 'repeat@example.test')
        ->create(['status' => 'confirmed']);
    $participant = $registration->participants()->firstOrFail();

    $component = Livewire::actingAs($staff)->test(Participants::class, ['event' => $event]);
    $component->call('checkInParticipant', (string) $participant->getKey());
    $component->call('checkInParticipant', (string) $participant->getKey());

    $checkin = EventCheckin::query()
        ->where('event_registration_participant_id', $participant->getKey())
        ->whereNull('event_occurrence_id')
        ->whereNull('event_session_id')
        ->firstOrFail();

    expect(EventAttendanceLog::query()->where('event_attendance_id', $checkin->getKey())->count())->toBe(1);
});

it('clears attendance evidence when an attended participant is marked absent', function () {
    $staff = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(7),
        'metadata' => [
            'registration' => [
                'check_in_enabled' => true,
                'refunds_enabled' => true,
            ],
        ],
    ]);
    addTestMember($event, $staff, 'viewer');

    $registration = Registration::factory()
        ->for($event)
        ->withPrimaryParticipant('Corrected Participant', 'corrected@example.test')
        ->create([
            'status' => 'confirmed',
            'total_amount' => 5000,
        ]);
    $participant = $registration->participants()->firstOrFail();

    $component = Livewire::actingAs($staff)->test(Participants::class, ['event' => $event]);
    $component->call('checkInParticipant', (string) $participant->getKey());
    $component->call('markParticipantAttendance', (string) $participant->getKey(), ParticipantAttendanceStatus::DidNotAttend->value);

    $attendance = EventCheckin::query()
        ->where('event_registration_participant_id', $participant->getKey())
        ->whereNull('cancelled_at')
        ->firstOrFail();

    expect($attendance->attendance_type)->toBe(ParticipantAttendanceStatus::DidNotAttend->value)
        ->and($attendance->checked_in_at)->toBeNull()
        ->and(data_get($attendance->metadata, 'attendance.original_checked_in_at'))->toBeString()
        ->and(app(EventRefundEligibility::class)->hasAttendanceEvidence((string) $registration->getKey()))->toBeFalse();
});

it('keeps occurrence check-in separate from event attendance', function () {
    $staff = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'metadata' => ['registration' => ['check_in_enabled' => true]],
    ]);
    addTestMember($event, $staff, 'viewer');

    $registration = Registration::factory()
        ->for($event)
        ->withPrimaryParticipant('Farid Participant', 'farid@example.test')
        ->create(['status' => 'confirmed']);
    $participant = $registration->participants()->firstOrFail();
    $occurrenceId = (string) $event->primaryOccurrence()->value('id');

    Livewire::actingAs($staff)
        ->test(Participants::class, ['event' => $event])
        ->set('scope', 'occurrence')
        ->set('occurrenceId', $occurrenceId)
        ->call('checkInParticipant', (string) $participant->getKey());

    expect(EventCheckin::query()
        ->where('event_registration_participant_id', $participant->getKey())
        ->where('event_occurrence_id', $occurrenceId)
        ->whereNull('event_session_id')
        ->exists())->toBeTrue()
        ->and(EventCheckin::query()
            ->where('event_registration_participant_id', $participant->getKey())
            ->whereNull('event_occurrence_id')
            ->exists())->toBeFalse();
});

it('allows later attendance correction and protects identity lookup', function () {
    $staff = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'metadata' => [
            'registration' => [
                'check_in_enabled' => false,
                'participant_identity' => 'ic',
            ],
        ],
    ]);
    addTestMember($event, $staff, 'viewer');

    $registration = Registration::factory()
        ->for($event)
        ->withPrimaryParticipant('Hana Identity', 'hana@example.test')
        ->create(['status' => 'confirmed']);
    $participant = $registration->participants()->firstOrFail();
    $participant->forceFill([
        'metadata' => [
            'event_checkout' => [
                'identity_document' => ParticipantIdentity::protect('ic', '900101-14-5678'),
            ],
        ],
    ])->save();

    $unrelated = Registration::factory()->for($event)
        ->withPrimaryParticipant('Unrelated Metadata', 'unrelated@example.test')
        ->create(['status' => 'confirmed']);
    $unrelated->participants()->firstOrFail()->forceFill([
        'metadata' => ['other' => ['lookup_hash' => ParticipantIdentity::lookupHash('900101145678')]],
    ])->save();

    $component = Livewire::actingAs($staff)
        ->test(Participants::class, ['event' => $event])
        ->set('search', '900101145678')
        ->assertSee('Hana Identity')
        ->assertDontSee('Unrelated Metadata')
        ->call('markParticipantAttendance', (string) $participant->getKey(), ParticipantAttendanceStatus::DidNotAttend->value)
        ->call('markParticipantAttendance', (string) $participant->getKey(), ParticipantAttendanceStatus::NotRecorded->value);

    $component->assertSee('Hana Identity');

    $attendance = EventCheckin::query()
        ->where('event_registration_participant_id', $participant->getKey())
        ->latest('created_at')
        ->first();

    expect($attendance)->not->toBeNull()
        ->and($attendance?->cancelled_at)->not->toBeNull()
        ->and(EventAttendanceLog::query()
            ->where('event_attendance_id', $attendance?->getKey())
            ->where('action', 'attendance_cleared')
            ->exists())->toBeTrue();
});

it('does not allow an unrelated user to open the participant workspace', function () {
    $user = User::factory()->create();
    $event = Event::factory()->create();

    $this->actingAs($user)
        ->get(route('dashboard.events.participants', $event))
        ->assertForbidden();
});

it('returns the same staff check-in identity for repeated event-level writes', function (): void {
    $staff = User::factory()->create();
    $event = Event::factory()->create();
    addTestMember($event, $staff, 'viewer');
    $registration = Registration::factory()->for($event)->withPrimaryParticipant('Repeat Staff', 'repeat-staff@example.test')->create(['status' => 'confirmed']);
    $participant = $registration->participants()->firstOrFail();
    $commands = app(AttendanceCommands::class);

    $first = $commands->recordParticipantCheckIn((string) $event->getKey(), (string) $participant->getKey(), (string) $staff->getKey());
    $second = $commands->recordParticipantCheckIn((string) $event->getKey(), (string) $participant->getKey(), (string) $staff->getKey());

    expect($first['status'])->toBe('created')
        ->and($second)->toBe(['status' => 'duplicate', 'checkin_id' => $first['checkin_id']])
        ->and(EventAttendanceLog::query()->where('event_attendance_id', $first['checkin_id'])->count())->toBe(1);
});

it('does not attach an occurrence-specific pass to event-wide attendance', function (): void {
    $staff = User::factory()->create();
    $event = Event::factory()->create();
    addTestMember($event, $staff, 'viewer');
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
    addTestMember($event, $staff, 'viewer');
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
    addTestMember($event, $staff, 'viewer');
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

it('guards malformed scope and participant UUIDs and bounds attendance selections', function (): void {
    $staff = User::factory()->create();
    $event = Event::factory()->create(['metadata' => ['registration' => ['check_in_enabled' => true]]]);
    addTestMember($event, $staff, 'viewer');

    Livewire::actingAs($staff)
        ->withQueryParams(['scope' => 'occurrence', 'occurrence' => 'invalid'])
        ->test(Participants::class, ['event' => $event])
        ->assertStatus(200);

    Livewire::actingAs($staff)
        ->withQueryParams(['scope' => 'session', 'session' => 'invalid'])
        ->test(Participants::class, ['event' => $event])
        ->assertStatus(200);

    Livewire::actingAs($staff)
        ->test(Participants::class, ['event' => $event])
        ->call('checkInParticipant', 'invalid')
        ->assertStatus(404);

    Livewire::actingAs($staff)
        ->test(Participants::class, ['event' => $event])
        ->set('scope', 'event')
        ->set('selectedParticipantIds', array_fill(0, 101, (string) str()->uuid()))
        ->call('markSelectedAttendance', ParticipantAttendanceStatus::Attended->value)
        ->assertHasErrors('selectedParticipantIds');
});

it('reauthorizes participant workspace reads after membership is revoked', function (): void {
    $staff = User::factory()->create();
    $event = Event::factory()->create();
    addTestMember($event, $staff, 'viewer');
    Registration::factory()->for($event)->withPrimaryParticipant('Revoked Access Participant', 'revoked-access@example.test')->create(['status' => 'confirmed']);

    $component = Livewire::actingAs($staff)->test(Participants::class, ['event' => $event])->assertSee('Revoked Access Participant');

    withGlobalOwnerContext(fn () => app(RemoveMemberAction::class)->handle($event, $staff));

    $component->set('search', 'Revoked Access')->assertStatus(403);
});
