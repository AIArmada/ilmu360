<?php

declare(strict_types=1);

namespace App\Features\Engagement\Actions;

use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Contracts\Respondable;
use AIArmada\Engagement\Features\Counters\Actions\UpdateEngagementCountersAction;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Ticketing\Data\PricingMode;
use App\Features\Engagement\Api\EngagementShareOutcomes;
use App\Features\Registration\Api\AdmissionRegistration;
use App\Features\ShareTracking\Api\Data\ShareSubject;
use App\Shared\Auth\AccountActor;
use App\Shared\ShareTracking\ShareRequestContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class MarkEventGoingAction
{
    use AsAction;

    public function __construct(
        private ManageInteractionsAction $engagement,
        private UpdateEngagementCountersAction $engagementCounter,
        private AdmissionRegistration $admissions,
        private EngagementShareOutcomes $shareOutcomes,
    ) {}

    /**
     * @return array{status: 'created'|'existing', going_count: int, response_created: bool}
     */
    public function handle(Model&Respondable $event, Model&CanInteract&Authenticatable&AccountActor $user, ?Request $request = null): array
    {
        return DB::transaction(function () use ($event, $user, $request): array {
            EventWriteGuard::findOrFail($event, lockForUpdate: true);

            $alreadyGoing = Response::query()
                ->where('respondable_type', $event->getMorphClass())
                ->where('respondable_id', $event->getKey())
                ->forResponder($user)
                ->responseType('going')
                ->active()
                ->exists();

            $result = $this->engagement->responseResult($user, $event, 'going');
            $response = $result->record;

            $responseCreated = $result->created;

            $pricingMode = $event->getAttribute('pricing_mode') instanceof PricingMode
                ? $event->getAttribute('pricing_mode')->value
                : $event->getAttribute('pricing_mode');

            if (($pricingMode === PricingMode::Free->value || $pricingMode === null) && config('events.features.auto_issue_passes', true)) {
                if (! $this->admissions->hasActiveForUser((string) $event->getKey(), (string) $user->getKey())) {
                    $this->admissions->registerFree(
                        eventId: (string) $event->getKey(),
                        participants: [[
                            'name' => $user->getAttribute('name'),
                            'email' => $user->getAttribute('email'),
                            'phone' => $user->getAttribute('phone'),
                            'is_primary' => true,
                            'is_purchaser' => true,
                        ]],
                        registrantId: (string) $user->getKey(),
                        options: [
                            'with_pass' => true,
                            'attribution_metadata' => ['via_going' => true],
                        ],
                        request: $request,
                    );
                }
            }

            $this->engagementCounter->recalculateResponses($event, 'going');

            if ($responseCreated) {
                $this->shareOutcomes->recordResponse(
                    responseId: (string) $response->getKey(),
                    subject: ShareSubject::for('event', (string) $event->getKey(), (string) data_get($event, 'title')),
                    actor: $user,
                    request: $request instanceof Request ? ShareRequestContext::fromRequest($request) : null,
                    metadata: ['subject_id' => $event->getKey(), 'subject_type' => $event->getMorphClass()],
                    occurredAt: $response->created_at,
                );
            }

            return [
                'status' => $alreadyGoing ? 'existing' : 'created',
                'going_count' => $this->engagementCounter->value($event, 'responses', 'going'),
                'response_created' => $responseCreated,
            ];
        });
    }
}
