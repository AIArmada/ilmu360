<?php

declare(strict_types=1);

namespace App\Features\Engagement\Actions;

use AIArmada\Engagement\Contracts\Bookmarkable;
use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use App\Features\Engagement\Api\EngagementShareOutcomes;
use App\Shared\Auth\AccountActor;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class UnsaveEventAction
{
    use AsAction;

    public function __construct(
        private ManageInteractionsAction $engagement,
        private EngagementShareOutcomes $shareOutcomes,
    ) {}

    public function handle(Model&Bookmarkable $event, Model&CanInteract&Authenticatable&AccountActor $user): UnsaveEventResult
    {
        return DB::transaction(function () use ($event, $user): UnsaveEventResult {
            $bookmark = $this->engagement->removeBookmark($user, $event);
            $removed = $bookmark instanceof \AIArmada\Engagement\Features\Interactions\Data\RemovedInteractionData;

            if ($bookmark instanceof \AIArmada\Engagement\Features\Interactions\Data\RemovedInteractionData) {
                $this->shareOutcomes->reverseBookmark(
                    bookmarkId: $bookmark->id,
                    reason: 'save_removed',
                    actor: $user,
                );
            }

            return new UnsaveEventResult(removed: $removed);
        });
    }
}
