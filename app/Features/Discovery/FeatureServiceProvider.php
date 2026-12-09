<?php

declare(strict_types=1);

namespace App\Features\Discovery;

use App\Features\Discovery\Actions\InvalidateAddressCatalogsAction;
use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Discovery\Api\EventDiscoveryCriteriaBuilder;
use App\Features\Discovery\Api\EventSearchReader;
use App\Features\Discovery\Api\ProjectionScheduleReader;
use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Discovery\Api\SearchFilterCatalog;
use App\Features\Discovery\Api\SearchFilterLabels;
use App\Features\Discovery\Api\SearchFilterNormalizer;
use App\Features\Discovery\Api\SearchFilterRules;
use App\Features\Discovery\Contributors\FrontendManifestContributor;
use App\Features\Discovery\EntryPoints\Console\BackfillDiscoveryProjectionsCommand;
use App\Features\Discovery\EntryPoints\Console\ProcessDiscoveryProjectionOutboxCommand;
use App\Features\Discovery\EntryPoints\Mcp\Tools\MemberFindEventInstitutionsTool;
use App\Features\Discovery\EntryPoints\Mcp\Tools\MemberFindEventSpeakersTool;
use App\Features\Discovery\EntryPoints\Mcp\Tools\MemberGetEventSubmissionOptionsTool;
use App\Features\Discovery\Queries\DatabaseSearchFilterLabels;
use App\Features\Discovery\Services\DiscoveryProjectionSyncService;
use App\Features\Discovery\Services\EventDiscoveryCriteriaFactory;
use App\Features\Discovery\Services\EventSearchFilterCatalog;
use App\Features\Discovery\Services\EventSearchFilterNormalizer;
use App\Features\Discovery\Services\EventSearchFilterRules;
use App\Features\Discovery\Services\EventSearchService;
use App\Features\Discovery\Services\ProjectionScheduleReaderService;
use App\Features\Discovery\Services\PublicListingsCache;
use App\Features\Discovery\Support\Telemetry\DiscoverySignalSchemaContributor;
use App\Platform\Api\Frontend\FrontendFormContractRegistry;
use App\Platform\FeatureModule;
use App\Platform\Mcp\McpSurfaceRegistry;
use App\Platform\Telemetry\SignalSchemaRegistry;
use App\Shared\Contracts\AddressCatalogEffects;

/**
 * Discovery owns the public search-filter normalization, validation and
 * catalog rules, cache invalidation orchestration through its public Api,
 * and the public discovery projection tables maintained by its Actions.
 * Cross-feature model hydration remains a root integration concern until it
 * can be decoupled behind explicit read-side public boundaries.
 */
class FeatureServiceProvider extends FeatureModule
{
    public function register(): void
    {
        $this->app->bind(EventSearchReader::class, EventSearchService::class);
        $this->app->bind(EventDiscoveryCriteriaBuilder::class, EventDiscoveryCriteriaFactory::class);
        $this->app->scoped(SearchFilterLabels::class, DatabaseSearchFilterLabels::class);
        $this->app->bind(AddressCatalogEffects::class, InvalidateAddressCatalogsAction::class);
        $this->app->bind(PublicListingsCacheInvalidator::class, PublicListingsCache::class);
        $this->app->bind(SearchFilterCatalog::class, EventSearchFilterCatalog::class);
        $this->app->bind(SearchFilterNormalizer::class, EventSearchFilterNormalizer::class);
        $this->app->bind(SearchFilterRules::class, EventSearchFilterRules::class);
        $this->app->bind(DiscoveryProjectionSync::class, DiscoveryProjectionSyncService::class);
        $this->app->bind(ProjectionScheduleReader::class, ProjectionScheduleReaderService::class);
    }

    public function boot(): void
    {
        parent::boot();

        $this->commands([ProcessDiscoveryProjectionOutboxCommand::class, BackfillDiscoveryProjectionsCommand::class]);

        $this->app->make(FrontendFormContractRegistry::class)->register(FrontendManifestContributor::class);

        $this->app->make(SignalSchemaRegistry::class)->register(new DiscoverySignalSchemaContributor);

        $surfaces = $this->app->make(McpSurfaceRegistry::class);
        $surfaces->registerMemberTool(MemberFindEventInstitutionsTool::class);
        $surfaces->registerMemberTool(MemberFindEventSpeakersTool::class);
        $surfaces->registerMemberTool(MemberGetEventSubmissionOptionsTool::class);
    }
}
