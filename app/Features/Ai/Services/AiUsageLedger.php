<?php

declare(strict_types=1);

namespace App\Features\Ai\Services;

use App\Features\Ai\Models\AiUsageLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

class AiUsageLedger
{
    public function currentPeriodCostUsd(): float
    {
        $start = now()->startOfMonth();

        $recorded = AiUsageLog::query()
            ->where('created_at', '>=', $start)
            ->where('currency', 'USD')
            ->whereNotExists(DB::table('ai_budget_reservations')
                ->selectRaw('1')
                ->whereColumn('ai_budget_reservations.invocation_id', 'ai_usage_logs.invocation_id'))
            ->selectRaw('coalesce(sum(cost_usd), 0) as cost')
            ->toBase();

        $reserved = DB::table('ai_budget_reservations')
            ->leftJoin('ai_usage_logs as usage', fn (JoinClause $join): JoinClause => $join
                ->on('usage.invocation_id', '=', 'ai_budget_reservations.invocation_id')
                ->where('usage.currency', 'USD'))
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('ai_budget_reservations.settled_at')
                ->orWhere('ai_budget_reservations.settled_at', '>=', $start))
            ->selectRaw('coalesce(sum(greatest(coalesce(ai_budget_reservations.actual_cost_usd, ai_budget_reservations.estimated_cost_usd), coalesce(usage.cost_usd, 0))), 0) as cost');

        return (float) DB::query()->fromSub($recorded->unionAll($reserved), 'budget_costs')->sum('cost');
    }
}
