<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Submission;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Governance\Models\EventApprovalRequest;
use AIArmada\Events\Features\Governance\Models\EventSubmission as PackageEventSubmission;
use AIArmada\Events\Platform\ModelResolver;
use App\Features\Events\Models\Event;
use App\Features\Events\Support\SubmissionReviewScope;
use App\Features\Events\Support\UrusEventVisibility;

final readonly class EnsureSubmissionApprovalRequestAction
{
    public function handle(string $submissionId): ?EventApprovalRequest
    {
        $submissionClass = ModelResolver::submissionClass();
        $submission = $submissionClass::query()->whereKey($submissionId)->first();

        if (! $submission instanceof PackageEventSubmission) {
            return null;
        }

        if ((string) $submission->status !== 'pending') {
            return null;
        }

        $event = $submission->event;

        if (! $event instanceof Event) {
            return null;
        }

        if (! $this->needsReview($submission, $event)) {
            return null;
        }

        return OwnerContext::withOwner($event->owner, function () use ($submission, $event, $submissionClass): EventApprovalRequest {
            $morphType = (new $submissionClass)->getMorphClass();
            $existing = EventApprovalRequest::query()
                ->withoutGlobalScope(UrusEventVisibility::APPROVAL_REQUEST_SCOPE)
                ->where('approvable_type', $morphType)
                ->where('approvable_id', (string) $submission->getKey())
                ->where('status', 'pending')
                ->first();

            if ($existing instanceof EventApprovalRequest) {
                return $existing;
            }

            return EventApprovalRequest::query()->create([
                'approvable_type' => $morphType,
                'approvable_id' => (string) $submission->getKey(),
                'requested_by_type' => $submission->submitter_type,
                'requested_by_id' => $submission->submitter_id,
                'status' => 'pending',
                'metadata' => [
                    'event_id' => (string) $event->getKey(),
                    'submission_kind' => $this->submissionKind($submission),
                ],
            ]);
        });
    }

    private function needsReview(PackageEventSubmission $submission, Event $event): bool
    {
        $status = (string) $event->status;

        if ($status === 'pending') {
            return SubmissionReviewScope::isInitialEventSubmission($submission);
        }

        if ($status === 'approved') {
            if (! SubmissionReviewScope::isPendingOccurrenceSubmission($submission)) {
                return false;
            }

            if (is_array(data_get($submission->submission_data, 'schedule_change'))) {
                return true;
            }

            $occurrence = $submission->occurrence;

            return $occurrence instanceof EventOccurrence && (string) $occurrence->status === EventOccurrence::DRAFT;
        }

        return false;
    }

    private function submissionKind(PackageEventSubmission $submission): string
    {
        return match (true) {
            $submission->event_session_id !== null => 'session',
            SubmissionReviewScope::isInitialEventSubmission($submission) => 'event',
            default => 'occurrence',
        };
    }
}
