<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use App\Features\Events\Api\AdminEventWriter;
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

    public function save(array $data, string $actorId, ?string $eventId = null): string
    {
        $creating = $eventId === null;

        if (! $creating) {
            $actor = User::query()->findOrFail($actorId);

            return DB::transaction(function () use ($data, $actor, $eventId): string {
                $event = Event::query()->withoutOwnerScope()->whereKey($eventId)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor)->authorize('update', $event);

                $payload = $this->changePayload->build($event, $data);
                $preview = $this->changeCoordinator->preview($event, $payload);

                if ($preview->decision->requiresReview() || $preview->decision->blocksInPlace()) {
                    throw new EventChangeReviewRequiredException($preview);
                }

                $before = $this->changeCoordinator->prepare($event, $actor);
                $result = $this->authoring->saveAdminEvent($data, $eventId);
                $event->refresh();

                $this->changeCoordinator->complete(
                    $event,
                    $before,
                    $actor,
                    confirmed: false,
                );

                return $result->eventId;
            });
        }

        $result = $this->authoring->saveAdminEvent($data, null);

        if ($result->requestedStatus === 'pending') {
            $this->moderation->submitForModeration($result->eventId);
        }

        if ($result->requestedStatus === 'approved') {
            $this->moderation->submitForModeration($result->eventId);
            $this->moderation->approve($result->eventId, $actorId);
        }

        return $result->eventId;
    }
}
