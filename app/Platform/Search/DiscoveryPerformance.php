<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Illuminate\Support\Facades\Log;
use Throwable;

final class DiscoveryPerformance
{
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
