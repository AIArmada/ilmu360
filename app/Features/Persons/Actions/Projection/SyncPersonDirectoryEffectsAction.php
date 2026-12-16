<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions\Projection;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\References\Models\ReferenceContributor;
use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Events\Api\EventAuthoring;
use App\Features\Persons\Api\PersonListingCacheVersion;
use App\Features\Persons\Api\PersonWorkflow;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Services\PersonSearchService;
use App\Features\References\Api\ReferenceQueries;
use App\Features\References\Api\ReferenceSearchCache;
use App\Features\References\Api\ReferenceWorkflow;
use App\Features\SlugRedirects\Api\SlugRedirectCommands;
use App\Platform\Models\Concerns\SyncsCurrentAndPreviousValues;

final readonly class SyncPersonDirectoryEffectsAction
{
    use SyncsCurrentAndPreviousValues;

    public function __construct(
        protected EventAuthoring $eventAuthoring,
        protected PersonWorkflow $personWorkflow,
        protected ReferenceWorkflow $referenceWorkflow,
        protected SlugRedirectCommands $slugRedirectCommands,
        protected PersonListingCacheVersion $personCacheVersion,
        protected PublicListingsCacheInvalidator $publicListingsCache,
        protected PersonSearchService $personSearchService,
    ) {}

    public function saved(Person $person): void
    {
        if (! $person->wasRecentlyCreated && ! $person->wasChanged()) {
            return;
        }

        $searchableNameChanged = $person->wasRecentlyCreated || $person->wasChanged([
            'name',
            'middle_name',
            'family_name',
        ]);

        if ($searchableNameChanged) {
            $this->personSearchService->syncPersonRecord($person);
        } elseif ($person->wasChanged(['status', 'speaker_status'])) {
            $this->personSearchService->bustPublicSearchCache();
        }

        if ($searchableNameChanged || $person->wasChanged('status')) {
            app(ReferenceSearchCache::class)->bumpPublicSearchVersion();
        }

        $this->publicListingsCache->bustHomepageStats();
        $this->publicListingsCache->bustMajlisListing();
        $this->personCacheVersion->bump();

        $snapshot = clone $person;
        $person->getConnection()->afterCommit(function () use ($snapshot, $searchableNameChanged): void {
            if ($searchableNameChanged) {
                OwnerContext::withOwner(null, function () use ($snapshot): void {
                    $this->syncCurrentAndPreviousString(
                        $snapshot->name,
                        $snapshot->wasChanged('name') ? ($snapshot->getPrevious()['name'] ?? null) : null,
                        fn (string $name): bool => $this->personWorkflow->syncSlugsForName($name),
                        fn (string $name): bool => $this->eventAuthoring->syncEventSlugsForPersonName($name),
                    );
                });
            }

            if ($snapshot->wasRecentlyCreated || $snapshot->wasChanged(['name', 'middle_name', 'family_name', 'slug', 'status'])) {
                $this->reindexAuthoredReferences($snapshot);
            }
        });
    }

    public function deleted(Person $person): void
    {
        $this->personSearchService->purgePersonRecord($person);
        app(ReferenceSearchCache::class)->bumpPublicSearchVersion();
        $this->publicListingsCache->bustHomepageStats();
        $this->publicListingsCache->bustMajlisListing();
        $this->personCacheVersion->bump();

        $snapshot = clone $person;
        $person->getConnection()->afterCommit(function () use ($snapshot): void {
            $this->slugRedirectCommands->purge($snapshot->getMorphClass(), (string) $snapshot->getKey());
            $this->personWorkflow->syncSlugsForName($snapshot->name);
            $this->eventAuthoring->syncEventSlugsForPersonId((string) $snapshot->getKey());
            $this->eventAuthoring->syncEventSlugsForPersonName($snapshot->name);
        });
    }

    private function reindexAuthoredReferences(Person $person): void
    {
        $referenceIds = ReferenceContributor::query()
            ->where('contributor_type', $person->getMorphClass())
            ->where('contributor_id', $person->getKey())
            ->distinct()
            ->pluck('reference_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        if ($referenceIds === []) {
            return;
        }

        foreach (app(ReferenceQueries::class)->familyRootIds(array_values($referenceIds)) as $rootId) {
            $this->referenceWorkflow->reindexSearchFamily($rootId);
        }
    }
}
