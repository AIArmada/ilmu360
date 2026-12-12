<?php

declare(strict_types=1);

namespace App\Features\Places\Actions\Projection;

use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Events\Api\EventSubmissionOptionsCache;
use App\Features\Places\Api\VenueSearchCache;
use App\Features\Places\Api\VenueWorkflow;
use App\Features\Places\Models\Venue;
use App\Features\SlugRedirects\Api\SlugRedirectCommands;
use App\Platform\Models\Concerns\SyncsCurrentAndPreviousValues;

final readonly class SyncVenueDirectoryEffectsAction
{
    use SyncsCurrentAndPreviousValues;

    public function __construct(
        protected VenueWorkflow $venueWorkflow,
        protected SlugRedirectCommands $slugRedirectCommands,
        protected PublicListingsCacheInvalidator $publicListingsCache,
        protected EventSubmissionOptionsCache $submissionOptionsCache,
        protected VenueSearchCache $venueSearchCache,
    ) {}

    public function saved(Venue $venue): void
    {
        if (! $venue->wasRecentlyCreated && ! $venue->wasChanged()) {
            return;
        }

        $this->invalidateDiscovery();

        if ($venue->wasRecentlyCreated || $venue->wasChanged('name')) {
            $snapshot = clone $venue;
            $venue->getConnection()->afterCommit(function () use ($snapshot): void {
                $this->syncCurrentAndPreviousString(
                    $snapshot->name,
                    $snapshot->wasChanged('name') ? ($snapshot->getPrevious()['name'] ?? null) : null,
                    fn (string $name): bool => $this->venueWorkflow->syncSlugsForName($name),
                );
            });
        }
    }

    public function deleted(Venue $venue): void
    {
        $this->invalidateDiscovery();

        $snapshot = clone $venue;
        $venue->getConnection()->afterCommit(function () use ($snapshot): void {
            $this->slugRedirectCommands->purge($snapshot->getMorphClass(), (string) $snapshot->getKey());
            $this->venueWorkflow->syncSlugsForName($snapshot->name);
        });
    }

    private function invalidateDiscovery(): void
    {
        $this->venueSearchCache->bumpPublicSearchVersion();
        $this->publicListingsCache->bustMajlisListing();
        $this->submissionOptionsCache->invalidate();
    }
}
