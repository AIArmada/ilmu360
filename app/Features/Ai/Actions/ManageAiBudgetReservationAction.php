<?php

declare(strict_types=1);

namespace App\Features\Ai\Actions;

use App\Features\Ai\Api\AiBudgetDecision;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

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
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('AI budget reservations require an independent committed transaction.');
        }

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

    public function attachInvocation(string $id, string $invocationId): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('AI invocation linkage requires an independent committed transaction.');
        }

        DB::transaction(function () use ($id, $invocationId): void {
            $this->lockBudget();
            $reservation = DB::table('ai_budget_reservations')->where('id', $id)->first();

            if ($reservation === null || $reservation->settled_at !== null || $reservation->invocation_id !== null
                || DB::table('ai_budget_reservations')->where('invocation_id', $invocationId)->exists()) {
                throw new LogicException('AI reservation already used or unavailable.');
            }

            DB::table('ai_budget_reservations')->where('id', $id)->update([
                'invocation_id' => $invocationId,
                'updated_at' => now(),
            ]);
        }, 3);
    }

    public function recordProviderReceipt(string $invocationId, string $providerResponseId): void
    {
        if (! DB::table('ai_budget_reservations')->where('invocation_id', $invocationId)->exists()) {
            return;
        }

        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('AI provider evidence requires an independent committed transaction.');
        }

        DB::transaction(function () use ($invocationId, $providerResponseId): void {
            $this->lockBudget();
            $reservation = DB::table('ai_budget_reservations')->where('invocation_id', $invocationId)->first();

            if ($reservation === null || $reservation->provider !== 'openai'
                || ($reservation->provider_request_id !== null && $reservation->provider_request_id !== $providerResponseId)
                || DB::table('ai_budget_reservations')->where('provider', 'openai')->where('provider_request_id', $providerResponseId)->where('id', '!=', $reservation->id)->exists()) {
                return;
            }

            if ($reservation->provider_request_id === null && $reservation->settled_at === null) {
                DB::table('ai_budget_reservations')->where('id', $reservation->id)->update([
                    'provider_request_id' => $providerResponseId,
                    'updated_at' => now(),
                ]);
            }
        }, 3);
    }

    /** @param Closure(): ?float $recordUsage */
    public function recordInvocation(?string $id, string $invocationId, ?string $providerResponseId, Closure $recordUsage): void
    {
        DB::transaction(function () use ($id, $invocationId, $providerResponseId, $recordUsage): void {
            $this->lockBudget();
            $actualCostUsd = $recordUsage();

            $reservation = $id === null
                ? DB::table('ai_budget_reservations')->where('invocation_id', $invocationId)->first()
                : DB::table('ai_budget_reservations')->where('id', $id)->first();

            if ($reservation === null) {
                if ($id !== null) {
                    throw new LogicException('AI budget reservation not found.');
                }

                return;
            }

            $id = (string) $reservation->id;

            if (($reservation->invocation_id !== null && $reservation->invocation_id !== $invocationId)
                || DB::table('ai_budget_reservations')->where('invocation_id', $invocationId)->where('id', '!=', $id)->exists()) {
                return;
            }

            if ($providerResponseId !== null && ($reservation->provider !== 'openai'
                || ($reservation->provider_request_id !== null && $reservation->provider_request_id !== $providerResponseId)
                || DB::table('ai_budget_reservations')->where('provider', 'openai')->where('provider_request_id', $providerResponseId)->where('id', '!=', $id)->exists())) {
                return;
            }

            if ($reservation->settled_at !== null) {
                if ($reservation->invocation_id === null && $providerResponseId !== null && $reservation->provider_request_id === $providerResponseId) {
                    DB::table('ai_budget_reservations')->where('id', $id)->update([
                        'invocation_id' => $invocationId,
                        'updated_at' => now(),
                    ]);
                }

                return;
            }

            if ($reservation->provider_request_id !== null && $reservation->provider_request_id !== $providerResponseId) {
                return;
            }

            $knownCost = $this->validCost($actualCostUsd);
            $now = now();

            DB::table('ai_budget_reservations')->where('id', $id)->update([
                'invocation_id' => $invocationId,
                'provider_request_id' => $providerResponseId,
                'actual_cost_usd' => $knownCost ? $actualCostUsd : null,
                'settled_at' => $knownCost ? $now : null,
                'updated_at' => $now,
            ]);
        }, 3);
    }

    public function reconcile(string $id, string $provider, string $providerRequestId, float $actualCostUsd, string $actorId): void
    {
        if (! $this->validCost($actualCostUsd) || $provider === '' || trim($providerRequestId) === '' || strlen($providerRequestId) > 191 || $actorId === '') {
            throw new InvalidArgumentException('Valid provider evidence, cost and operator are required.');
        }

        DB::transaction(function () use ($id, $provider, $providerRequestId, $actualCostUsd, $actorId): void {
            $this->lockBudget();
            $reservation = DB::table('ai_budget_reservations')->where('id', $id)->first();

            if ($reservation === null || $reservation->provider !== $provider) {
                throw new InvalidArgumentException('Reservation not found for the reported provider.');
            }

            if ($reservation->provider_request_id === $providerRequestId
                && $reservation->settled_at !== null
                && (float) $reservation->actual_cost_usd === round($actualCostUsd, 8)) {
                return;
            }

            if ($reservation->settled_at !== null || ($reservation->provider_request_id !== null && $reservation->provider_request_id !== $providerRequestId)) {
                throw new InvalidArgumentException('Reservation already settled or linked to different evidence.');
            }

            if (DB::table('ai_budget_reservations')->where('provider', $provider)->where('provider_request_id', $providerRequestId)->where('id', '!=', $id)->exists()) {
                throw new InvalidArgumentException('Provider request evidence is already assigned to another reservation.');
            }

            $now = now();

            DB::table('ai_budget_reservations')->where('id', $id)->update([
                'provider_request_id' => $providerRequestId,
                'actual_cost_usd' => round($actualCostUsd, 8),
                'settled_at' => $now,
                'reconciled_by' => $actorId,
                'updated_at' => $now,
            ]);
        }, 3);
    }

    private function validCost(?float $cost): bool
    {
        return $cost !== null && is_finite($cost) && $cost >= 0 && $cost < 1_000_000;
    }

    private function lockBudget(): void
    {
        DB::table('ai_budget_mutex')->insertOrIgnore(['id' => 1]);
        DB::table('ai_budget_mutex')->where('id', 1)->lockForUpdate()->first();
    }
}
