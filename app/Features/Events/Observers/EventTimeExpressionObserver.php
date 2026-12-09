<?php

declare(strict_types=1);

namespace App\Features\Events\Observers;

use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Events\Actions\Discovery\SyncEventSearchIndexAction;

final readonly class EventTimeExpressionObserver
{
    public function __construct(
        private SyncEventSearchIndexAction $searchIndex,
        private PublicListingsCacheInvalidator $publicListingsCache,
        private DiscoveryProjectionSync $projections,
    ) {}

    public function saved(EventTimeExpression $expression): void
    {
        if ($expression->wasRecentlyCreated || $expression->wasChanged()) {
            $this->refresh($expression);
        }
    }

    public function deleted(EventTimeExpression $expression): void
    {
        $this->refresh($expression);
    }

    private function refresh(EventTimeExpression $expression): void
    {
        $this->publicListingsCache->bustMajlisListing();
        $eventId = (string) $expression->event_id;
        $this->projections->syncEvent($eventId);
        $expression->getConnection()->afterCommit(fn () => $this->searchIndex->handle($eventId));
    }
}
