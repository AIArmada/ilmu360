<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use AIArmada\Events\Contracts\EventApprovalWorkflow;
use AIArmada\Events\Features\Governance\Models\EventApprovalRequest;
use AIArmada\Events\Features\Governance\Models\EventSubmission as PackageEventSubmission;
use AIArmada\Events\Platform\ModelResolver;
use App\Features\Events\Actions\Submission\SynchronizeSubmissionApprovalStateAction;
use App\Features\Events\Api\OccurrenceSubmissionReviews;
use App\Features\Events\Models\Event;
use App\Features\Events\Support\EventModerationWriteContext;
use App\Features\Events\Support\SubmissionReviewScope;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class EventApprovalWorkflowService implements EventApprovalWorkflow
{
    public function __construct(
        private ModerationService $moderation,
        private OccurrenceSubmissionReviews $occurrenceReviews,
        private SynchronizeSubmissionApprovalStateAction $approvalState,
    ) {}

    public function approve(string $requestId, mixed $actor, ?string $notes = null): void
    {
        $this->mutate($requestId, $actor, function (EventApprovalRequest $request, PackageEventSubmission $submission, Event $event, User $user) use ($notes): void {
            $this->applyDecision($request, $submission, $event, $user, 'approved', $notes, null);
        });
    }

    public function reject(string $requestId, mixed $actor, string $reason, ?string $notes = null): void
    {
        if (mb_trim($reason) === '') {
            throw new InvalidArgumentException('A rejection reason is required.');
        }

        $this->mutate($requestId, $actor, function (EventApprovalRequest $request, PackageEventSubmission $submission, Event $event, User $user) use ($reason, $notes): void {
            $this->applyDecision($request, $submission, $event, $user, 'rejected', $notes, $reason);
        });
    }

    public function assignToActor(string $requestId, mixed $actor): void
    {
        if (! $actor instanceof Model) {
            throw new AuthorizationException('Assignment requires an authenticated user model.');
        }

        if (! Str::isUuid($requestId)) {
            throw new InvalidArgumentException('A valid approval request ID is required.');
        }

        DB::transaction(function () use ($requestId, $actor): void {
            [$request, $submission] = $this->lockPendingRequest($requestId);

            Gate::forUser($actor)->authorize('update', $submission);

            $request->forceFill([
                'assigned_to_type' => $actor->getMorphClass(),
                'assigned_to_id' => $actor->getKey(),
            ])->save();
        });
    }

    /**
     * @param  callable(EventApprovalRequest, PackageEventSubmission, Event, User): void  $operation
     */
    private function mutate(string $requestId, mixed $actor, callable $operation): void
    {
        if (! $actor instanceof User) {
            throw new AuthorizationException('Approval requests require an authenticated user.');
        }

        if (! Str::isUuid($requestId)) {
            throw new InvalidArgumentException('A valid approval request ID is required.');
        }

        DB::transaction(function () use ($requestId, $actor, $operation): void {
            [$request, $submission, $event] = $this->lockPendingRequest($requestId);

            Gate::forUser($actor)->authorize('update', $submission);

            if ($this->isSubmitter($submission, $actor)) {
                throw new AuthorizationException(__('A different reviewer must review this submission.'));
            }

            app(EventModerationWriteContext::class)->run(
                $actor,
                $event,
                static fn () => $operation($request, $submission, $event, $actor),
            );
        });
    }

    /**
     * @return array{EventApprovalRequest, PackageEventSubmission, Event}
     */
    private function lockPendingRequest(string $requestId): array
    {
        $requestSnapshot = EventApprovalRequest::query()->whereKey($requestId)->firstOrFail();

        if ($requestSnapshot->status !== 'pending') {
            throw new InvalidArgumentException('Only pending event approval requests can be changed.');
        }

        $submissionClass = ModelResolver::submissionClass();

        if ($requestSnapshot->approvable_type !== (new $submissionClass)->getMorphClass()) {
            throw new InvalidArgumentException('Approval requests must point to an event submission.');
        }

        $submissionSnapshot = $submissionClass::query()->whereKey($requestSnapshot->approvable_id)->first();

        if (! $submissionSnapshot instanceof PackageEventSubmission || $submissionSnapshot->event_id === null) {
            throw new InvalidArgumentException('Approval requests must point to a submission attached to an event.');
        }

        $event = Event::query()->withoutOwnerScope()->whereKey($submissionSnapshot->event_id)->lockForUpdate()->firstOrFail();
        $submission = $submissionClass::query()->whereKey($submissionSnapshot->getKey())->lockForUpdate()->first();

        if (! $submission instanceof PackageEventSubmission
            || $submission->event_id === null
            || (string) $submission->event_id !== (string) $event->getKey()) {
            throw new InvalidArgumentException('Approval requests must point to a submission attached to an event.');
        }

        if ((string) $submission->status !== 'pending') {
            throw new InvalidArgumentException('Only pending event approval requests can be changed.');
        }

        $request = EventApprovalRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();

        if ($request->status !== 'pending'
            || $request->approvable_type !== (new $submissionClass)->getMorphClass()
            || (string) $request->approvable_id !== (string) $submission->getKey()) {
            throw new InvalidArgumentException('Only pending event approval requests can be changed.');
        }

        return [$request, $submission, $event];
    }

    private function applyDecision(
        EventApprovalRequest $request,
        PackageEventSubmission $submission,
        Event $event,
        User $actor,
        string $decision,
        ?string $notes,
        ?string $reason,
    ): void {
        $eventStatus = (string) $event->status;
        $initialEventSubmission = SubmissionReviewScope::isInitialEventSubmission($submission);
        $occurrenceSubmission = SubmissionReviewScope::isPendingOccurrenceSubmission($submission);
        $sessionSubmission = $submission->event_session_id !== null;

        if ($decision === 'approved') {
            if ($eventStatus === 'pending' && $initialEventSubmission) {
                Gate::forUser($actor)->authorize('approve', $event);
                $this->moderation->approve($event, $actor, $notes);
            } elseif ($eventStatus === 'approved' && $occurrenceSubmission) {
                $this->occurrenceReviews->approve(
                    (string) $submission->getKey(),
                    $actor->getMorphClass(),
                    (string) $actor->getKey(),
                    $notes,
                );
            } elseif ($sessionSubmission) {
                $this->approvalState->approveSubmissionAndRequests((string) $submission->getKey(), $notes);
            } else {
                throw new InvalidArgumentException('This submission is not awaiting review.');
            }
        } else {
            $rejectionReason = $reason ?? 'other';

            if ($eventStatus === 'pending' && $initialEventSubmission) {
                Gate::forUser($actor)->authorize('approve', $event);
                $this->moderation->reject($event, $actor, $rejectionReason, $notes);
            } elseif ($eventStatus === 'approved' && $occurrenceSubmission) {
                $this->occurrenceReviews->reject(
                    (string) $submission->getKey(),
                    $actor->getMorphClass(),
                    (string) $actor->getKey(),
                    $rejectionReason,
                    $notes ?? '',
                );
            } elseif ($sessionSubmission) {
                $this->approvalState->rejectSubmissionAndRequests((string) $submission->getKey(), $rejectionReason, $notes);
            } else {
                throw new InvalidArgumentException('This submission is not awaiting review.');
            }
        }

        $request->refresh();

        if ($request->status === 'pending') {
            if ($decision === 'approved') {
                $request->forceFill([
                    'status' => 'approved',
                    'approved_at' => now(),
                    'notes' => $notes,
                    'reason' => null,
                ])->save();
            } else {
                $request->forceFill([
                    'status' => 'rejected',
                    'rejected_at' => now(),
                    'notes' => $notes,
                    'reason' => $reason,
                ])->save();
            }
        }
    }

    private function isSubmitter(PackageEventSubmission $submission, User $actor): bool
    {
        return $submission->submitter_type === $actor->getMorphClass()
            && (string) $submission->submitter_id === (string) $actor->getKey();
    }
}
