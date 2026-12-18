<?php

declare(strict_types=1);

namespace App\Features\Persons;

use AIArmada\Persons\Features\Affiliations\Models\Affiliation;
use AIArmada\Persons\Features\Identity\Models\PersonName;
use AIArmada\Persons\Features\Titles\Models\Title;
use AIArmada\Persons\Features\Titles\Models\TitleAssignment;
use AIArmada\Persons\Features\Titles\Models\TitleCategory;
use AIArmada\Signals\Features\Ingestion\Api\EventCatalog;
use App\Features\Persons\Actions\ChangePersonMemberRoleAction;
use App\Features\Persons\Actions\PersonSubmissionAccessAction;
use App\Features\Persons\Actions\PruneOrphanedPersonsAction;
use App\Features\Persons\Api\ContributionProjection;
use App\Features\Persons\Api\Filament\PersonQuickAdd;
use App\Features\Persons\Api\PersonAuthoringCandidates;
use App\Features\Persons\Api\PersonCards;
use App\Features\Persons\Api\PersonCatalog;
use App\Features\Persons\Api\PersonHomepageStats;
use App\Features\Persons\Api\PersonListingCacheVersion;
use App\Features\Persons\Api\PersonLookup;
use App\Features\Persons\Api\PersonMemberRoleChanges;
use App\Features\Persons\Api\PersonSearch;
use App\Features\Persons\Api\PersonSearchCache;
use App\Features\Persons\Api\PersonSearchMaintenance;
use App\Features\Persons\Api\PersonSubmissionAccess;
use App\Features\Persons\Api\PersonSubmissionOptionsCache;
use App\Features\Persons\Api\PersonWorkflow;
use App\Features\Persons\Api\PruneOrphanedPersons;
use App\Features\Persons\EntryPoints\Admin\Member\PersonMemberResourceHooks;
use App\Features\Persons\EntryPoints\Admin\Resources\PersonAdminHooks;
use App\Features\Persons\EntryPoints\Admin\Resources\PersonMutationHooks;
use App\Features\Persons\EntryPoints\Api\Admin\PersonResourceDefinition;
use App\Features\Persons\EntryPoints\Api\Member\PersonResourceDefinition as PersonMemberResourceDefinition;
use App\Features\Persons\EntryPoints\Filament\Ahli\Resources\Persons\PersonResource as AhliPersonResource;
use App\Features\Persons\EntryPoints\Filament\Forms\PersonFormSchema;
use App\Features\Persons\EntryPoints\Filament\Resources\Persons\PersonResource;
use App\Features\Persons\EntryPoints\Filament\Stats\PendingPersonsStat;
use App\Features\Persons\EntryPoints\Sitemap\PersonSitemapUrls;
use App\Features\Persons\Listeners\PersonMediaCacheListener;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Observers\PersonLifecycleObserver;
use App\Features\Persons\Observers\PersonNameObserver;
use App\Features\Persons\Observers\PersonObserver;
use App\Features\Persons\Observers\PersonTitleObserver;
use App\Features\Persons\Observers\TitleCategoryObserver;
use App\Features\Persons\Persistence\PersonHomepageStatsCacheStore;
use App\Features\Persons\Persistence\PersonListingCacheVersionStore;
use App\Features\Persons\Persistence\PersonSearchCacheStore;
use App\Features\Persons\Persistence\PersonSubmissionOptionsCacheStore;
use App\Features\Persons\Queries\EloquentPersonAuthoringCandidates;
use App\Features\Persons\Queries\EloquentPersonLookup;
use App\Features\Persons\Queries\PersonCardsQuery;
use App\Features\Persons\Queries\PersonContributionProjection;
use App\Features\Persons\Queries\PersonResourceSearchAdapter;
use App\Features\Persons\Services\EloquentPersonCatalog;
use App\Features\Persons\Services\PersonSearchService;
use App\Features\Persons\Services\PersonWorkflowService;
use App\Features\Persons\Support\Telemetry\PersonsSignalSchemaContributor;
use App\Platform\Admin\FilamentResourceRegistry;
use App\Platform\Api\Admin\AdminMutationHookRegistry;
use App\Platform\Api\Member\MemberResourceHookRegistry;
use App\Platform\Api\Resources\ResourceDefinitionRegistry;
use App\Platform\FeatureModule;
use App\Platform\Media\MediaChangeListener;
use App\Platform\Routing\PublicSlugRegistry;
use App\Platform\Routing\PublicSlugResource;
use App\Platform\Search\ResourceSearchAdapter;
use App\Platform\Search\Typesense\DiscoverySearchOutboxObserver;
use App\Platform\Telemetry\ProductSignalsClientContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

