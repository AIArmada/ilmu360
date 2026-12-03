<?php

use App\Features\Events\Models\Event;
use App\Features\Registration\Api\AttendanceCommands;
use App\Features\Registration\Api\AttendanceState;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

it('allows logged in users to self check in for open events within check-in window', function () {
    $user = User::factory()->create();
    $startsAt = now('Asia/Kuala_Lumpur')->addHour()->utc();

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => $startsAt,
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);

    $event->accessPolicy()->delete();

    Livewire::actingAs($user)
        ->test('pages.events.show', ['event' => $event])
        ->call('checkIn')
        ->assertSet('isCheckedIn', true);

    expect(EventCheckin::query()
        ->where('event_id', $event->id)
        ->where('attendee_id', $user->id)
        ->where('check_in_source', 'self_reported')
        ->count())->toBe(1);
});

it('offers check-in for open events without registration', function (): void {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addHour(),
    ]);

    $event->accessPolicy()->delete();

    Livewire::test('pages.events.show', ['event' => $event])
        ->assertSee('Check-in');
});

it('hides check-in when the event disables it', function (): void {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addHour(),
        'metadata' => [
            'registration' => [
                'check_in_enabled' => false,
            ],
        ],
    ]);

    $event->accessPolicy()->delete();

    Livewire::test('pages.events.show', ['event' => $event])
        ->assertDontSee('Check-in');
});

it('requires registration before check-in when event requires registration', function () {
    $user = User::factory()->create();
    $startsAt = now('Asia/Kuala_Lumpur')->addHour()->utc();

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => $startsAt,
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);

    $event->accessPolicy()->updateOrCreate([], [
        'registration_required' => true,
        'opens_at' => now()->subDay(),
        'closes_at' => now()->addDay(),
    ]);

    Livewire::actingAs($user)
        ->test('pages.events.show', ['event' => $event])
        ->call('checkIn')
        ->assertSet('isCheckedIn', false);

    expect(EventCheckin::query()->where('event_id', $event->id)->where('attendee_id', $user->id)->exists())->toBeFalse();
});

it('allows check-in for registered users when event requires registration', function () {
    $user = User::factory()->create();
    $startsAt = now('Asia/Kuala_Lumpur')->addHour()->utc();

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => $startsAt,
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);

    $event->accessPolicy()->updateOrCreate([], [
        'registration_required' => true,
        'opens_at' => now()->subDay(),
        'closes_at' => now()->addDay(),
    ]);

    $registration = Registration::factory()
        ->forRegistrant($user)
        ->create([
            'event_id' => $event->id,
            'status' => 'confirmed',
        ]);

    Livewire::actingAs($user)
        ->test('pages.events.show', ['event' => $event])
        ->call('checkIn')
        ->assertSet('isCheckedIn', true);

    $checkin = EventCheckin::query()
        ->where('event_id', $event->id)
        ->where('attendee_id', $user->id)
        ->latest('checked_in_at')
        ->first();

    expect($checkin)->not->toBeNull()
        ->and($checkin?->check_in_source)->toBe('registered_self_checkin')
        ->and($checkin?->event_registration_id)->toBe($registration->id);
});

it('redirects guests to login when trying to check in', function () {
    $startsAt = now('Asia/Kuala_Lumpur')->addHour()->utc();

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => $startsAt,
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);

    Livewire::test('pages.events.show', ['event' => $event])
        ->call('checkIn')
        ->assertRedirect(route('login', ['redirect' => route('events.show', $event, absolute: false)]));
});

it('prevents duplicate check-ins for the same event and user', function () {
    $user = User::factory()->create();
    $startsAt = now('Asia/Kuala_Lumpur')->addHour()->utc();

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => $startsAt,
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);

    $event->accessPolicy()->delete();

    Livewire::actingAs($user)
        ->test('pages.events.show', ['event' => $event])
        ->call('checkIn')
        ->call('checkIn')
        ->assertSet('isCheckedIn', true);

    expect(EventCheckin::query()
        ->where('event_id', $event->id)
        ->where('attendee_id', $user->id)
        ->count())->toBe(1);
});

it('does not offer registered check-in using an ineligible registration', function (): void {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addHour(),
    ]);
    $event->accessPolicy()->updateOrCreate([], ['registration_required' => true]);
    $registration = Registration::factory()->forRegistrant($user)->create([
        'event_id' => $event->getKey(),
        'status' => 'pending',
    ]);

    expect(app(AttendanceState::class)->forUser((string) $event->getKey(), (string) $user->getKey())['available'])->toBeFalse()
        ->and(fn () => app(AttendanceCommands::class)->recordSelfCheckIn(
            (string) $event->getKey(),
            (string) $user->getKey(),
            (string) $registration->getKey(),
            'registered_self_checkin',
        ))->toThrow(ValidationException::class);
});

it('enforces self check-in availability and source at the command boundary', function (): void {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addHour(),
        'metadata' => ['registration' => ['check_in_enabled' => false]],
    ]);
    $event->accessPolicy()->delete();
    $commands = app(AttendanceCommands::class);
    $eventId = (string) $event->getKey();
    $userId = (string) $user->getKey();

    expect(fn () => $commands->recordSelfCheckIn($eventId, $userId, null, 'self_reported'))->toThrow(ValidationException::class);

    $event->forceFill(['metadata' => ['registration' => ['check_in_enabled' => true]]])->save();

    expect(fn () => $commands->recordSelfCheckIn($eventId, $userId, null, 'staff_manual'))->toThrow(ValidationException::class);

    $event->accessPolicy()->create(['registration_required' => true]);

    expect(fn () => $commands->recordSelfCheckIn($eventId, $userId, null, 'self_reported'))->toThrow(ValidationException::class)
        ->and(EventCheckin::query()->where('event_id', $eventId)->exists())->toBeFalse();
});

it('does not notify a self check-in that is rolled back by the enclosing transaction', function (): void {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addHour(),
    ]);
    $event->accessPolicy()->delete();
    $notifier = Mockery::mock(\App\Features\Registration\Api\CheckInNotifier::class);
    $notifier->shouldNotReceive('notifyConfirmed');
    $this->app->instance(\App\Features\Registration\Api\CheckInNotifier::class, $notifier);

    expect(fn () => \Illuminate\Support\Facades\DB::transaction(function () use ($event, $user): void {
        app(AttendanceCommands::class)->recordSelfCheckIn((string) $event->getKey(), (string) $user->getKey(), null, 'self_reported');

        throw new RuntimeException('Rollback check-in.');
    }))->toThrow(RuntimeException::class, 'Rollback check-in.')
        ->and(EventCheckin::query()->where('event_id', $event->getKey())->where('attendee_id', $user->getKey())->exists())->toBeFalse();
});
