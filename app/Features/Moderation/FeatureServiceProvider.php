<?php

declare(strict_types=1);

namespace App\Features\Moderation;

use App\Features\Moderation\Api\ModerationActionHistory;
use App\Features\Moderation\Api\RecordModerationAction;
use App\Features\Moderation\Contributors\ModerationAccountLifecycleContributor;
use App\Features\Moderation\Models\ModerationReview;
use App\Features\Moderation\Persistence\ModerationActionStore;
use App\Platform\FeatureModule;
use App\Shared\Auth\AccountLifecycleContributor;
use Illuminate\Database\Eloquent\Relations\Relation;

class FeatureServiceProvider extends FeatureModule
{
    public function register(): void
    {
        $this->app->tag([ModerationAccountLifecycleContributor::class], AccountLifecycleContributor::TAG);
        $this->app->bind(ModerationActionHistory::class, ModerationActionStore::class);
        $this->app->bind(RecordModerationAction::class, ModerationActionStore::class);
    }

    public function boot(): void
    {
        parent::boot();

        Relation::morphMap([
            'moderation_review' => ModerationReview::class,
        ]);
    }
}
