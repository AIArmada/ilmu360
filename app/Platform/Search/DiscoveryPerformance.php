<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Illuminate\Support\Facades\Log;
use Throwable;

final class DiscoveryPerformance
{
    /** @param 'institusi'|'penceramah'|'rujukan'|'tempat' $surface */
    public static function directoryPage(string $surface, float $pageQueryMs, float $countMs, int $hydratedCount, int $total, bool $countExecuted): void
    {
        if (! (bool) config('discovery.performance_logging', false)) {
            return;
        }

        try {
            Log::info('Discovery directory page performance', [
                'surface' => $surface,
                'engine' => 'postgresql',
                'page_query_ms' => round($pageQueryMs, 3),
                'count_ms' => round($countMs, 3),
                'hydrated_count' => $hydratedCount,
                'total' => $total,
                'count_executed' => $countExecuted,
                'zero_results' => $total === 0,
            ]);
        } catch (Throwable) {
        }
    }

    public static function schedule(float $selectionMs, float $hydrationMs, int $selectedCount, int $hydratedCount, bool $zeroResults): void
    {
        if (! (bool) config('discovery.performance_logging', false)) {
            return;
        }

        try {
            Log::info('Discovery schedule performance', [
                'surface' => 'majlis',
                'engine' => 'postgresql',
                'selection_ms' => round($selectionMs, 3),
                'hydration_ms' => round($hydrationMs, 3),
                'selected_count' => $selectedCount,
                'hydrated_count' => $hydratedCount,
                'zero_results' => $zeroResults,
            ]);
        } catch (Throwable) {
        }
    }
}
