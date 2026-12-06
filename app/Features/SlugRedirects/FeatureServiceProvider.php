<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects;

use AIArmada\CommerceSupport\Contracts\SlugRedirectRecorder;
use AIArmada\CommerceSupport\Features\SlugRedirects\Api\FirstSlugVisitReader;
use AIArmada\CommerceSupport\Features\SlugRedirects\Models\SlugRedirect;
use App\Features\SlugRedirects\Actions\ResolvePublicSlugAction;
use App\Features\SlugRedirects\Api\PublicSlugLookup;
use App\Features\SlugRedirects\Api\SlugRedirectAdministration;
use App\Features\SlugRedirects\Api\SlugRedirectCommands;
use App\Features\SlugRedirects\Api\SlugRedirectLookup;
use App\Features\SlugRedirects\EntryPoints\Api\Admin\SlugRedirectResourceDefinition;
use App\Features\SlugRedirects\EntryPoints\Filament\Resources\SlugRedirects\SlugRedirectResource;
use App\Features\SlugRedirects\Integration\CanonicalSlugRedirectRecorder;
use App\Features\SlugRedirects\Integration\SignalsFirstSlugVisitReader;
use App\Features\SlugRedirects\Policies\SlugRedirectPolicy;
use App\Features\SlugRedirects\Queries\DatabaseSlugRedirectLookup;
use App\Features\SlugRedirects\Services\SlugRedirectAdministrationService;
use App\Features\SlugRedirects\Services\SlugRedirectCommandsService;
use App\Platform\Admin\FilamentResourceRegistry;
use App\Platform\Api\Resources\ResourceDefinitionRegistry;
use App\Platform\FeatureModule;
use Illuminate\Support\Facades\Gate;

final class FeatureServiceProvider extends FeatureModule
{
    public function register(): void
    {
        $this->app->bind(FirstSlugVisitReader::class, SignalsFirstSlugVisitReader::class);
        $this->app->bind(SlugRedirectCommands::class, SlugRedirectCommandsService::class);
        $this->app->bind(SlugRedirectAdministration::class, SlugRedirectAdministrationService::class);
        $this->app->bind(SlugRedirectLookup::class, DatabaseSlugRedirectLookup::class);
        $this->app->bind(PublicSlugLookup::class, ResolvePublicSlugAction::class);
        $this->app->bind(SlugRedirectRecorder::class, CanonicalSlugRedirectRecorder::class);
        $this->app->make(FilamentResourceRegistry::class)->register(SlugRedirectResource::class);
    }

    public function boot(): void
    {
        $this->app->make(ResourceDefinitionRegistry::class)->register($this->app->make(SlugRedirectResourceDefinition::class));
        parent::boot();

        Gate::policy(SlugRedirect::class, SlugRedirectPolicy::class);
    }
}
