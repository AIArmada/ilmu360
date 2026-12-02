<?php

declare(strict_types=1);

namespace App\Features\Ai\Actions;

use App\Features\Ai\Api\AiBudgetDecision;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final readonly class ManageAiBudgetReservationAction
{
    /** @param Closure(): AiBudgetDecision $decide */
    public function reserve(
        string $operation,
        ?string $provider,
        ?string $model,
        ?float $estimatedCostUsd,
        Closure $decide,
    ): AiBudgetDecision {
        return DB::transaction(function () use ($operation, $provider, $model, $estimatedCostUsd, $decide): AiBudgetDecision {
            $this->lockBudget();
            $decision = $decide();

            if ($decision->decision !== 'allow') {
                return $decision;
            }

            if ($estimatedCostUsd === null || ! is_finite($estimatedCostUsd) || $estimatedCostUsd < 0 || $estimatedCostUsd >= 1_000_000) {
                return new AiBudgetDecision('defer', 'cost_estimate_unavailable');
            }

            $id = (string) Str::uuid7();
            $now = now();

            DB::table('ai_budget_reservations')->insert([
                'id' => $id,
                'operation' => $operation,
                'provider' => $provider,
                'model' => $model,
                'estimated_cost_usd' => ceil($estimatedCostUsd * 100_000_000) / 100_000_000,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return new AiBudgetDecision('allow', 'within_budget', $id);
        }, 3);
    }

    public function recordInvocation(string $id, string $invocationId, ?float $actualCostUsd): void
    {
        DB::transaction(function () use ($id, $invocationId, $actualCostUsd): void {
            $this->lockBudget();
            $reservation = DB::table('ai_budget_reservations')->where('id', $id)->first();

            if ($reservation === null) {
                throw new LogicException('AI budget reservation not found.');
            }

            if ($reservation->invocation_id !== null && $reservation->invocation_id !== $invocationId) {
                return;
            }

            if ($reservation->settled_at !== null) {
                return;
            }

            $knownCost = $actualCostUsd !== null && is_finite($actualCostUsd) && $actualCostUsd >= 0 && $actualCostUsd < 1_000_000;
            $now = now();

            DB::table('ai_budget_reservations')->where('id', $id)->update([
                'invocation_id' => $invocationId,
                'actual_cost_usd' => $knownCost ? $actualCostUsd : null,
                'settled_at' => $knownCost ? $now : null,
                'updated_at' => $now,
            ]);
        }, 3);
    }

    private function lockBudget(): void
    {
        DB::table('ai_budget_mutex')->insertOrIgnore(['id' => 1]);
        DB::table('ai_budget_mutex')->where('id', 1)->lockForUpdate()->first();
    }
}
