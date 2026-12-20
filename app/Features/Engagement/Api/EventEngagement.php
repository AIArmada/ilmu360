<?php

declare(strict_types=1);

namespace App\Features\Engagement\Api;

interface EventEngagement
{
    public function stateFor(string $accountId, string $eventId): EventEngagementState;

    /**
     * @param  list<string>  $eventIds
     * @return array<string, EventEngagementState>
     */
    public function statesFor(string $accountId, array $eventIds): array;

    /**
     * @return list<string>
     */
    public function savedEventIds(string $accountId): array;

    /**
     * @param  list<string>  $eventIds
     * @return list<string>
     */
    public function savedEventIdsFor(string $accountId, array $eventIds): array;

    /**
     * @return list<string>
     */
    public function goingEventIds(string $accountId): array;

    /**
     * @param  list<string>  $eventIds
     * @return list<string>
     */
    public function goingEventIdsFor(string $accountId, array $eventIds): array;

    public function hasSavedEvent(string $accountId, string $eventId): bool;

    public function isGoingToEvent(string $accountId, string $eventId): bool;
}
