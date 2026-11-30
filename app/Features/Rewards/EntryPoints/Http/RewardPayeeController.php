<?php

declare(strict_types=1);

namespace App\Features\Rewards\EntryPoints\Http;

use AIArmada\Rewards\Features\Finance\Actions\RegisterRewardPayeeAction;
use AIArmada\Rewards\Features\Finance\Models\RewardPayee;
use App\Features\Rewards\Support\RewardMemberPresenter;
use App\Features\Rewards\Support\RewardPayoutMethods;
use App\Platform\Api\ApiPagination;
use App\Platform\Http\FrontendController;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

#[Group('Rewards', 'Member payout destinations. Registration lands pending for independent staff verification; reads are masked.')]
class RewardPayeeController extends FrontendController
{
    #[Endpoint(title: 'List supported reward payout methods')]
    public function methods(): JsonResponse
    {
        $options = [];

        foreach (RewardPayoutMethods::options() as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return response()->json(['data' => $options]);
    }

    #[Endpoint(title: 'List your reward payees')]
    public function index(Request $request): JsonResponse
    {
        $user = $this->requireAccountActor($request);
        $this->authorize('viewAny', RewardPayee::class);

        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);

        $perPage = ApiPagination::normalizePerPage((int) ($validated['per_page'] ?? 20), 20, 50);

        $payees = RewardPayee::query()
            ->where('recipient_type', $user->actorType())
            ->where('recipient_id', $user->actorId())
            ->orderByDesc('verified_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => $payees->getCollection()->map(
                fn (RewardPayee $payee): array => RewardMemberPresenter::payeeSummary($payee)
            )->all(),
            'pagination' => ApiPagination::paginationMeta($payees),
        ]);
    }

    #[Endpoint(title: 'Register a reward payee for verification')]
    public function store(Request $request): JsonResponse
    {
        $user = $this->requireAccountActor($request);
        $this->authorize('register', RewardPayee::class);

        $validated = $request->validate([
            'method' => ['required', 'string', 'max:32'],
            'account_ref' => ['required', 'string', 'max:191'],
            'account_display' => ['required', 'string', 'max:191'],
        ]);

        try {
            $payee = RegisterRewardPayeeAction::run(
                $user->actorType(),
                $user->actorId(),
                $validated['method'],
                $validated['account_ref'],
                $validated['account_display'],
                'user',
                $user->actorId(),
                'member',
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'data' => RewardMemberPresenter::payeeSummary($payee),
        ], 201);
    }
}
