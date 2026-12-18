<?php

declare(strict_types=1);

namespace App\Features\Places;

use App\Features\Places\Actions\PruneOrphanedVenuesAction;
use App\Features\Places\Api\Filament\VenueQuickAdd;
use App\Features\Places\Api\InstitutionSpaceLinks;
use App\Features\Places\Api\PlaceCatalog;
use App\Features\Places\Api\PruneOrphanedVenues;
use App\Features\Places\Api\SpaceEligibility;
use App\Features\Places\Api\SpaceLocation;
use App\Features\Places\Api\SpaceWorkflow;
use App\Features\Places\Api\VenueAuthoringCandidates;
use App\Features\Places\Api\VenueSearch;
use App\Features\Places\Api\VenueSearchCache;
use App\Features\Places\Api\VenueWorkflow;
use App\Features\Places\EntryPoints\Admin\Resources\PlaceMutationHooks;
use App\Features\Places\EntryPoints\Api\Admin\SpaceResourceDefinition;
use App\Features\Places\EntryPoints\Api\Admin\VenueResourceDefinition;
use App\Features\Places\EntryPoints\Filament\Forms\VenueFormSchema;
use App\Features\Places\EntryPoints\Filament\Resources\Spaces\SpaceResource;
use App\Features\Places\EntryPoints\Filament\Resources\Venues\VenueResource;
use App\Features\Places\EntryPoints\Filament\Stats\PendingVenuesStat;
use App\Features\Places\Models\Space;
use App\Features\Places\Models\Venue;
use App\Features\Places\Observers\SpaceInstitutionLinkCleanupObserver;
use App\Features\Places\Observers\VenueInstitutionLinkCleanupObserver;
use App\Features\Places\Observers\VenueObserver;
use App\Features\Places\Persistence\VenueSearchCacheStore;
use App\Features\Places\Queries\EloquentVenueAuthoringCandidates;
use App\Features\Places\Services\EloquentPlaceCatalog;
use App\Features\Places\Services\InstitutionSpaceLinkService;
use App\Features\Places\Services\SpaceEligibilityService;
use App\Features\Places\Services\SpaceLocationResolver;
use App\Features\Places\Services\SpaceWorkflowService;
use App\Features\Places\Services\VenueSearchService;
use App\Features\Places\Services\VenueWorkflowService;
use App\Platform\Admin\FilamentResourceRegistry;
use App\Platform\Api\Admin\AdminMutationHookRegistry;
use App\Platform\Api\Resources\ResourceDefinitionRegistry;
use App\Platform\FeatureModule;
use App\Platform\Routing\PublicSlugRegistry;
use App\Platform\Routing\PublicSlugResource;
use App\Platform\Search\Typesense\DiscoverySearchOutboxObserver;
use App\Shared\Submission\SpaceSelectionEligibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

class FeatureServiceProvider extends FeatureModule
{
    public function register(): void
    {
        $this->app->bind(PruneOrphanedVenues::class, PruneOrphanedVenuesAction::class);
        $this->app->bind(SpaceLocation::class, SpaceLocationResolver::class);
        $this->app->bind(VenueQuickAdd::class, VenueFormSchema::class);
        $this->app->bind(PlaceCatalog::class, EloquentPlaceCatalog::class);
        $this->app->tag([PendingVenuesStat::class], 'admin.stats');

        $this->app->bind(InstitutionSpaceLinks::class, InstitutionSpaceLinkService::class);
        $this->app->bind(SpaceEligibility::class, SpaceEligibilityService::class);
        $this->app->bind(SpaceSelectionEligibility::class, SpaceEligibilityService::class);
        $this->app->bind(VenueWorkflow::class, VenueWorkflowService::class);
        $this->app->bind(SpaceWorkflow::class, SpaceWorkflowService::class);
        $this->app->bind(VenueAuthoringCandidates::class, EloquentVenueAuthoringCandidates::class);
        $this->app->bind(VenueSearch::class, VenueSearchService::class);
        $this->app->bind(VenueSearchCache::class, VenueSearchCacheStore::class);

        $resources = $this->app->make(FilamentResourceRegistry::class);
        $resources->register(SpaceResource::class);
        $resources->register(VenueResource::class);
    }

    public function boot(): void
    {
        Relation::morphMap([
            'space' => Space::class,
            'venue' => Venue::class,
        ]);

        Space::observe(SpaceInstitutionLinkCleanupObserver::class);
        Venue::observe(VenueObserver::class);
        $discoverySearchObserver = $this->app->make(DiscoverySearchOutboxObserver::class);
        Venue::saved(static fn (Model $model) => $discoverySearchObserver->saved($model));
        Venue::deleted(static fn (Model $model) => $discoverySearchObserver->deleted($model));
        \AIArmada\Events\Features\Venues\Models\VenueFacility::saved(static fn (Model $model) => $discoverySearchObserver->handleVenueChild($model));
        \AIArmada\Events\Features\Venues\Models\VenueFacility::deleted(static fn (Model $model) => $discoverySearchObserver->handleVenueChild($model));

        if ((bool) config('discovery.typesense.outbox_enabled', false)) {
            Venue::disableSearchSyncing();
        }

        Venue::observe(VenueInstitutionLinkCleanupObserver::class);

        $this->app->make(ResourceDefinitionRegistry::class)->register($this->app->make(SpaceResourceDefinition::class));
        $this->app->make(ResourceDefinitionRegistry::class)->register($this->app->make(VenueResourceDefinition::class));
        parent::boot();

        $this->app->make(AdminMutationHookRegistry::class)->register($this->app->make(PlaceMutationHooks::class));
        $this->app->make(PublicSlugRegistry::class)->register(new PublicSlugResource(
            parameter: 'venue',
            routeName: 'venues.show',
            modelClass: Venue::class,
            searchColumns: ['name', 'slug'],
            labelAttribute: 'name',
        ));
    }
}
