<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions\Projection;

use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Institutions\Api\InstitutionListingCacheVersion;
use App\Features\Institutions\Api\InstitutionWorkflow;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Services\InstitutionSearchService;
use App\Features\SlugRedirects\Api\SlugRedirectCommands;
use App\Platform\Models\Concerns\SyncsCurrentAndPreviousValues;

final readonly class SyncInstitutionDirectoryEffectsAction
{
    use SyncsCurrentAndPreviousValues;

    public function __construct(
        protected InstitutionWorkflow $institutionWorkflow,
        protected SlugRedirectCommands $slugRedirectCommands,
        protected InstitutionListingCacheVersion $institutionCacheVersion,
        protected PublicListingsCacheInvalidator $publicListingsCache,
        protected InstitutionSearchService $institutionSearchService,
    ) {}

    public function saved(Institution $institution): void
    {
        if (! $institution->wasRecentlyCreated && ! $institution->wasChanged()) {
            return;
        }

        if ($institution->wasRecentlyCreated || $institution->wasChanged('name')) {
            // A slug explicitly changed in the same save wins over
            // name-derived regeneration for this row; same-name peers still
            // re-stabilize around it.
            $exceptInstitutionId = ! $institution->wasRecentlyCreated && $institution->wasChanged('slug')
                ? (string) $institution->getKey()
                : null;

            $this->syncCurrentAndPreviousString(
                $institution->name,
                $institution->wasChanged('name') ? ($institution->getPrevious()['name'] ?? null) : null,
                fn (string $name): bool => $this->institutionWorkflow->syncSlugsForName($name, $exceptInstitutionId),
            );
        }

        $this->publicListingsCache->bustHomepageStats();
        $this->publicListingsCache->bustMajlisListing();
        $this->institutionCacheVersion->bump();
        $this->institutionSearchService->bustPublicSearchCache();
    }

    public function namesChanged(): void
    {
        $this->institutionSearchService->bustPublicSearchCache();
        $this->institutionCacheVersion->bump();
        $this->publicListingsCache->bustMajlisListing();
    }

    public function deleted(Institution $institution): void
    {
        // Bridge rows are removed synchronously inside Institution::delete();
        // this after-commit observer keeps derived side effects only.
        $this->slugRedirectCommands->purge($institution->getMorphClass(), (string) $institution->getKey());
        $this->institutionWorkflow->syncSlugsForName($institution->name);
        $this->publicListingsCache->bustHomepageStats();
        $this->publicListingsCache->bustMajlisListing();
        $this->institutionCacheVersion->bump();
        $this->institutionSearchService->bustPublicSearchCache();
    }
}
