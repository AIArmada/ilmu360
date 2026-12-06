<?php

declare(strict_types=1);

namespace App\Features\SavedSearches;

use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use App\Features\SavedSearches\Actions\CreateSavedSearchWithAttributionAction;
use App\Features\SavedSearches\Actions\DeleteSavedSearchWithAttributionReversalAction;
use App\Features\SavedSearches\Api\CreateSavedSearchWithAttribution;
use App\Features\SavedSearches\Api\DeleteSavedSearchWithAttributionReversal;
use App\Features\SavedSearches\Api\SavedSearchCommands as SavedSearchCommandsContract;
use App\Features\SavedSearches\Api\SavedSearchExecutor;
use App\Features\SavedSearches\Api\SavedSearchReader;
use App\Features\SavedSearches\Api\SavedSearchSnapshot;
use App\Features\SavedSearches\EntryPoints\ApiDocumentation\SavedSearchesRequestExampleContributor;
use App\Features\SavedSearches\Policies\SavedSearchPolicy;
use App\Features\SavedSearches\Queries\DatabaseSavedSearchReader;
use App\Features\SavedSearches\Services\EventSavedSearchExecutor;
use App\Features\SavedSearches\Services\SavedSearchCommands;
use App\Platform\ApiDocumentation\RequestExampleRegistry;
use App\Platform\FeatureModule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

class FeatureServiceProvider extends FeatureModule
{
    public function register(): void
    {
        config()->set('commerce-support.saved_searches.max_per_owner', config('saved-searches.max_per_owner'));
        $this->app->bind(SavedSearchExecutor::class, EventSavedSearchExecutor::class);
        $this->app->bind(SavedSearchReader::class, DatabaseSavedSearchReader::class);
        $this->app->bind(SavedSearchCommandsContract::class, SavedSearchCommands::class);
        $this->app->bind(CreateSavedSearchWithAttribution::class, CreateSavedSearchWithAttributionAction::class);
        $this->app->bind(DeleteSavedSearchWithAttributionReversal::class, DeleteSavedSearchWithAttributionReversalAction::class);
    }

    public function boot(): void
    {
        parent::boot();

        $this->app->make(RequestExampleRegistry::class)->register(new SavedSearchesRequestExampleContributor);

        Gate::policy(SavedSearch::class, SavedSearchPolicy::class);
        Gate::policy(SavedSearchSnapshot::class, SavedSearchPolicy::class);

        Route::bind('savedSearch', static fn (string $id): SavedSearchSnapshot => app(SavedSearchReader::class)->find($id)
            ?? throw (new ModelNotFoundException)->setModel(SavedSearch::class, [$id]));
    }
}
