<?php

declare(strict_types=1);

use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\Actions\Schedule\SaveOccurrenceAction;
use App\Features\Events\Actions\Schedule\SaveSessionAction;
use App\Features\Events\Actions\Schedule\SubmitScheduleOccurrenceForReviewAction;
use App\Features\Events\Api\OccurrenceSubmissionReviews;
use App\Features\Events\Exceptions\EventChangeReviewRequiredException;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\RoleSeeder;

it('lets a draft event creator add and edit occurrences and sessions', function (): void {
    $organizer = User::factory()->create();

    $event = Event::factory()->create([
        'title' => 'A Two Day Learning Programme',
        'status' => 'draft',
        'published_at' => null,
        'created_by_type' => $organizer->getMorphClass(),
        'created_by_id' => $organizer->getKey(),
        'timezone' => 'Asia/Kuala_Lumpur',
        'delivery_mode' => 'in_person',
        'starts_at' => CarbonImmutable::parse('2026-10-10 12:00:00', 'UTC'),
        'ends_at' => CarbonImmutable::parse('2026-10-10 14:00:00', 'UTC'),
    ]);

    $occurrence = app(SaveOccurrenceAction::class)->handle($event, [
        'title' => 'Day Two',
        'starts_at' => '2026-10-11T20:00',
        'ends_at' => '2026-10-11T22:00',
        'timezone' => 'Asia/Kuala_Lumpur',
        'capacity' => 120,
    ]);

    expect($occurrence->starts_at->toIso8601String())->toBe('2026-10-11T12:00:00+00:00')
        ->and($occurrence->ends_at->toIso8601String())->toBe('2026-10-11T14:00:00+00:00')
        ->and($occurrence->timezone)->toBe('Asia/Kuala_Lumpur')
        ->and($occurrence->capacity)->toBe(120)
        ->and($occurrence->issue_passes_for_free)->toBeNull();

    $session = app(SaveSessionAction::class)->handle($event, (string) $occurrence->getKey(), [
        'title' => 'Opening Session',
        'summary' => 'A short opening session.',
        'starts_at' => '2026-10-11T20:30',
        'ends_at' => '2026-10-11T21:30',
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);

    expect($session->starts_at->toIso8601String())->toBe('2026-10-11T12:30:00+00:00')
        ->and($session->ends_at->toIso8601String())->toBe('2026-10-11T13:30:00+00:00')
        ->and($session->summary)->toBe('A short opening session.')
        ->and($session->issue_passes_for_free)->toBeNull();

    app(SaveOccurrenceAction::class)->handle($event, [
        'title' => 'Day Two — Updated',
        'starts_at' => $occurrence->starts_at->toIso8601String(),
        'ends_at' => $occurrence->ends_at->toIso8601String(),
        'timezone' => 'Asia/Kuala_Lumpur',
    ], (string) $occurrence->getKey());

    expect($occurrence->fresh()->title)->toBe('Day Two — Updated');
});

it('removes the legacy frontend schedule workspace route', function (): void {
    $organizer = User::factory()->create();
    $event = Event::factory()->create([
        'title' => 'Schedule Route Event',
        'status' => 'draft',
        'published_at' => null,
        'created_by_type' => $organizer->getMorphClass(),
        'created_by_id' => $organizer->getKey(),
    ]);

    expect(Route::has('dashboard.events.schedule'))->toBeFalse();

    $this->actingAs($organizer)
        ->get('/dashboard/majlis/'.$event->getKey().'/jadual')
        ->assertNotFound();
});

it('stages a new occurrence from a published schedule for a different reviewer', function (): void {
    $this->seed(RoleSeeder::class);
    $this->seed(EventRoleSeeder::class);
    $organizer = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('moderator');
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
    ]);
    addTestMember($event, $organizer, MemberRole::Owner);

    $occurrence = app(SubmitScheduleOccurrenceForReviewAction::class)->handle(
        (string) $event->getKey(),
        $organizer,
        [
            'title' => 'Additional date',
            'starts_at' => now()->addDays(3)->toIso8601String(),
            'ends_at' => now()->addDays(3)->addHours(2)->toIso8601String(),
            'timezone' => 'Asia/Kuala_Lumpur',
            'capacity' => null,
        ],
        'Requested by the venue',
    );

    $submission = EventSubmission::query()->where('event_id', $event->getKey())->sole();

    expect((string) $submission->status)->toBe('pending')
        ->and($submission->submitter_id)->toBe($organizer->getKey())
        ->and($submission->submission_data['notes'])->toBe('Requested by the venue')
        ->and((string) $occurrence->status)->toBe(EventOccurrence::DRAFT)
        ->and((string) $occurrence->visibility)->toBe('private');

    app(OccurrenceSubmissionReviews::class)->approve(
        (string) $submission->getKey(),
        $reviewer->getMorphClass(),
        (string) $reviewer->getKey(),
    );

    $occurrence->refresh();

    expect((string) $occurrence->status)->toBe(EventOccurrence::SCHEDULED)
        ->and((string) $occurrence->visibility)->toBe('public');
});

it('blocks direct schedule changes on a published occurrence without review', function (): void {
    $this->seed(RoleSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $startsAt = CarbonImmutable::parse('2027-02-10 12:00:00', 'UTC');
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'timezone' => 'Asia/Kuala_Lumpur',
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHours(2),
    ]);
    $occurrence = $event->occurrences()->where('status', EventOccurrence::SCHEDULED)->firstOrFail();
    $shiftsStart = $occurrence->starts_at->copy()->setTimezone('Asia/Kuala_Lumpur')->addMinutes(15);

    expect(fn () => app(SaveOccurrenceAction::class)->handle($event, [
        'title' => $occurrence->title,
        'starts_at' => $shiftsStart->toIso8601String(),
        'ends_at' => $shiftsStart->copy()->addHours(2)->toIso8601String(),
        'timezone' => 'Asia/Kuala_Lumpur',
    ], (string) $occurrence->getKey()))
        ->toThrow(EventChangeReviewRequiredException::class)
        ->and($occurrence->fresh()->starts_at->utc()->toDateTimeString())->toBe($startsAt->toDateTimeString());
});

it('keeps event schedule updates scoped to members who can update the event', function (): void {
    $organizer = User::factory()->create();
    $outsider = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'draft',
        'published_at' => null,
        'created_by_type' => $organizer->getMorphClass(),
        'created_by_id' => $organizer->getKey(),
    ]);

    addTestMember($event, $organizer, MemberRole::Owner);

    expect($organizer->can('update', $event))->toBeTrue()
        ->and($outsider->can('update', $event))->toBeFalse();
});
