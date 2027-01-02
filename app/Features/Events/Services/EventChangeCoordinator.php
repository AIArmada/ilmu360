<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use App\Features\Events\Actions\Changes\PreviewEventChangeAction;
use App\Features\Events\Actions\Discovery\SyncEventSearchIndexAction;
use App\Features\Events\Api\Data\EventChangeAssessment;
use App\Features\Events\Api\Data\EventChangeConfirmation;
use App\Features\Events\Api\Data\EventCommitmentSnapshot;
use App\Features\Events\Api\Enums\EventChangeDecision;
use App\Features\Events\Api\EventAuthoring;
use App\Features\Events\Exceptions\EventChangeReviewRequiredException;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeNoticeDelivery;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class EventChangeCoordinator
{
    public function __construct(
        private PreviewEventChangeAction $previewAction,
        private PackageEventChangeGuard $guard,
        private CaptureEventCommitmentSnapshot $capture,
        private EventExposureProtection $protection,
        private EventChangePolicy $policy,
        private ResolveEventChangeAudience $audience,
        private EventAuthoring $authoring,
        private EventChangeNoticeOutbox $noticeOutbox,
    ) {}

    /**
     * @param  array<string, mixed>  $changes
     */
    public function preview(Event $event, array $changes): EventChangeAssessment
    {
        return $this->previewAction->handle($event, $changes);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function applyContribution(Event $event, array $changes, User $actor, EventChangeConfirmation $confirmation): void
    {
        DB::transaction(function () use ($event, $changes, $actor, $confirmation): void {
            $lockedEvent = Event::query()->withoutOwnerScope()->whereKey($event->getKey())->lockForUpdate()->firstOrFail();
            $preview = $this->preview($lockedEvent, $changes);
            $this->assertAllowed($preview, $confirmation->confirmed);

            if (($preview->decision === EventChangeDecision::ClarificationRequired && $confirmation->resolution !== 'same_event')
                || ($confirmation->reviewedDiff !== null && $confirmation->reviewedDiff !== $preview->diff)) {
                throw new EventChangeReviewRequiredException($preview);
            }

            if ($preview->requiresReview()) {
                Gate::forUser($actor)->authorize('publishChange', $lockedEvent);
            }

            $before = $this->prepare($lockedEvent, $actor);
            $this->guard->duringReviewedChange($lockedEvent, fn () => $this->authoring->applyContributionUpdate((string) $lockedEvent->getKey(), $changes));
            $this->complete(
                $lockedEvent->refresh(),
                $before,
                $actor,
                publicMessage: $confirmation->publicMessage,
                internalNote: $confirmation->internalNote,
                notify: $confirmation->notify,
                confirmed: $confirmation->confirmed && $preview->requiresReview(),
                reviewedDecision: $preview->decision,
            );
        });
    }

    public function prepare(Event $event, ?User $actor = null): EventCommitmentSnapshot
    {
        $baseline = $this->protection->ensureBaseline($event, $actor);

        return $this->capture->capture(
            $event,
            $baseline,
            $baseline instanceof EventCommitmentSnapshot,
        );
    }

    public function assertAllowed(EventChangeAssessment $assessment, bool $confirmed = false): void
    {
        if ($assessment->decision === EventChangeDecision::Unchanged
            || $assessment->decision === EventChangeDecision::Silent) {
            return;
        }

        if ($assessment->decision->blocksInPlace()) {
            throw new EventChangeReviewRequiredException($assessment);
        }

        if (! $confirmed) {
            throw new EventChangeReviewRequiredException($assessment);
        }
    }

    public function assessPersisted(Event $event, EventCommitmentSnapshot $before, EventCommitmentSnapshot $after): EventChangeAssessment
    {
        return $this->policy->assess($before, $after, $this->audience->resolve($event));
    }

    public function complete(
        Event $event,
        EventCommitmentSnapshot $before,
        User $actor,
        ?string $publicMessage = null,
        ?string $internalNote = null,
        bool $notify = true,
        bool $confirmed = false,
        ?EventChangeDecision $reviewedDecision = null,
    ): ?string {
        $after = $this->prepare($event, $actor);
        $assessment = $this->assessPersisted($event, $before, $after);

        if ($assessment->decision === EventChangeDecision::Unchanged) {
            return null;
        }

        if ($assessment->decision === EventChangeDecision::Silent && ! $assessment->protected) {
            return null;
        }

        $this->assertAllowed($assessment, $confirmed);

        if ($assessment->decision === EventChangeDecision::Silent) {
            return null;
        }

        if ($reviewedDecision !== $assessment->decision) {
            throw new EventChangeReviewRequiredException($assessment);
        }

        Gate::forUser($actor)->authorize('publishChange', $event);

        $message = trim($publicMessage ?? '');
        $message = $message !== '' ? $message : $assessment->recommendedMessage;
        $now = now();

        $announcementId = $this->authoring->createChangeAnnouncement([
            'event_id' => (string) $event->getKey(),
            'replacement_event_id' => null,
            'created_by_type' => $actor->getMorphClass(),
            'created_by_id' => (string) $actor->getKey(),
            'update_type' => $assessment->changeType->value,
            'severity' => $assessment->severity->value,
            'message' => $message,
            'title' => mb_substr($message, 0, 255),
            'notes' => $internalNote,
            'metadata' => [
                'changed_fields' => $assessment->changedFields,
                'before_snapshot' => $before->toArray(),
                'after_snapshot' => $after->toArray(),
                'assessment' => $assessment->toArray(),
            ],
            'published_at' => $now->toDateTimeString(),
            'visibility' => 'public',
        ]);

        $eventId = (string) $event->getKey();

        DB::afterCommit(static fn () => app(SyncEventSearchIndexAction::class)->handle($eventId));

        if ($notify) {
            $deliveryId = $this->noticeOutbox->schedule(
                announcementId: $announcementId,
                eventId: $eventId,
                ownerType: $event->owner_type,
                ownerId: $event->owner_id,
                kind: EventChangeNoticeDelivery::KIND_ANNOUNCEMENT,
            );
            $this->noticeOutbox->dispatchAfterCommit($deliveryId);
        }

        return $announcementId;
    }
}
