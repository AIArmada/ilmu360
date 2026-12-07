<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Events\Api\EventProjections;
use App\Features\Events\Models\Event;

final readonly class SyncPendingEventProjectionsAction
{
    public function __construct(private EventProjections $projections) {}

    public function handle(Event $event): void
    {
        $pending = $event->pendingProjectionWrites();
        $eventId = (string) $event->getKey();

        if ($pending['links'] !== [] || $pending['audiences'] !== [] || $pending['profiles'] !== []) {
            $event->getConnection()->transaction(function () use ($event, $eventId, $pending): void {
                OwnerContext::withOwner($event->getRelationValue('owner'), function () use ($eventId, $pending): void {
                    $this->projections->syncLinks($eventId, $pending['links']);
                    $this->projections->syncAudiences($eventId, $pending['audiences'], $pending['profiles']);
                });
            });
        }

        $event->clearPendingProjectionWrites();
    }
}
