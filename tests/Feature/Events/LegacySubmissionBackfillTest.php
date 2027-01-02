<?php

declare(strict_types=1);

use AIArmada\Authz\Facades\Authz;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Events\Contracts\EventApprovalWorkflow;
use AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Governance\Models\EventApprovalRequest;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Approved as SubmissionApproved;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Pending as SubmissionPending;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Rejected as SubmissionRejected;
use AIArmada\Events\Platform\ModelResolver;
use App\Features\Events\Actions\Submission\SynchronizeSubmissionApprovalStateAction;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Services\ModerationService;
use App\Features\Moderation\Models\ModerationReview;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

function legacySubmissionMorphType(): string
{
    return (new (ModelResolver::submissionClass()))->getMorphClass();
}

/**
 * @param  array<array-key, mixed>  $submissionData
 */
function createLegacySubmission(
    Event $event,
    array $submissionData,
    ?string $occurrenceId = null,
    ?string $sessionId = null,
    string $status = 'pending',
): EventSubmission {
    $submitter = User::factory()->create();

    return EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => $occurrenceId,
        'event_session_id' => $sessionId,
        'status' => $status,
        'submitted_at' => now(),
        'submission_data' => $submissionData,
        'submitter_type' => $submitter->getMorphClass(),
        'submitter_id' => (string) $submitter->getKey(),
    ]);
}

function legacyApprovalModerator(): User
{
    $moderator = User::factory()->create();

    Authz::withScope(null, function () use ($moderator): void {
        Role::findOrCreate('moderator', 'web');
        $moderator->syncRoles(['moderator']);
    }, $moderator);

    return $moderator;
}

function runLegacySubmissionBackfillMigration(): void
{
    $migration = require database_path('migrations/2027_01_01_000001_backfill_legacy_event_submission_kinds.php');
    $migration->up();
}

function createLegacyModerationRecord(Event $event, string $type, CarbonInterface $createdAt): ModerationReview
{
    $actor = User::factory()->create();
    $review = ModerationReview::query()->create([
        'actionable_type' => $event->getMorphClass(),
        'actionable_id' => (string) $event->getKey(),
        'actioned_by_type' => (new User)->getMorphClass(),
        'actioned_by_id' => (string) $actor->getKey(),
        'type' => $type,
        'reason' => $type === 'approve' ? 'approved' : $type,
        'notes' => null,
    ]);
    $review->forceFill([
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ])->saveQuietly();

    return $review->fresh();
}

function timestampLegacySubmission(EventSubmission $submission, CarbonInterface $createdAt): EventSubmission
{
    $submission->forceFill([
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ])->saveQuietly();

    return $submission->fresh();
}

