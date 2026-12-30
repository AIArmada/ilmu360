<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Submission;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Data\ScheduleKind;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Archived;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\Scheduled;
use AIArmada\Events\Features\Governance\Models\EventSubmission as PackageEventSubmission;
use AIArmada\Events\Features\Governance\Models\EventSubmissionLog;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Approved as SubmissionApproved;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Pending as SubmissionPending;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Rejected as SubmissionRejected;
use App\Features\Events\Actions\Schedule\SaveOccurrenceAction;
use App\Features\Events\Actions\Schedule\SaveSessionAction;
use App\Features\Events\Models\Event;
use App\Features\Events\Services\PackageEventChangeGuard;
use App\Features\Events\Support\EventModel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class ReviewOccurrenceSubmissionAction
{
    public function __construct(
        private SaveOccurrenceAction $saveOccurrence,
        private SaveSessionAction $saveSession,
        private PackageEventChangeGuard $guard,
    ) {}

    /**
     * @return array{event_id: string, submission_id: string, occurrence_id: string}
     */
    public function approve(
        string $submissionId,
        string $performedByType,
        string $performedById,
        ?string $note = null,
    ): array {
        [$submission, $event, $occurrence] = $this->lockedSubmission($submissionId);

        return OwnerContext::withOwner($event->owner, function () use ($submission, $event, $occurrence, $performedByType, $performedById, $note): array {
            $this->assertPendingForApprovedParent($submission, $event, $occurrence);

            if ($submission->submitter_type === $performedByType
                && (string) $submission->submitter_id === $performedById) {
                throw new AuthorizationException(__('A different reviewer must approve this update.'));
            }

            $change = data_get($submission->submission_data, 'schedule_change');

            if (is_array($change)) {
                $this->applyScheduleChange($event, $occurrence, $change);
            } else {
                if ((string) $occurrence->status !== EventOccurrence::DRAFT) {
                    throw ValidationException::withMessages([
                        'submission' => __('This occurrence is no longer awaiting review.'),
                    ]);
                }

                $requestedVisibility = data_get(
                    $occurrence->metadata,
                    'public_submission.requested_visibility',
                    $event->visibility instanceof \BackedEnum ? $event->visibility->value : (string) $event->visibility,
                );
                $visibility = in_array($requestedVisibility, [Event::PUBLIC, Event::UNLISTED, Event::PRIVATE], true)
                    ? $requestedVisibility
                    : Event::PUBLIC;

                $occurrence->status->transitionTo(Scheduled::class);
                if (! $occurrence->forceFill(['visibility' => $visibility])->save()) {
                    throw new \RuntimeException('Occurrence approval save was vetoed.');
                }

                if ($event->occurrences()->whereState('status', Scheduled::class)->count() > 1) {
                    if (! $event->forceFill(['schedule_kind' => ScheduleKind::CustomChain])->save()) {
                        throw new \RuntimeException('Event schedule change was vetoed.');
                    }
                }
            }

            $submission->status->transitionTo(SubmissionApproved::class);
            if (! $submission->forceFill([
                'reviewed_at' => now(),
                'review_notes' => $note,
            ])->save()) {
                throw new \RuntimeException('Occurrence submission review save was vetoed.');
            }

            $this->recordReview(
                $submission,
                $event,
                $occurrence,
                $performedByType,
                $performedById,
                'occurrence_approved',
                $note,
            );

            return $this->result($submission, $event, $occurrence);
        });
    }

    /**
     * @return array{event_id: string, submission_id: string, occurrence_id: string}
     */
    public function reject(
        string $submissionId,
        string $performedByType,
        string $performedById,
        string $reason,
        string $note,
    ): array {
        [$submission, $event, $occurrence] = $this->lockedSubmission($submissionId);

        return OwnerContext::withOwner($event->owner, function () use ($submission, $event, $occurrence, $performedByType, $performedById, $reason, $note): array {
            $this->assertPendingForApprovedParent($submission, $event, $occurrence);

            if ($submission->submitter_type === $performedByType
                && (string) $submission->submitter_id === $performedById) {
                throw new AuthorizationException(__('A different reviewer must reject this update.'));
            }

            if (! is_array(data_get($submission->submission_data, 'schedule_change'))) {
                if ((string) $occurrence->status !== EventOccurrence::DRAFT) {
                    throw ValidationException::withMessages([
                        'submission' => __('This occurrence is no longer awaiting review.'),
                    ]);
                }

                $occurrence->status->transitionTo(Archived::class);
                if (! $occurrence->forceFill(['status_reason' => $note])->save()) {
                    throw new \RuntimeException('Occurrence rejection save was vetoed.');
                }
            }

            $submission->status->transitionTo(SubmissionRejected::class);
            if (! $submission->forceFill([
                'reviewed_at' => now(),
                'review_reason' => $reason,
                'review_notes' => $note,
            ])->save()) {
                throw new \RuntimeException('Occurrence submission review save was vetoed.');
            }

            $this->recordReview(
                $submission,
                $event,
                $occurrence,
                $performedByType,
                $performedById,
                'occurrence_rejected',
                $note,
                $reason,
            );

            return $this->result($submission, $event, $occurrence);
        });
    }

    /** @param array<string, mixed> $change */
    private function applyScheduleChange(Event $event, EventOccurrence $occurrence, array $change): void
    {
        $values = $change['values'] ?? null;
        $kind = $change['kind'] ?? null;
        $sessionId = $change['session_id'] ?? null;

        if (! is_array($values) || ! in_array($kind, ['occurrence', 'session'], true)
            || (string) $occurrence->status !== EventOccurrence::SCHEDULED) {
            throw ValidationException::withMessages(['submission' => __('This schedule change cannot be applied.')]);
        }

        $target = $kind === 'occurrence' ? $occurrence : null;

        if ($kind === 'session' && is_string($sessionId)) {
            $target = $occurrence->sessions()->whereKey($sessionId)->lockForUpdate()->firstOrFail();
        }

        if ($target !== null && Arr::only($target->getRawOriginal(), array_keys($values)) != ($change['original'] ?? null)) {
            throw ValidationException::withMessages([
                'submission' => __('The schedule changed after this request was submitted. Ask the contributor to submit it again.'),
            ]);
        }

        if ($kind === 'occurrence') {
            $this->guard->duringTitleReview((string) $occurrence->getKey(), fn () => $this->saveOccurrence->handle($event, $values, (string) $occurrence->getKey()));

            return;
        }

        if (is_string($sessionId)) {
            $this->guard->duringTitleReview($sessionId, fn () => $this->saveSession->handle($event, (string) $occurrence->getKey(), $values, $sessionId));

            return;
        }

        if ($sessionId === null) {
            $values['visibility'] = (string) $occurrence->visibility;
            $values['delivery_mode'] = (string) $occurrence->delivery_mode;
        }

        $this->saveSession->handle($event, (string) $occurrence->getKey(), $values);
    }

    /**
     * @return array{PackageEventSubmission, Event, EventOccurrence}
     */
    private function lockedSubmission(string $submissionId): array
    {
        if (! Str::isUuid($submissionId)) {
            throw ValidationException::withMessages(['submission' => __('This submission is no longer available.')]);
        }

        $eventId = DB::table(EventModel::new('event_submission')->getTable())
            ->where('id', $submissionId)
            ->whereNotNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->value('event_id');

        if (! is_string($eventId) || ! Str::isUuid($eventId)) {
            throw ValidationException::withMessages(['submission' => __('This submission is no longer available.')]);
        }

        $event = Event::query()->withoutOwnerScope()->whereKey($eventId)->lockForUpdate()->first();

        if (! $event instanceof Event) {
            throw ValidationException::withMessages(['submission' => __('The event occurrence for this submission is no longer available.')]);
        }

        return OwnerContext::withOwner($event->owner, function () use ($event, $submissionId): array {
            $submission = EventModel::query('event_submission')
                ->whereKey($submissionId)
                ->where('event_id', $event->getKey())
                ->lockForUpdate()
                ->first();

            if (! $submission instanceof PackageEventSubmission) {
                throw ValidationException::withMessages(['submission' => __('This submission is no longer available.')]);
            }

            $occurrence = $event->occurrences()->whereKey($submission->event_occurrence_id)->lockForUpdate()->first();

            if (! $occurrence instanceof EventOccurrence) {
                throw ValidationException::withMessages(['submission' => __('The event occurrence for this submission is no longer available.')]);
            }

            return [$submission, $event, $occurrence];
        });
    }

    private function assertPendingForApprovedParent(
        PackageEventSubmission $submission,
        Event $event,
        EventOccurrence $occurrence,
    ): void {
        if (
            (string) $submission->status !== SubmissionPending::name()
            || $submission->event_session_id !== null
            || (string) $occurrence->event_id !== (string) $event->getKey()
            || (string) $event->status !== 'approved'
        ) {
            throw ValidationException::withMessages([
                'submission' => __('This submission is not awaiting occurrence review.'),
            ]);
        }
    }

    private function recordReview(
        PackageEventSubmission $submission,
        Event $event,
        EventOccurrence $occurrence,
        string $performedByType,
        string $performedById,
        string $action,
        ?string $note,
        ?string $reason = null,
    ): void {
        $log = EventSubmissionLog::query()->create([
            'event_submission_id' => $submission->getKey(),
            'action' => $action,
            'performed_by_type' => $performedByType,
            'performed_by_id' => $performedById,
            'notes' => $note,
            'metadata' => array_filter([
                'event_id' => (string) $event->getKey(),
                'event_occurrence_id' => (string) $occurrence->getKey(),
                'reason_code' => $reason,
            ], static fn (mixed $value): bool => $value !== null),
        ]);

        if (! $log->exists) {
            throw new \RuntimeException('Occurrence review log was vetoed.');
        }
    }

    /**
     * @return array{event_id: string, submission_id: string, occurrence_id: string}
     */
    private function result(PackageEventSubmission $submission, Event $event, EventOccurrence $occurrence): array
    {
        return [
            'event_id' => (string) $event->getKey(),
            'submission_id' => (string) $submission->getKey(),
            'occurrence_id' => (string) $occurrence->getKey(),
        ];
    }
}
