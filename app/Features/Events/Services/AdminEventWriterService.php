<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use App\Features\Events\Api\AdminEventWriter;
use App\Features\Events\Api\Data\EventChangeConfirmation;
use App\Features\Events\Api\Enums\EventChangeDecision;
use App\Features\Events\Api\EventAuthoring;
use App\Features\Events\Api\EventModeration;
use App\Features\Events\Exceptions\EventChangeReviewRequiredException;
use App\Features\Events\Models\Event;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class AdminEventWriterService implements AdminEventWriter
{
    public function __construct(
        private EventAuthoring $authoring,
        private EventModeration $moderation,
        private AdminEventChangePayload $changePayload,
        private EventChangeCoordinator $changeCoordinator,
    ) {}

    public function save(
        array $data,
        string $actorId,
        ?string $eventId = null,
        ?EventChangeConfirmation $changeConfirmation = null,
    ): string {
        $creating = $eventId === null;

        if (! $creating) {
            $actor = User::query()->findOrFail($actorId);

            return DB::transaction(function () use ($data, $actor, $eventId, $changeConfirmation): string {
                $event = Event::query()->withoutOwnerScope()->whereKey($eventId)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor)->authorize('update', $event);

                $payload = $this->changePayload->build($event, $data);
                $preview = $this->changeCoordinator->preview($event, $payload);

                if ($preview->decision->requiresReview() || $preview->decision->blocksInPlace()) {
                    if ($preview->decision->blocksInPlace()
                        || ! $changeConfirmation instanceof EventChangeConfirmation
                        || ! $changeConfirmation->confirmed) {
                        throw new EventChangeReviewRequiredException($preview);
                    }

                    if ($preview->decision === EventChangeDecision::ClarificationRequired
                        && $changeConfirmation->resolution !== 'same_event') {
                        throw new EventChangeReviewRequiredException($preview);
                    }

                    if ($changeConfirmation->reviewedDiff !== null && $changeConfirmation->reviewedDiff !== $preview->diff) {
                        throw new EventChangeReviewRequiredException($preview);
                    }
                }

                $before = $this->changeCoordinator->prepare($event, $actor);
                $result = $this->authoring->saveAdminEvent($data, $eventId);
                $event->refresh();

                $this->changeCoordinator->complete(
                    $event,
                    $before,
                    $actor,
                    publicMessage: $changeConfirmation?->publicMessage,
                    internalNote: $changeConfirmation?->internalNote,
                    notify: $changeConfirmation instanceof EventChangeConfirmation ? $changeConfirmation->notify : true,
                    confirmed: $preview->decision->requiresReview()
                        && $changeConfirmation instanceof EventChangeConfirmation
                        && $changeConfirmation->confirmed,
                    reviewedDecision: $preview->decision,
                );

                return $result->eventId;
            });
        }

        $actor = User::query()->findOrFail($actorId);
        Gate::forUser($actor)->authorize('create', Event::class);

        return DB::transaction(function () use ($data, $actor, $actorId): string {
            $result = $this->authoring->saveAdminEvent($data);

            if ($result->requestedStatus === 'pending') {
                $this->moderation->submitForModeration($result->eventId);
            }

            if ($result->requestedStatus === 'approved') {
                $event = Event::query()->withoutOwnerScope()->findOrFail($result->eventId);
                Gate::forUser($actor)->authorize('moderate', $event);
                $this->moderation->submitForModeration($result->eventId);
                $this->moderation->approve($result->eventId, $actorId);
            }

            return $result->eventId;
        });
    }
}