it('backfills legacy submission kinds and reconciles outstanding approval requests', function (): void {
    $pendingEvent = Event::factory()->create([
        'title' => 'Legacy Pending Parent',
        'status' => 'pending',
        'visibility' => 'public',
    ]);
    $pendingOccurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $pendingEvent->getKey(),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]);
    $initialSubmission = createLegacySubmission(
        $pendingEvent,
        ['submitter_name' => 'Legacy Initial Submitter'],
        (string) $pendingOccurrence->getKey(),
    );

    $morphType = legacySubmissionMorphType();
    $existingRequest = EventApprovalRequest::query()->create([
        'approvable_type' => $morphType,
        'approvable_id' => (string) $initialSubmission->getKey(),
        'requested_by_type' => $initialSubmission->submitter_type,
        'requested_by_id' => $initialSubmission->submitter_id,
        'status' => 'pending',
        'metadata' => ['legacy' => true],
    ]);

    $approvedEvent = Event::factory()->create([
        'title' => 'Legacy Approved Parent',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
    ]);
    $draftOccurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $approvedEvent->getKey(),
        'status' => 'draft',
        'visibility' => 'private',
    ]);
    $occurrenceSubmission = createLegacySubmission(
        $approvedEvent,
        ['submitter_name' => 'Legacy Occurrence Submitter'],
        (string) $draftOccurrence->getKey(),
    );

    $scheduledOccurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $approvedEvent->getKey(),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]);
    $scheduleChangeSubmission = createLegacySubmission(
        $approvedEvent,
        [
            'submitter_name' => 'Legacy Schedule Submitter',
            'schedule_change' => [
                'kind' => 'occurrence',
                'values' => ['title' => 'Rescheduled Legacy Occurrence'],
                'original' => ['title' => 'Original Legacy Occurrence'],
            ],
        ],
        (string) $scheduledOccurrence->getKey(),
    );

    $sessionSubmission = createLegacySubmission(
        $approvedEvent,
        ['submitter_name' => 'Legacy Session Submitter'],
        (string) $draftOccurrence->getKey(),
        (string) Str::uuid(),
    );

    runLegacySubmissionBackfillMigration();
    runLegacySubmissionBackfillMigration();

    expect(data_get($initialSubmission->fresh()->submission_data, 'submission_kind'))->toBe('event')
        ->and(data_get($occurrenceSubmission->fresh()->submission_data, 'submission_kind'))->toBe('occurrence')
        ->and(data_get($scheduleChangeSubmission->fresh()->submission_data, 'submission_kind'))->toBe('occurrence')
        ->and(data_get($sessionSubmission->fresh()->submission_data, 'submission_kind'))->toBe('session');

    $pendingRequests = EventApprovalRequest::query()
        ->where('approvable_type', $morphType)
        ->whereIn('approvable_id', [
            (string) $initialSubmission->getKey(),
            (string) $occurrenceSubmission->getKey(),
            (string) $scheduleChangeSubmission->getKey(),
            (string) $sessionSubmission->getKey(),
        ])
        ->where('status', 'pending')
        ->get();
    $requests = $pendingRequests->keyBy(static fn (EventApprovalRequest $request): string => (string) $request->approvable_id);

    expect($pendingRequests)->toHaveCount(3)
        ->and($requests)->toHaveCount(3)
        ->and($existingRequest->fresh()->status)->toBe('pending')
        ->and($existingRequest->fresh()->metadata['submission_kind'] ?? null)->toBe('event')
        ->and($existingRequest->fresh()->metadata['event_id'] ?? null)->toBe((string) $pendingEvent->getKey())
        ->and($requests->get((string) $occurrenceSubmission->getKey())?->metadata['submission_kind'] ?? null)->toBe('occurrence')
        ->and($requests->get((string) $scheduleChangeSubmission->getKey())?->metadata['submission_kind'] ?? null)->toBe('occurrence')
        ->and($requests->has((string) $sessionSubmission->getKey()))->toBeFalse();

    app(SynchronizeSubmissionApprovalStateAction::class)->rejectForEvent($pendingEvent->fresh(), 'inappropriate', 'Legacy rejected.');

    expect((string) $initialSubmission->fresh()->status)->toBe(SubmissionRejected::name())
        ->and($existingRequest->fresh()->status)->toBe('rejected');
});

it('classifies legacy occurrence submissions independently of parent moderation status', function (string $mode): void {
    $moderator = legacyApprovalModerator();
    $event = Event::factory()->create([
        'title' => 'Remoderated Legacy Parent '.$mode,
        'status' => 'pending',
        'visibility' => 'public',
    ]);

    if ($mode === 'draft') {
        $occurrence = EventOccurrence::factory()->create([
            'event_id' => (string) $event->getKey(),
            'status' => 'draft',
            'visibility' => 'private',
        ]);
        $submission = createLegacySubmission(
            $event,
            ['submitter_name' => 'Remoderated Draft Submitter'],
            (string) $occurrence->getKey(),
        );
    } else {
        $occurrence = EventOccurrence::factory()->create([
            'event_id' => (string) $event->getKey(),
            'status' => 'scheduled',
            'visibility' => 'public',
        ]);
        $submission = createLegacySubmission(
            $event,
            [
                'submitter_name' => 'Remoderated Schedule Submitter',
                'schedule_change' => [
                    'kind' => 'occurrence',
                    'values' => ['title' => 'Updated Legacy Schedule Title'],
                    'original' => ['title' => (string) $occurrence->getAttribute('title')],
                ],
            ],
            (string) $occurrence->getKey(),
        );
    }

    runLegacySubmissionBackfillMigration();

    expect(data_get($submission->fresh()->submission_data, 'submission_kind'))->toBe('occurrence')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionPending::name());

    app(ModerationService::class)->approve($event->fresh(), $moderator, 'Parent approved.');

    expect((string) $event->fresh()->status)->toBe('approved')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionPending::name())
        ->and((string) $occurrence->fresh()->status)->toBe($mode === 'draft' ? 'draft' : 'scheduled');

    $request = EventApprovalRequest::query()
        ->where('approvable_type', legacySubmissionMorphType())
        ->where('approvable_id', (string) $submission->getKey())
        ->where('status', 'pending')
        ->sole();

    expect($request->metadata['submission_kind'] ?? null)->toBe('occurrence')
        ->and($request->metadata['event_id'] ?? null)->toBe((string) $event->getKey());

    app(EventApprovalWorkflow::class)->approve((string) $request->getKey(), $moderator, 'Occurrence approved.');

    expect((string) $submission->fresh()->status)->toBe(SubmissionApproved::name())
        ->and((string) $occurrence->fresh()->status)->toBe(EventOccurrence::SCHEDULED)
        ->and($request->fresh()->status)->toBe('approved');

    if ($mode === 'schedule_change') {
        expect((string) $occurrence->fresh()->title)->toBe('Updated Legacy Schedule Title');
    }
})->with(['draft', 'schedule_change']);

