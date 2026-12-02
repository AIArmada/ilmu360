<?php

declare(strict_types=1);

namespace App\Features\Ai\Services;

use App\Features\Ai\Models\AiUsageLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class AiUsageLedger
{
    public function currentPeriodCostUsd(): float
    {
        $start = now()->startOfMonth();

        $recorded = AiUsageLog::query()
            ->where('created_at', '>=', $start)
            ->whereNotExists(DB::table('ai_budget_reservations')
                ->selectRaw('1')
                ->whereColumn('ai_budget_reservations.invocation_id', 'ai_usage_logs.invocation_id'))
            ->sum('cost_usd');

        $reserved = DB::table('ai_budget_reservations')
            ->where(fn (Builder $query): Builder => $query->whereNull('settled_at')->orWhere('settled_at', '>=', $start))
            ->sum(DB::raw('coalesce(actual_cost_usd, estimated_cost_usd)'));

        return (float) $recorded + (float) $reserved;
    }
}
