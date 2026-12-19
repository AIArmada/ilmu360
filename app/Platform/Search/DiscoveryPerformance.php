<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Illuminate\Support\Facades\Log;
use Throwable;

final class DiscoveryPerformance
{
    /** @param 'institusi'|'penceramah'|'rujukan'|'tempat' $surface */
    public static function directoryPage(string $surface, float $pageQueryMs, float $countMs, int $hydratedCount, int $total, bool $countExecuted, ?float $eagerHydrationMs = null): void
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
                'selection_with_root_hydration_ms' => $eagerHydrationMs === null ? null : round(max(0.0, $pageQueryMs - $eagerHydrationMs), 3),
                'eager_hydration_ms' => $eagerHydrationMs === null ? null : round($eagerHydrationMs, 3),
                'hydrated_count' => $hydratedCount,
                'total' => $total,
                'count_executed' => $countExecuted,
                'zero_results' => $total === 0,
            ]);
        } catch (Throwable) {
        }
    }

    /** @param 'institusi'|'penceramah'|'rujukan'|'tempat' $surface */
    public static function directoryResult(string $surface, float $elapsedMs, int $total, int $cardCount): void
    {
        if (! (bool) config('discovery.performance_logging', false)) {
            return;
        }

        try {
            Log::info('Discovery directory result', [
                'surface' => $surface,
                'result_ms' => round($elapsedMs, 3),
                'total' => $total,
                'card_count' => $cardCount,
                'zero_results' => $total === 0,
            ]);
        } catch (Throwable) {
        }
    }

    /** @param 'institusi'|'penceramah'|'rujukan'|'tempat' $surface */
    public static function directoryCardFacts(string $surface, float $elapsedMs, int $cardCount): void
    {
        if (! (bool) config('discovery.performance_logging', false)) {
            return;
        }

        try {
            Log::info('Discovery directory card facts performance', [
                'surface' => $surface,
                'card_facts_ms' => round($elapsedMs, 3),
                'card_count' => $cardCount,
            ]);
        } catch (Throwable) {
        }
    }

    /** @param 'hit'|'resolver_miss'|'disabled'|'transaction_bypass'|'generation_unavailable'|'payload_unavailable'|'lock_unavailable'|'read_failed' $outcome */
    public static function cacheOutcome(string $outcome): void
    {
        if (! (bool) config('discovery.performance_logging', false)) {
            return;
        }

        try {
            Log::info('Discovery cache outcome', [
                'outcome' => $outcome,
            ]);
        } catch (Throwable) {
        }
    }

    /**
     * @param  'institusi'|'penceramah'|'rujukan'|'tempat'  $surface
     * @param  'direct'|'fuzzy'  $mode
     * @param  'postgresql'|'typesense'|'other_scout'  $engine
     * @param  'local_selected'|'remote_selected'|'remote_error'|'remote_empty'  $reason
     */
    public static function directoryCandidates(string $surface, string $mode, string $engine, string $reason, float $elapsedMs, int $candidateCount): void
    {
        if (! (bool) config('discovery.performance_logging', false)) {
            return;
        }

        try {
            Log::info('Discovery directory candidate performance', [
                'surface' => $surface,
                'mode' => $mode,
                'engine' => $engine,
                'routing_reason' => $reason,
                'candidate_ms' => round($elapsedMs, 3),
                'candidate_count' => $candidateCount,
                'fallback' => in_array($reason, ['remote_error', 'remote_empty'], true),
                'zero_candidates' => $candidateCount === 0,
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

    /**
     * @param  'postgresql'|'typesense'  $engine
     * @param  'structured_or_owner'|'database_configured'|'remote_unavailable'|'remote_error'|'remote_selected'  $reason
     */
    public static function parentSelection(string $engine, string $reason, float $selectionMs, int $total): void
    {
        if (! (bool) config('discovery.performance_logging', false)) {
            return;
        }

        try {
            Log::info('Discovery parent selection performance', [
                'surface' => 'event_parent',
                'engine' => $engine,
                'routing_reason' => $reason,
                'selection_ms' => round($selectionMs, 3),
                'fallback' => in_array($reason, ['remote_unavailable', 'remote_error'], true),
                'zero_results' => $total === 0,
            ]);
        } catch (Throwable) {
        }
    }

    public static function parentHydration(float $hydrationMs, int $selectedCount, int $hydratedCount): void
    {
        if (! (bool) config('discovery.performance_logging', false)) {
            return;
        }

        try {
            Log::info('Discovery parent hydration performance', [
                'surface' => 'event_parent',
                'hydration_ms' => round($hydrationMs, 3),
                'selected_count' => $selectedCount,
                'hydrated_count' => $hydratedCount,
            ]);
        } catch (Throwable) {
        }
    }
}