it('preserves and approves pending legacy session approval requests', function (): void {
    $moderator = legacyApprovalModerator();
    $event = Event::factory()->create([
        'title' => 'Legacy Session Parent',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
    ]);
    $occurrence = $event->primaryOccurrence()->firstOrFail();
    $session = app(CreateEventSessionAction::class)->handle($occurrence, [
        'title' => 'Legacy Session Target',
        'starts_at' => now()->addDays(2)->addHour(),
        'ends_at' => now()->addDays(2)->addHours(2),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]);
    $submission = createLegacySubmission(
        $event,
        ['submitter_name' => 'Legacy Session Submitter'],
        (string) $occurrence->getKey(),
        (string) $session->getKey(),
    );
    $request = EventApprovalRequest::query()->create([
        'approvable_type' => legacySubmissionMorphType(),
        'approvable_id' => (string) $submission->getKey(),
        'requested_by_type' => $submission->submitter_type,
        'requested_by_id' => $submission->submitter_id,
        'status' => 'pending',
        'metadata' => [],
    ]);

    runLegacySubmissionBackfillMigration();
    runLegacySubmissionBackfillMigration();

    expect(data_get($submission->fresh()->submission_data, 'submission_kind'))->toBe('session')
        ->and($request->fresh()->status)->toBe('pending')
        ->and($request->fresh()->metadata['submission_kind'] ?? null)->toBe('session')
        ->and(EventApprovalRequest::query()
            ->where('approvable_type', legacySubmissionMorphType())
            ->where('approvable_id', (string) $submission->getKey())
            ->where('status', 'pending')
            ->count())->toBe(1);

    app(EventApprovalWorkflow::class)->approve((string) $request->getKey(), $moderator, 'Session approved.');

    expect((string) $submission->fresh()->status)->toBe(SubmissionApproved::name())
        ->and($request->fresh()->status)->toBe('approved');
});

it('classifies and finalizes unkinded historical grouped auto-published submissions', function (): void {
    $event = Event::factory()->create([
        'title' => 'Historical Grouped Auto Published Parent',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'metadata' => ['public_submission_group' => ['key' => 'legacy-group-key']],
    ]);
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $event->getKey(),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]);
    createLegacyModerationRecord($event, 'approve', now()->subMinutes(5));
    $submission = createLegacySubmission(
        $event,
        [
            'submitter_name' => 'Auto Published Grouped Submitter',
            'submission_group_key' => 'legacy-group-key',
        ],
        (string) $occurrence->getKey(),
    );
    $request = EventApprovalRequest::query()->create([
        'approvable_type' => legacySubmissionMorphType(),
        'approvable_id' => (string) $submission->getKey(),
        'requested_by_type' => $submission->submitter_type,
        'requested_by_id' => $submission->submitter_id,
        'status' => 'pending',
        'metadata' => ['legacy' => true],
    ]);

    runLegacySubmissionBackfillMigration();

    expect(data_get($submission->fresh()->submission_data, 'submission_kind'))->toBe('occurrence')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionApproved::name())
        ->and($submission->fresh()->reviewed_at)->not->toBeNull()
        ->and((string) $occurrence->fresh()->status)->toBe(EventOccurrence::SCHEDULED)
        ->and($request->fresh()->status)->toBe('approved')
        ->and($request->fresh()->approved_at)->not->toBeNull()
        ->and($request->fresh()->metadata['submission_kind'] ?? null)->toBe('occurrence')
        ->and($request->fresh()->metadata['event_id'] ?? null)->toBe((string) $event->getKey());
});

