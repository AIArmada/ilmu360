<?php

declare(strict_types=1);

use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Governance\Models\EventApprovalRequest;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Rejected as SubmissionRejected;
use AIArmada\Events\Platform\ModelResolver;
use App\Features\Events\Actions\Submission\SynchronizeSubmissionApprovalStateAction;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use Illuminate\Support\Str;

function legacySubmissionMorphType(): string
{
    return (new (ModelResolver::submissionClass()))->getMorphClass();
}

/**
 * @param  array<string, mixed>  $submissionData
 */
function createLegacySubmission(
    Event $event,
    array $submissionData,
    ?string $occurrenceId = null,
    ?string $sessionId = null,
): EventSubmission {
    $submitter = App\Models\User::factory()->create();

    return EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => $occurrenceId,
        'event_session_id' => $sessionId,
        'status' => 'pending',
        'submitted_at' => now(),
        'submission_data' => $submissionData,
        'submitter_type' => $submitter->getMorphClass(),
        'submitter_id' => (string) $submitter->getKey(),
    ]);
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

    $migration = require database_path('migrations/2027_01_01_000001_backfill_legacy_event_submission_kinds.php');
    $migration->up();
    $migration->up();

    expect(data_get($initialSubmission->fresh()->submission_data, 'submission_kind'))->toBe('event')
        ->and(data_get($occurrenceSubmission->fresh()->submission_data, 'submission_kind'))->toBe('occurrence')
        ->and(data_get($scheduleChangeSubmission->fresh()->submission_data, 'submission_kind'))->toBe('occurrence')
        ->and(data_get($sessionSubmission->fresh()->submission_data, 'submission_kind'))->toBe('session');

    $requests = EventApprovalRequest::query()
        ->where('approvable_type', $morphType)
        ->whereIn('approvable_id', [
            (string) $initialSubmission->getKey(),
            (string) $occurrenceSubmission->getKey(),
            (string) $scheduleChangeSubmission->getKey(),
            (string) $sessionSubmission->getKey(),
        ])
        ->where('status', 'pending')
        ->get()
        ->keyBy(static fn (EventApprovalRequest $request): string => (string) $request->approvable_id);

    expect($requests)->toHaveCount(3)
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
