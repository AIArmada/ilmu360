<?php

declare(strict_types=1);

namespace App\Features\Engagement\Actions;

use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Contracts\Respondable;
use AIArmada\Engagement\Features\Counters\Actions\UpdateEngagementCountersAction;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use App\Features\Engagement\Api\EngagementShareOutcomes;
use App\Shared\Auth\AccountActor;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class RemoveEventGoingAction
{
    use AsAction;

    public function __construct(
        private ManageInteractionsAction $engagement,
        private UpdateEngagementCountersAction $engagementCounter,
        private EngagementShareOutcomes $shareOutcomes,
    ) {}

    /**
     * @return array{deleted: bool, going_count: int}
     */
    public function handle(Model&Respondable $event, Model&CanInteract&Authenticatable&AccountActor $user): array
    {
        return DB::transaction(function () use ($event, $user): array {
            $response = $this->engagement->cancelResponse($user, $event, responseType: 'going');
            $deleted = $response instanceof \AIArmada\Engagement\Features\Interactions\Data\RemovedInteractionData;

            $this->engagementCounter->recalculateResponses($event, 'going');

            if ($response instanceof \AIArmada\Engagement\Features\Interactions\Data\RemovedInteractionData) {
                $this->shareOutcomes->reverseResponse(
                    responseId: $response->id,
                    reason: 'going_removed',
                    actor: $user,
                );
            }

            return [
                'deleted' => $deleted,
                'going_count' => $this->engagementCounter->value($event, 'responses', 'going'),
            ];
        });
    }
}