it('uses moderation history to classify grouped occurrences across remoderation and reapproval', function (): void {
    $event = Event::factory()->create([
        'title' => 'Remoderated Reapproved Grouped Parent',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHour(),
        'metadata' => ['public_submission_group' => ['key' => 'reapproved-group-key']],
    ]);
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $event->getKey(),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]);
    createLegacyModerationRecord($event, 'approve', now()->subHours(5));
    $submission = createLegacySubmission(
        $event,
        [
            'submitter_name' => 'Reapproved Grouped Submitter',
            'submission_group_key' => 'reapproved-group-key',
        ],
        (string) $occurrence->getKey(),
    );
    timestampLegacySubmission($submission, now()->subHours(4));
    createLegacyModerationRecord($event, 'remoderated', now()->subHours(3));
    createLegacyModerationRecord($event, 'approve', now()->subHour());
    $request = EventApprovalRequest::query()->create([
        'approvable_type' => legacySubmissionMorphType(),
        'approvable_id' => (string) $submission->getKey(),
        'requested_by_type' => $submission->submitter_type,
        'requested_by_id' => $submission->submitter_id,
        'status' => 'pending',
        'metadata' => ['legacy' => true],
    ]);

    runLegacySubmissionBackfillMigration();

    expect(data_get($submission->fresh()->submission_data, 'submission_kind'))->toBe('occurrence')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionApproved::name())
        ->and($request->fresh()->status)->toBe('approved')
        ->and((string) $occurrence->fresh()->status)->toBe(EventOccurrence::SCHEDULED);
});

it('does not classify grouped submissions made during remoderation after a later rejection', function (): void {
    $event = Event::factory()->create([
        'title' => 'Remoderated Rejected Grouped Parent',
        'status' => 'rejected',
        'visibility' => 'public',
        'published_at' => now()->subDays(2),
        'last_state_change_at' => now()->subHour(),
        'metadata' => ['public_submission_group' => ['key' => 'rejected-group-key']],
    ]);
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $event->getKey(),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]);
    createLegacyModerationRecord($event, 'approve', now()->subDays(2));
    createLegacyModerationRecord($event, 'remoderated', now()->subHours(3));
    $submission = createLegacySubmission(
        $event,
        [
            'submitter_name' => 'Rejected Grouped Submitter',
            'submission_group_key' => 'rejected-group-key',
        ],
        (string) $occurrence->getKey(),
    );
    timestampLegacySubmission($submission, now()->subHours(2));
    createLegacyModerationRecord($event, 'reject', now()->subHour());
    $request = EventApprovalRequest::query()->create([
        'approvable_type' => legacySubmissionMorphType(),
        'approvable_id' => (string) $submission->getKey(),
        'requested_by_type' => $submission->submitter_type,
        'requested_by_id' => $submission->submitter_id,
        'status' => 'pending',
        'metadata' => ['legacy' => true],
    ]);

    runLegacySubmissionBackfillMigration();

    expect(data_get($submission->fresh()->submission_data, 'submission_kind'))->toBe('event')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionPending::name())
        ->and($request->fresh()->status)->toBe('cancelled');
});

it('resolves same-second moderation history before a grouped append', function (): void {
    $sameSecond = now()->startOfSecond();
    $event = Event::factory()->create([
        'title' => 'Same Second Remoderated Grouped Parent',
        'status' => 'pending',
        'visibility' => 'public',
        'published_at' => $sameSecond->copy()->subMinutes(10),
        'last_state_change_at' => $sameSecond,
        'metadata' => ['public_submission_group' => ['key' => 'same-second-pending-group']],
    ]);
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $event->getKey(),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]);
    createLegacyModerationRecord($event, 'approve', $sameSecond->copy()->subMinutes(5));
    createLegacyModerationRecord($event, 'remoderated', $sameSecond);
    $submission = createLegacySubmission(
        $event,
        [
            'submitter_name' => 'Same Second Pending Append',
            'submission_group_key' => 'same-second-pending-group',
        ],
        (string) $occurrence->getKey(),
    );
    timestampLegacySubmission($submission, $sameSecond);

    runLegacySubmissionBackfillMigration();

    expect(data_get($submission->fresh()->submission_data, 'submission_kind'))->toBe('event')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionPending::name());
});

