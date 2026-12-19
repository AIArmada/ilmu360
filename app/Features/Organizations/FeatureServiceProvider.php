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
use App\Features\Organizations\Services\OrganizationAccessService;
use App\Features\Organizations\Services\OrganizationCommandsService;
use App\Features\Organizations\Services\OrganizationWorkspaceService;
use App\Platform\FeatureModule;
use App\Shared\Auth\AccountLifecycleContributor;

/**
 * Organizations owns organization behaviour while package migrations and
 * models remain canonical.
 *
 * O1 moved current-organization resolution and access here; O2 moved workspace
 * composition, command adapters, API transport and the `/organisasi` route
 * registrations. The package organization tables stay canonical: the feature
 * manifest deliberately claims no tables, and vendor Filament organization
 * resources remain vendor-owned and read-only to this feature.
 *
 * Deliberate product hold: organization-only membership does not grant Ahli
 * panel or member MCP access. Panel/MCP access still requires an Institution,
 * Person, Reference or Event subject membership; do not widen
 * `User::hasAhliPanelAccess()` without a product decision.
 */
final class FeatureServiceProvider extends FeatureModule
{
    public function register(): void
    {
        $this->app->bind(OrganizationAccess::class, OrganizationAccessService::class);
        $this->app->bind(OrganizationWorkspace::class, OrganizationWorkspaceService::class);
        $this->app->bind(OrganizationCommands::class, OrganizationCommandsService::class);
        $this->app->bind(OrganizationEventCreator::class, CreateOrganizationEventAction::class);
        $this->app->tag([OrganizationAccountLifecycleContributor::class], AccountLifecycleContributor::TAG);
        config(['organizations.resolver' => RequestCurrentOrganizationResolver::class]);
    }
}
