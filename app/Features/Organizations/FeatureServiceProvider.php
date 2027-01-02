<?php

declare(strict_types=1);

namespace App\Features\Organizations;

use AIArmada\Organizations\Resolvers\RequestCurrentOrganizationResolver;
use App\Features\Organizations\Actions\CreateOrganizationEventAction;
use App\Features\Organizations\Api\OrganizationAccess;
use App\Features\Organizations\Api\OrganizationCommands;
use App\Features\Organizations\Api\OrganizationEventCreator;
use App\Features\Organizations\Api\OrganizationWorkspace;
use App\Features\Organizations\Contributors\OrganizationAccountLifecycleContributor;
use App\Features\Organizations\EntryPoints\Filament\Urus\Pages\OrganizationWorkspace as OrganizationWorkspacePage;
use App\Features\Organizations\EntryPoints\Filament\Urus\Resources\Organizations\OrganizationResource as UrusOrganizationResource;
use App\Features\Organizations\Services\OrganizationAccessService;
use App\Features\Organizations\Services\OrganizationCommandsService;
use App\Features\Organizations\Services\OrganizationWorkspaceService;
use App\Platform\Admin\FilamentPageRegistry;
use App\Platform\Admin\FilamentResourceRegistry;
use App\Platform\FeatureModule;
use App\Shared\Auth\AccountLifecycleContributor;

final class FeatureServiceProvider extends FeatureModule
{
    public function register(): void
    {
        $this->app->bind(OrganizationAccess::class, OrganizationAccessService::class);
        $this->app->bind(OrganizationWorkspace::class, OrganizationWorkspaceService::class);
        $this->app->bind(OrganizationCommands::class, OrganizationCommandsService::class);
        $this->app->bind(OrganizationEventCreator::class, CreateOrganizationEventAction::class);
        $this->app->tag([OrganizationAccountLifecycleContributor::class], AccountLifecycleContributor::TAG);
        $this->app->make(FilamentPageRegistry::class)->register(OrganizationWorkspacePage::class, FilamentPageRegistry::PANEL_URUS);
        $this->app->make(FilamentResourceRegistry::class)->register(UrusOrganizationResource::class, FilamentResourceRegistry::PANEL_URUS);
        config(['organizations.resolver' => RequestCurrentOrganizationResolver::class]);
    }
}
