<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Submission;

use AIArmada\Events\Features\Governance\Models\EventSubmission as PackageEventSubmission;
use App\Features\Events\Api\EventModeration;
use App\Features\Events\Api\EventSubmissionCompletion;
use App\Features\Events\Api\EventSubmissions;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Support\SubmissionReviewScope;

final readonly class CompleteFrontendEventSubmissionAction implements EventSubmissionCompletion
{
    public function __construct(
        private EventModeration $moderation,
        private EventSubmissions $submissions,
        private SynchronizeSubmissionApprovalStateAction $approvalState,
    ) {}

    public function complete(
        string $eventId,
        string $submissionId,
        array $state,
        ?string $submitterId,
        bool $sessionSubmission,
        bool $autoApproved,
        bool $parentCreated,
        bool $occurrencePendingReview = false,
    ): void {
        $moderationAction = $this->submissions->completeWrites(
            eventId: $eventId,
            submissionId: $submissionId,
            state: $state,
            storeSubmitterContacts: $submitterId === null,
            sessionSubmission: $sessionSubmission,
            parentCreated: $parentCreated,
            autoApproved: $autoApproved,
        );

        if ($sessionSubmission) {
            app(EnsureSubmissionApprovalRequestAction::class)->handle($submissionId);

            return;
        }

        if (! $parentCreated) {
            if (! $occurrencePendingReview && $this->autoPublishedOccurrence($eventId, $submissionId)) {
                $this->approvalState->approveSubmissionAndRequests($submissionId);

                return;
            }

            app(EnsureSubmissionApprovalRequestAction::class)->handle($submissionId);

            return;
        }

        if ($moderationAction === 'approve') {
            $this->moderation->approve(
                $eventId,
                $submitterId,
                'Auto-approved from institution dashboard submission.',
            );
        } elseif ($moderationAction === 'submit') {
            $this->moderation->submitForModeration($eventId);
            app(EnsureSubmissionApprovalRequestAction::class)->handle($submissionId);
        }
    }

    private function autoPublishedOccurrence(string $eventId, string $submissionId): bool
    {
        $submission = EventSubmission::query()->whereKey($submissionId)->first();
        $event = Event::query()->withoutOwnerScope()->whereKey($eventId)->first();

        return $submission instanceof PackageEventSubmission
            && SubmissionReviewScope::isPendingOccurrenceSubmission($submission)
            && $event instanceof Event
            && (string) $event->status === 'approved';
    }
}
