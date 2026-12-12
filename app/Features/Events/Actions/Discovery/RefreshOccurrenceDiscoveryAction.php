<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Discovery;

use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Events\Api\ShareCardWarmScheduler;
use App\Features\Institutions\Api\InstitutionListingCacheVersion;
use App\Features\Persons\Api\PersonListingCacheVersion;
use App\Features\References\Api\ReferenceListingCacheVersion;
use Illuminate\Database\Connection;

final readonly class RefreshOccurrenceDiscoveryAction
{
    public function __construct(
        private PublicListingsCacheInvalidator $listings,
        private DiscoveryProjectionSync $projections,
        private SyncEventSearchIndexAction $searchIndex,
        private ShareCardWarmScheduler $cards,
        private InstitutionListingCacheVersion $institutions,
        private PersonListingCacheVersion $persons,
        private ReferenceListingCacheVersion $references,
    ) {}

    public function handle(Connection $connection, string $eventId, bool $prewarm): void
    {
        $this->projections->syncEvent($eventId);
        $this->listings->bustMajlisListing();
        $this->institutions->bump();
        $this->persons->bump();
        $this->references->bump();

        $connection->afterCommit(function () use ($eventId, $prewarm): void {
            $this->searchIndex->handle($eventId);

            if ($prewarm) {
                $this->cards->prewarmForEvent($eventId);
            }
        });
    }
}