it('resolves same-second approval history before a grouped append', function (): void {
    $sameSecond = now()->startOfSecond();
    $event = Event::factory()->create([
        'title' => 'Same Second Approved Grouped Parent',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => $sameSecond,
        'metadata' => ['public_submission_group' => ['key' => 'same-second-approved-group']],
    ]);
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $event->getKey(),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]);
    createLegacyModerationRecord($event, 'approve', $sameSecond);
    $submission = createLegacySubmission(
        $event,
        [
            'submitter_name' => 'Same Second Approved Append',
            'submission_group_key' => 'same-second-approved-group',
        ],
        (string) $occurrence->getKey(),
    );
    timestampLegacySubmission($submission, $sameSecond);

    runLegacySubmissionBackfillMigration();

    expect(data_get($submission->fresh()->submission_data, 'submission_kind'))->toBe('occurrence')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionApproved::name());
});

it('does not create requests for non-array legacy schedule changes', function (): void {
    foreach ([null, 'not-an-array', 42] as $index => $scheduleChange) {
        $event = Event::factory()->create([
            'title' => 'Malformed Legacy Schedule '.$index,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
        ]);
        $occurrence = EventOccurrence::factory()->create([
            'event_id' => (string) $event->getKey(),
            'status' => 'scheduled',
            'visibility' => 'public',
        ]);
        $submission = createLegacySubmission(
            $event,
            [
                'submitter_name' => 'Malformed Schedule Submitter',
                'schedule_change' => $scheduleChange,
            ],
            (string) $occurrence->getKey(),
        );
        $request = EventApprovalRequest::query()->create([
            'approvable_type' => legacySubmissionMorphType(),
            'approvable_id' => (string) $submission->getKey(),
            'requested_by_type' => $submission->submitter_type,
            'requested_by_id' => $submission->submitter_id,
            'status' => 'pending',
            'metadata' => [],
        ]);

        runLegacySubmissionBackfillMigration();

        expect(data_get($submission->fresh()->submission_data, 'submission_kind'))->toBe('event')
            ->and($request->fresh()->status)->toBe('cancelled')
            ->and(EventApprovalRequest::query()
                ->where('approvable_type', legacySubmissionMorphType())
                ->where('approvable_id', (string) $submission->getKey())
                ->where('status', 'pending')
                ->exists())->toBeFalse();
    }
});

it('does not treat cancelled or archived occurrences as auto-published evidence', function (): void {
    foreach (['cancelled', 'archived'] as $status) {
        $event = Event::factory()->create([
            'title' => 'Non Published Occurrence '.$status,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
        ]);
        $occurrence = EventOccurrence::factory()->create([
            'event_id' => (string) $event->getKey(),
            'status' => $status,
            'visibility' => 'public',
        ]);
        $submission = EventSubmission::query()->create([
            'event_id' => (string) $event->getKey(),
            'event_occurrence_id' => (string) $occurrence->getKey(),
            'event_session_id' => null,
            'status' => SubmissionPending::class,
            'submitted_at' => now(),
            'submission_data' => ['submitter_name' => 'Occurrence Submitter', 'submission_kind' => 'occurrence'],
            'submitter_type' => (new User)->getMorphClass(),
            'submitter_id' => (string) User::factory()->create()->getKey(),
        ]);
        $request = EventApprovalRequest::query()->create([
            'approvable_type' => legacySubmissionMorphType(),
            'approvable_id' => (string) $submission->getKey(),
            'requested_by_type' => $submission->submitter_type,
            'requested_by_id' => $submission->submitter_id,
            'status' => 'pending',
            'metadata' => ['submission_kind' => 'occurrence'],
        ]);

        runLegacySubmissionBackfillMigration();

        expect((string) $submission->fresh()->status)->toBe(SubmissionPending::name())
            ->and($request->fresh()->status)->toBe('cancelled');
    }
});

