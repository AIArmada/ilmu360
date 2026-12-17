<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions\Projection;

use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Institutions\Api\InstitutionWorkflow;
use App\Features\Institutions\Models\Institution;
use App\Features\SlugRedirects\Api\SlugRedirectCommands;
use App\Platform\Models\Concerns\SyncsCurrentAndPreviousValues;

final readonly class SyncInstitutionDirectoryEffectsAction
{
    use SyncsCurrentAndPreviousValues;

    public function __construct(
        protected InstitutionWorkflow $institutionWorkflow,
        protected SlugRedirectCommands $slugRedirectCommands,
        private InvalidateInstitutionNameDiscoveryAction $discovery,
        protected PublicListingsCacheInvalidator $publicListingsCache,
    ) {}

    public function saved(Institution $institution): void
    {
        if (! $institution->wasRecentlyCreated && ! $institution->wasChanged()) {
            return;
        }

        $this->discovery->handle();
        $this->publicListingsCache->bustHomepageStats();

        if ($institution->wasRecentlyCreated || $institution->wasChanged('name')) {
            $snapshot = clone $institution;
            $institution->getConnection()->afterCommit(function () use ($snapshot): void {
                $exceptInstitutionId = ! $snapshot->wasRecentlyCreated && $snapshot->wasChanged('slug')
                    ? (string) $snapshot->getKey()
                    : null;

                $this->syncCurrentAndPreviousString(
                    $snapshot->name,
                    $snapshot->wasChanged('name') ? ($snapshot->getPrevious()['name'] ?? null) : null,
                    fn (string $name): bool => $this->institutionWorkflow->syncSlugsForName($name, $exceptInstitutionId),
                );
            });
        }
    }

    public function deleted(Institution $institution): void
    {
        $this->discovery->handle();
        $this->publicListingsCache->bustHomepageStats();

        $snapshot = clone $institution;
        $institution->getConnection()->afterCommit(function () use ($snapshot): void {
            $this->slugRedirectCommands->purge($snapshot->getMorphClass(), (string) $snapshot->getKey());
            $this->institutionWorkflow->syncSlugsForName($snapshot->name);
        });
    }
}
