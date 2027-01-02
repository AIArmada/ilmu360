<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Submission;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Governance\Models\EventApprovalRequest;
use AIArmada\Events\Features\Governance\Models\EventSubmission as PackageEventSubmission;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Approved;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\ChangesRequested;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Pending;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Rejected;
use AIArmada\Events\Platform\ModelResolver;
use App\Features\Events\Models\Event;
use App\Features\Events\Support\SubmissionReviewScope;
use App\Features\Events\Support\UrusEventVisibility;
use InvalidArgumentException;

final readonly class SynchronizeSubmissionApprovalStateAction
{
    public function __construct(private EnsureSubmissionApprovalRequestAction $ensureApprovalRequest) {}

    public function reopenForEvent(Event $event): void
    {
        OwnerContext::withOwner($event->owner, function () use ($event): void {
            $submissionClass = ModelResolver::submissionClass();
            $submissions = SubmissionReviewScope::constrainToInitialEventSubmissions(
                $submissionClass::query()
                    ->where('event_id', (string) $event->getKey())
                    ->whereIn('status', ['pending', 'approved', 'rejected', 'changes_requested', 'draft']),
            )
                ->lockForUpdate()
                ->get();

            foreach ($submissions as $submission) {
                if (! $submission instanceof PackageEventSubmission) {
                    continue;
                }

                if ((string) $submission->status !== 'pending') {
                    $submission->status->transitionTo(Pending::class);

                    if (! $submission->forceFill([
                        'reviewed_at' => null,
                        'review_reason' => null,
                        'review_notes' => null,
                    ])->save()) {
                        throw new \RuntimeException('Submission reopen save was vetoed.');
                    }
                }

                $this->ensureApprovalRequest->handle((string) $submission->getKey());
            }
        });
    }

    public function approveForEvent(Event $event, ?string $notes = null): void
    {
        $this->synchronizeEvent($event, 'approved', $notes, null);
    }

    public function rejectForEvent(Event $event, string $reason, ?string $notes = null): void
    {
        $this->synchronizeEvent($event, 'rejected', $notes, $reason);
    }

    public function requestChangesForEvent(Event $event, string $reason, ?string $notes = null): void
    {
        $this->synchronizeEvent($event, 'changes_requested', $notes, $reason);
    }

    public function cancelForEvent(Event $event, ?string $notes = null): void
    {
        OwnerContext::withOwner($event->owner, function () use ($event, $notes): void {
            $submissionClass = ModelResolver::submissionClass();
            $submissionIds = $submissionClass::query()
                ->where('event_id', (string) $event->getKey())
                ->lockForUpdate()
                ->pluck('id')
                ->all();
            $submissionIds = array_values(array_map(static fn (mixed $id): string => (string) $id, $submissionIds));

            $this->updateRequests(
                (new $submissionClass)->getMorphClass(),
                $submissionIds,
                'cancelled',
                $notes,
                'event_cancelled',
            );
        });
    }

    public function approveRequestsForSubmission(string $submissionId, ?string $notes = null): void
    {
        $this->synchronizeRequestsForSubmission($submissionId, 'approved', $notes, null);
    }

    public function rejectRequestsForSubmission(string $submissionId, string $reason, ?string $notes = null): void
    {
        $this->synchronizeRequestsForSubmission($submissionId, 'rejected', $notes, $reason);
    }

    public function approveSubmissionAndRequests(string $submissionId, ?string $notes = null): void
    {
        $this->synchronizeSubmissionAndRequests($submissionId, 'approved', $notes, null);
    }

    public function rejectSubmissionAndRequests(string $submissionId, string $reason, ?string $notes = null): void
    {
        $this->synchronizeSubmissionAndRequests($submissionId, 'rejected', $notes, $reason);
    }

    private function synchronizeEvent(Event $event, string $status, ?string $notes, ?string $reason): void
    {
        OwnerContext::withOwner($event->owner, function () use ($event, $status, $notes, $reason): void {
            $submissionClass = ModelResolver::submissionClass();
            $submissions = SubmissionReviewScope::constrainToInitialEventSubmissions(
                $submissionClass::query()
                    ->where('event_id', (string) $event->getKey())
                    ->where('status', 'pending'),
            )
                ->lockForUpdate()
                ->get();

            $submissionIds = [];

            foreach ($submissions as $submission) {
                if (! $submission instanceof PackageEventSubmission) {
                    continue;
                }

                $this->transitionSubmission($submission, $status, $notes, $reason);
                $submissionIds[] = (string) $submission->getKey();
            }

            if ($submissionIds !== []) {
                $this->updateRequests(
                    (new $submissionClass)->getMorphClass(),
                    $submissionIds,
                    $status,
                    $notes,
                    $reason,
                );
            }

            if ($status === 'approved') {
                $occurrenceSubmissions = SubmissionReviewScope::constrainToOccurrenceSubmissions(
                    $submissionClass::query()
                        ->where('event_id', (string) $event->getKey())
                        ->where('status', 'pending'),
                )
                    ->lockForUpdate()
                    ->get();

                foreach ($occurrenceSubmissions as $submission) {
                    if ($submission instanceof PackageEventSubmission) {
                        $this->ensureApprovalRequest->handle((string) $submission->getKey());
                    }
                }
            }
        });
    }

    private function synchronizeRequestsForSubmission(string $submissionId, string $status, ?string $notes, ?string $reason): void
    {
        $submissionClass = ModelResolver::submissionClass();
        $submission = $submissionClass::query()->whereKey($submissionId)->first();
        $event = $submission instanceof PackageEventSubmission ? $submission->event : null;
        $owner = $event instanceof Event ? $event->owner : null;

        OwnerContext::withOwner($owner, function () use ($submissionClass, $submissionId, $status, $notes, $reason): void {
            $this->updateRequests(
                (new $submissionClass)->getMorphClass(),
                [$submissionId],
                $status,
                $notes,
                $reason,
            );
        });
    }

    private function synchronizeSubmissionAndRequests(string $submissionId, string $status, ?string $notes, ?string $reason): void
    {
        $submissionClass = ModelResolver::submissionClass();
        $submission = $submissionClass::query()->whereKey($submissionId)->first();

        if (! $submission instanceof PackageEventSubmission) {
            return;
        }

        $event = $submission->event;
        $owner = $event instanceof Event ? $event->owner : null;

        OwnerContext::withOwner($owner, function () use ($submission, $submissionClass, $submissionId, $status, $notes, $reason): void {
            $this->transitionSubmission($submission, $status, $notes, $reason);
            $this->updateRequests(
                (new $submissionClass)->getMorphClass(),
                [$submissionId],
                $status,
                $notes,
                $reason,
            );
        });
    }

    private function transitionSubmission(
        PackageEventSubmission $submission,
        string $status,
        ?string $notes,
        ?string $reason,
    ): void {
        if ((string) $submission->status !== 'pending') {
            return;
        }

        $stateClass = match ($status) {
            'approved' => Approved::class,
            'rejected' => Rejected::class,
            'changes_requested' => ChangesRequested::class,
            default => throw new InvalidArgumentException("Unsupported submission approval state [{$status}]."),
        };

        $submission->status->transitionTo($stateClass);

        if (! $submission->forceFill([
            'reviewed_at' => now(),
            'review_notes' => $notes,
            'review_reason' => $status === 'approved' ? null : $reason,
        ])->save()) {
            throw new \RuntimeException('Submission approval state save was vetoed.');
        }
    }

    /**
     * @param  list<string>  $submissionIds
     */
    private function updateRequests(
        string $morphType,
        array $submissionIds,
        string $status,
        ?string $notes,
        ?string $reason,
    ): void {
        if ($submissionIds === []) {
            return;
        }

        $requests = EventApprovalRequest::query()
            ->withoutGlobalScope(UrusEventVisibility::APPROVAL_REQUEST_SCOPE)
            ->where('approvable_type', $morphType)
            ->whereIn('approvable_id', $submissionIds)
            ->where('status', 'pending')
            ->get();

        foreach ($requests as $request) {
            $attributes = [
                'status' => $status,
                'notes' => $notes,
                'reason' => $reason,
            ];

            if ($status === 'approved') {
                $attributes['approved_at'] = now();
                $attributes['reason'] = null;
            } elseif ($status === 'rejected') {
                $attributes['rejected_at'] = now();
            }

            $request->forceFill($attributes)->save();
        }
    }
}