class FeatureServiceProvider extends FeatureModule
{
    public function register(): void
    {
        $this->app->bind(PersonMemberRoleChanges::class, ChangePersonMemberRoleAction::class);
        $this->app->tag([PersonResourceSearchAdapter::class], ResourceSearchAdapter::TAG);
        $this->app->bind(PruneOrphanedPersons::class, PruneOrphanedPersonsAction::class);
        $this->app->bind(PersonCards::class, PersonCardsQuery::class);
        $this->app->bind(PersonSearch::class, PersonSearchService::class);
        $this->app->bind(PersonSearchMaintenance::class, PersonSearchService::class);
        $this->app->bind(ContributionProjection::class, PersonContributionProjection::class);
        $this->app->bind(PersonQuickAdd::class, PersonFormSchema::class);
        $this->app->make(\App\Platform\Api\Admin\AdminResourceHookRegistry::class)->register(new PersonAdminHooks);

        $this->app->bind(PersonCatalog::class, EloquentPersonCatalog::class);
        $this->app->tag([PendingPersonsStat::class], 'admin.stats');

        $this->app->tag([PersonSitemapUrls::class], 'sitemap.urls');

        $this->commands([
            EntryPoints\Console\Commands\IndexPersonsToTypesense::class,
            EntryPoints\Console\Commands\ReindexPersonSearch::class,
        ]);

        $this->app->bind(PersonWorkflow::class, PersonWorkflowService::class);
        $this->app->bind(PersonSearchCache::class, PersonSearchCacheStore::class);
        $this->app->bind(PersonSubmissionOptionsCache::class, PersonSubmissionOptionsCacheStore::class);
        $this->app->bind(PersonSubmissionAccess::class, PersonSubmissionAccessAction::class);
        $this->app->bind(PersonLookup::class, EloquentPersonLookup::class);
        $this->app->bind(PersonAuthoringCandidates::class, EloquentPersonAuthoringCandidates::class);
        $this->app->bind(PersonHomepageStats::class, PersonHomepageStatsCacheStore::class);
        $this->app->bind(PersonListingCacheVersion::class, PersonListingCacheVersionStore::class);
        $this->app->tag([PersonMediaCacheListener::class], MediaChangeListener::TAG);

        $resources = $this->app->make(FilamentResourceRegistry::class);
        $resources->register(PersonResource::class, FilamentResourceRegistry::PANEL_ADMIN);
        $resources->register(AhliPersonResource::class, FilamentResourceRegistry::PANEL_AHLI);
    }

    public function boot(): void
    {
        Relation::morphMap([
            'person' => Person::class,
            'person_name' => PersonName::class,
            'affiliation' => Affiliation::class,
        ]);

        Person::observe(PersonLifecycleObserver::class);
        Person::observe(PersonObserver::class);
        PersonName::observe(PersonNameObserver::class);
        Title::observe(PersonTitleObserver::class);
        TitleAssignment::observe(PersonTitleObserver::class);
        $discoverySearchObserver = $this->app->make(DiscoverySearchOutboxObserver::class);
        Person::saved(static fn (Model $model) => $discoverySearchObserver->saved($model));
        Person::deleted(static fn (Model $model) => $discoverySearchObserver->deleted($model));
        PersonName::saved(static fn (Model $model) => $discoverySearchObserver->handlePersonChild($model));
        PersonName::deleted(static fn (Model $model) => $discoverySearchObserver->handlePersonChild($model));
        TitleAssignment::saved(static fn (Model $model) => $discoverySearchObserver->handlePersonChild($model));
        TitleAssignment::deleted(static fn (Model $model) => $discoverySearchObserver->handlePersonChild($model));

        if ((bool) config('discovery.typesense.outbox_enabled', false)) {
            Person::disableSearchSyncing();
        }

        TitleCategory::observe(TitleCategoryObserver::class);

        $memberRegistry = $this->app->make(ResourceDefinitionRegistry::class);
        $memberDefinition = $this->app->make(PersonMemberResourceDefinition::class);
        $memberRegistry->register($memberDefinition);
        $memberRegistry->registerWriter($memberDefinition);

        $this->app->make(ResourceDefinitionRegistry::class)->register($this->app->make(PersonResourceDefinition::class));
        $this->app->make(EventCatalog::class)->register('ilmu360.persons', ['trusted'], (new PersonsSignalSchemaContributor)->schemas(), ProductSignalsClientContext::catalogProperties());

        parent::boot();

        $this->app->make(PublicSlugRegistry::class)->register(new PublicSlugResource(
            parameter: 'person',
            routeName: 'persons.show',
            modelClass: Person::class,
            searchColumns: ['name', 'slug'],
            labelAttribute: 'formatted_name',
        ));

        $this->app->make(MemberResourceHookRegistry::class)->register($this->app->make(PersonMemberResourceHooks::class));

        $this->app->make(AdminMutationHookRegistry::class)->register($this->app->make(PersonMutationHooks::class));
    }
}