it('keeps grouped submissions on unpublished parents and initial grouped parents as event submissions', function (): void {
    $pendingEvent = Event::factory()->create([
        'title' => 'Pending Grouped Parent',
        'status' => 'pending',
        'visibility' => 'public',
        'published_at' => null,
    ]);
    $firstOccurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $pendingEvent->getKey(),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]);
    $firstSubmission = createLegacySubmission(
        $pendingEvent,
        ['submitter_name' => 'Initial Grouped Parent', 'submission_group_key' => 'pending-group-key'],
        (string) $firstOccurrence->getKey(),
    );
    $secondOccurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $pendingEvent->getKey(),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]);
    $secondSubmission = createLegacySubmission(
        $pendingEvent,
        ['submitter_name' => 'Pending Grouped Append', 'submission_group_key' => 'pending-group-key'],
        (string) $secondOccurrence->getKey(),
    );

    $approvedEvent = Event::factory()->create([
        'title' => 'Initial Approved Grouped Parent',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->addHour(),
    ]);
    $initialOccurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $approvedEvent->getKey(),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]);
    $initialSubmission = createLegacySubmission(
        $approvedEvent,
        ['submitter_name' => 'Initial Approved Group', 'submission_group_key' => 'initial-group-key'],
        (string) $initialOccurrence->getKey(),
    );

    runLegacySubmissionBackfillMigration();

    expect(data_get($firstSubmission->fresh()->submission_data, 'submission_kind'))->toBe('event')
        ->and(data_get($secondSubmission->fresh()->submission_data, 'submission_kind'))->toBe('event')
        ->and(data_get($initialSubmission->fresh()->submission_data, 'submission_kind'))->toBe('event')
        ->and(EventApprovalRequest::query()
            ->where('approvable_type', legacySubmissionMorphType())
            ->whereIn('approvable_id', [(string) $firstSubmission->getKey(), (string) $secondSubmission->getKey()])
            ->where('status', 'pending')
            ->count())->toBe(2)
        ->and(EventApprovalRequest::query()
            ->where('approvable_type', legacySubmissionMorphType())
            ->where('approvable_id', (string) $initialSubmission->getKey())
            ->where('status', 'pending')
            ->exists())->toBeFalse();
});

it('normalizes non-object legacy payloads idempotently during backfill', function (): void {
    $event = Event::factory()->create([
        'title' => 'Legacy Array Payload Parent',
        'status' => 'pending',
        'visibility' => 'public',
    ]);
    $emptyPayload = createLegacySubmission($event, []);
    $listPayload = createLegacySubmission($event, ['legacy_payload']);
    $emptyMetadataRequest = EventApprovalRequest::query()->create([
        'approvable_type' => legacySubmissionMorphType(),
        'approvable_id' => (string) $emptyPayload->getKey(),
        'requested_by_type' => $emptyPayload->submitter_type,
        'requested_by_id' => $emptyPayload->submitter_id,
        'status' => 'pending',
        'metadata' => [],
    ]);
    $listMetadataRequest = EventApprovalRequest::query()->create([
        'approvable_type' => legacySubmissionMorphType(),
        'approvable_id' => (string) $listPayload->getKey(),
        'requested_by_type' => $listPayload->submitter_type,
        'requested_by_id' => $listPayload->submitter_id,
        'status' => 'pending',
        'metadata' => ['legacy_meta'],
    ]);

    runLegacySubmissionBackfillMigration();

    $firstEmptyData = $emptyPayload->fresh()->submission_data;
    $firstListData = $listPayload->fresh()->submission_data;
    $firstEmptyMetadata = $emptyMetadataRequest->fresh()->metadata;
    $firstListMetadata = $listMetadataRequest->fresh()->metadata;

    expect($firstEmptyData)->toBe(['submission_kind' => 'event'])
        ->and($firstListData['legacy_submission_data'] ?? null)->toBe(['legacy_payload'])
        ->and($firstListData['submission_kind'] ?? null)->toBe('event')
        ->and($firstEmptyMetadata['submission_kind'] ?? null)->toBe('event')
        ->and($firstListMetadata['submission_kind'] ?? null)->toBe('event')
        ->and($firstListMetadata['legacy_metadata'] ?? null)->toBe(['legacy_meta']);

    runLegacySubmissionBackfillMigration();

    expect($emptyPayload->fresh()->submission_data)->toBe($firstEmptyData)
        ->and($listPayload->fresh()->submission_data)->toBe($firstListData)
        ->and($emptyMetadataRequest->fresh()->metadata)->toBe($firstEmptyMetadata)
        ->and($listMetadataRequest->fresh()->metadata)->toBe($firstListMetadata);
});
