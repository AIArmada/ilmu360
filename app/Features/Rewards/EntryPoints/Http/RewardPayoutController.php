<?php

declare(strict_types=1);

namespace App\Features\Rewards\EntryPoints\Http;

use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Finance\Models\RewardPayoutRequest;
use App\Features\Rewards\Support\RewardMemberPresenter;
use App\Platform\Api\ApiPagination;
use App\Platform\Http\FrontendController;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Rewards', 'Member payout status for own cash awards. Payee data is minimized to the masked display value.')]
class RewardPayoutController extends FrontendController
{
    #[Endpoint(title: 'List your reward payout requests')]
    public function index(Request $request): JsonResponse
    {
        $user = $this->requireAccountActor($request);
        $this->authorize('viewAny', RewardPayoutRequest::class);

        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);

        $perPage = ApiPagination::normalizePerPage((int) ($validated['per_page'] ?? 20), 20, 50);

        $awardIds = RewardAward::query()
            ->where('recipient_type', $user->actorType())
            ->where('recipient_id', $user->actorId())
            ->pluck('id');

        $payouts = RewardPayoutRequest::query()
            ->whereIn('award_id', $awardIds->all())
            ->orderByDesc('requested_at')
            ->paginate($perPage);

        return response()->json([
            'data' => $payouts->getCollection()->map(
                fn (RewardPayoutRequest $payout): array => $this->statementRow($payout)
            )->all(),
            'pagination' => ApiPagination::paginationMeta($payouts),
        ]);
    }

    #[Endpoint(title: 'Get payout details for a reward award')]
    public function show(Request $request, string $award): JsonResponse
    {
        $user = $this->requireAccountActor($request);

        $record = RewardAward::query()
            ->where('recipient_type', $user->actorType())
            ->where('recipient_id', $user->actorId())
            ->whereKey($award)
            ->firstOrFail();
        $this->authorize('view', $record);

        $payout = RewardPayoutRequest::query()->where('award_id', $record->getKey())->first();

        if (! $payout instanceof RewardPayoutRequest) {
            return response()->json(['data' => null]);
        }

        $this->authorize('view', $payout);

        $snapshot = $payout->payee_snapshot;
        $confirmedAt = $payout->confirmed_at?->toIso8601String();

        return response()->json(['data' => [
            'award_id' => (string) $payout->award_id,
            'status' => $payout->status->value,
            'funds' => RewardMemberPresenter::payoutFundsState($payout->status->value, $confirmedAt),
            'currency' => (string) $payout->currency,
            'amount_minor' => (int) $payout->amount_minor,
            'fee_minor' => (int) $payout->fee_minor,
            'fee_payer' => (string) $payout->fee_payer,
            'processor' => (string) $payout->processor,
            'first_reference' => (string) $payout->first_reference,
            'account_display' => $snapshot['account_display'] ?? null,
            'requested_at' => $payout->requested_at?->toIso8601String(),
            'approved_at' => $payout->approved_at?->toIso8601String(),
            'submitted_at' => $payout->submitted_at?->toIso8601String(),
            'confirmed_at' => $payout->confirmed_at?->toIso8601String(),
            'failed_at' => $payout->failed_at?->toIso8601String(),
            'cancelled_at' => $payout->cancelled_at?->toIso8601String(),
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function statementRow(RewardPayoutRequest $payout): array
    {
        $confirmedAt = $payout->confirmed_at?->toIso8601String();
        $snapshot = $payout->payee_snapshot;

        return [
            'award_id' => (string) $payout->award_id,
            'status' => $payout->status->value,
            'funds' => RewardMemberPresenter::payoutFundsState($payout->status->value, $confirmedAt),
            'currency' => (string) $payout->currency,
            'amount_minor' => (int) $payout->amount_minor,
            'fee_minor' => (int) $payout->fee_minor,
            'processor' => (string) $payout->processor,
            'account_display' => $snapshot['account_display'] ?? null,
            'requested_at' => $payout->requested_at?->toIso8601String(),
            'confirmed_at' => $confirmedAt,
        ];
    }
}
