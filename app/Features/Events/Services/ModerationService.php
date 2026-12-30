<?php

namespace App\Features\Events\Services;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\States\EventStatus\Approved;
use App\Features\Events\States\EventStatus\Cancelled;
use App\Features\Events\States\EventStatus\Draft;
use App\Features\Events\States\EventStatus\NeedsChanges;
use App\Features\Events\States\EventStatus\Pending;
use App\Features\Events\States\EventStatus\Rejected;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeReversals;
use App\Models\User;
use App\Shared\Signals\SignalRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moderation Service per documentation B4 and B4a.
 *
 * Every transition locks the canonical event row inside an explicit-global
 * owner context, so concurrent moderator clicks cannot double-transition a
 * record and owner-scoped models always resolve.
 */
class ModerationService
{
    public function __construct(
        private readonly ShareOutcomeReversals $reverseShareOutcome,
        private readonly SignalRecorder $signals,
    ) {}

    public function submitForModeration(Event $event): void
    {
        $previousStatus = (string) $event->status;

        $this->transition($event, function (Event $lockedEvent): void {
            $lockedEvent->status->transitionTo(Pending::class);
        });

        $this->recordModerationSignal($event, 'submitted', previousStatus: $previousStatus);
    }

    public function approve(
        Event $event,
        ?User $moderator = null,
        ?string $note = null
    ): void {
        $previousStatus = (string) $event->status;

        $this->transition($event, function (Event $lockedEvent) use ($moderator, $note): void {
            $lockedEvent->status->transitionTo(Approved::class, $moderator, $note);
        });

        $this->recordModerationSignal($event, 'approved', $moderator, $previousStatus, note: $note);
    }

    public function requestChanges(
        Event $event,
        User $moderator,
        string $reasonCode,
        ?string $note = null
    ): void {
        $previousStatus = (string) $event->status;

        $this->transition($event, function (Event $lockedEvent) use ($moderator, $reasonCode, $note): void {
            $lockedEvent->status->transitionTo(NeedsChanges::class, $moderator, $reasonCode, $note);
        });

        $this->recordModerationSignal($event, 'needs_changes_requested', $moderator, $previousStatus, $reasonCode, $note);
    }

    /**
     * Reject an event.
     *
     * Rejection invalidates the event-scope submission outcomes in the
     * same transaction: source qualification is the submission state,
     * and a rejected submission never qualified. Session submissions
     * keep their own scope and are never cascaded from the event.
     */
    public function reject(
        Event $event,
        User $moderator,
        string $reasonCode,
        ?string $note = null
    ): void {
        $previousStatus = (string) $event->status;

        $this->transition($event, function (Event $lockedEvent) use ($moderator, $reasonCode, $note): void {
            $lockedEvent->status->transitionTo(Rejected::class, $moderator, $reasonCode, $note);

            EventSubmission::query()
                ->where('event_id', $lockedEvent->getKey())
                ->whereNull('event_session_id')
                ->lockForUpdate()
                ->pluck('id')
                ->each(function (mixed $submissionId) use ($moderator): void {
                    $this->reverseShareOutcome->reverse(
                        ShareOutcomeBusinessKey::eventSubmission((string) $submissionId),
                        'submission_rejected',
                        (string) $moderator->getKey(),
                    );
                });
        });

        $this->recordModerationSignal($event, 'rejected', $moderator, $previousStatus, $reasonCode, $note);
    }

    /**
     * Cancel an event while keeping it visible to users.
     *
     * Cancellation preserves history — source rows and frozen receipts
     * stay — but the event's participation outcomes no longer qualify:
     * registrations and check-ins reverse inside the canonical status
     * transition (see CancelEvent), cancelling pending effects. Event
     * contributions such as submissions keep their own qualification.
     */
    public function cancel(
        Event $event,
        ?User $moderator = null,
        ?string $note = null
    ): void {
        $previousStatus = (string) $event->status;

        $this->transition($event, function (Event $lockedEvent) use ($moderator, $note): void {
            $lockedEvent->status->transitionTo(Cancelled::class, $moderator, $note);
        });

        $this->recordModerationSignal($event, 'cancelled', $moderator, $previousStatus, note: $note);
    }

    public function reconsider(
        Event $event,
        ?User $moderator = null,
        ?string $note = null
    ): void {
        $previousStatus = (string) $event->status;

        $this->transition($event, function (Event $lockedEvent) use ($moderator, $note): void {
            $lockedEvent->status->transitionTo(Pending::class, $moderator, $note);
        });

        $this->recordModerationSignal($event, 'reconsidered', $moderator, $previousStatus, note: $note);
    }

    public function revertToDraft(
        Event $event,
        ?User $moderator = null,
        ?string $note = null
    ): void {
        $previousStatus = (string) $event->status;

        $this->transition($event, function (Event $lockedEvent) use ($moderator, $note): void {
            $lockedEvent->status->transitionTo(Draft::class, $moderator, $note);
        });

        $this->recordModerationSignal($event, 'reverted_to_draft', $moderator, $previousStatus, note: $note);
    }

    public function remoderate(
        Event $event,
        ?User $moderator = null,
        ?string $note = null,
        ?string $reasonCode = null,
    ): void {
        $previousStatus = (string) $event->status;

        $this->transition($event, function (Event $lockedEvent) use ($moderator, $note, $reasonCode): void {
            $lockedEvent->status->transitionTo(Pending::class, $moderator, $note, $reasonCode);
        });

        $this->recordModerationSignal($event, 'remoderated', $moderator, $previousStatus, $reasonCode, $note);
    }

    /**
     * @param  callable(Event): void  $transition
     */
    private function transition(Event $event, callable $transition): void
    {
        OwnerContext::withOwner(null, function () use ($event, $transition): void {
            DB::transaction(function () use ($event, $transition): void {
                $lockedEvent = Event::query()
                    ->withoutOwnerScope()
                    ->whereKey($event->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedEvent->hasFinalizedReplacement()) {
                    throw ValidationException::withMessages([
                        'event' => __('This event has been replaced. Moderate the replacement instead.'),
                    ]);
                }

                $protection = app(EventExposureProtection::class);
                $protection->ensureBaseline($lockedEvent);

                $transition($lockedEvent);

                $lockedEvent->refresh();
                $protection->ensureBaseline($lockedEvent);
            });
        });

        $event->refresh();
    }

    private function recordModerationSignal(
        Event $event,
        string $action,
        ?User $moderator = null,
        ?string $previousStatus = null,
        ?string $reasonCode = null,
        ?string $note = null,
    ): void {
        $this->signals->record(
            eventName: 'moderation.event.'.$action,
            eventCategory: 'moderation',
            actorId: $moderator instanceof User ? (string) $moderator->getKey() : null,
            properties: [
                'event_id' => (string) $event->getKey(),
                'moderation_action' => $action,
                'previous_status' => $previousStatus,
                'current_status' => (string) $event->status,
                'reason_code' => $reasonCode,
                'has_note' => filled($note),
            ],
            request: request(),
        );
    }
}
