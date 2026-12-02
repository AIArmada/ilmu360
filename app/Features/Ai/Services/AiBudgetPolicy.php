<?php

declare(strict_types=1);

namespace App\Features\Ai\Services;

use App\Features\Ai\Actions\ManageAiBudgetReservationAction;
use App\Features\Ai\Api\AiBudget;
use App\Features\Ai\Api\AiBudgetDecision;
use Closure;
use RuntimeException;

final readonly class AiBudgetPolicy implements AiBudget
{
    public function __construct(
        private AiUsageLedger $usageLedger,
        private ManageAiBudgetReservationAction $reservations,
        private AiBudgetReservationContext $reservationContext,
    ) {}

    public function decide(
        string $operation,
        ?string $provider,
        ?string $model,
        ?float $estimatedCostUsd,
        bool $actorIsPrivileged = false,
    ): AiBudgetDecision {
        if (! (bool) config('ai.usage_tracking.enabled', true)) {
            return new AiBudgetDecision('deny', 'usage_tracking_disabled');
        }

        if (strtoupper((string) config('ai.usage_tracking.currency', 'USD')) !== 'USD') {
            return new AiBudgetDecision('deny', 'unsupported_budget_currency');
        }

        if ($estimatedCostUsd === null || ! is_finite($estimatedCostUsd) || $estimatedCostUsd < 0 || $estimatedCostUsd >= 1_000_000) {
            return new AiBudgetDecision('defer', 'cost_estimate_unavailable');
        }

        $periodLimit = (float) config('ai.budget.monthly_limit_usd', 100.0);
        if (! is_finite($periodLimit) || $periodLimit < 0) {
            return new AiBudgetDecision('deny', 'invalid_monthly_budget');
        }

        $periodUsage = $this->usageLedger->currentPeriodCostUsd();

        if (round(round($periodUsage, 8) + ceil($estimatedCostUsd * 100_000_000) / 100_000_000, 8) > $periodLimit) {
            return new AiBudgetDecision('deny', 'monthly_budget_exceeded');
        }

        $approvalThreshold = (float) config('ai.budget.privileged_approval_threshold_usd', 10.0);

        if ($estimatedCostUsd > $approvalThreshold && ! $actorIsPrivileged) {
            return new AiBudgetDecision('privileged_approval', 'cost_requires_privileged_approval');
        }

        return new AiBudgetDecision('allow', 'within_budget');
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function execute(
        string $operation,
        ?string $provider,
        ?string $model,
        ?float $estimatedCostUsd,
        Closure $callback,
        bool $actorIsPrivileged = false,
    ): mixed {
        if ($this->reservationContext->current() !== null) {
            throw new RuntimeException('Nested AI budget reservations are not supported.');
        }

        $decision = $this->reservations->reserve(
            $operation,
            $provider,
            $model,
            $estimatedCostUsd,
            fn (): AiBudgetDecision => $this->decide($operation, $provider, $model, $estimatedCostUsd, $actorIsPrivileged),
        );

        if ($decision->decision !== 'allow' || $decision->reservationId === null) {
            throw new RuntimeException('AI operation is unavailable: '.$decision->reasonCode.'.');
        }

        return $this->reservationContext->run($decision->reservationId, $callback);
    }
}
