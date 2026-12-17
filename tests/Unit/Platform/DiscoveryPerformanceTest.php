<?php

declare(strict_types=1);

use App\Platform\Search\DiscoveryPerformance;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

pest()->extend(TestCase::class);

it('records only fixed routing reasons and aggregate parent selection and hydration timings', function (): void {
    config()->set('discovery.performance_logging', true);

    Log::shouldReceive('info')->once()->with('Discovery parent selection performance', [
        'surface' => 'event_parent',
        'engine' => 'postgresql',
        'routing_reason' => 'remote_unavailable',
        'selection_ms' => 15.125,
        'fallback' => true,
        'zero_results' => true,
    ]);
    Log::shouldReceive('info')->once()->with('Discovery parent hydration performance', [
        'surface' => 'event_parent',
        'hydration_ms' => 2.5,
        'selected_count' => 3,
        'hydrated_count' => 2,
    ]);

    DiscoveryPerformance::parentSelection('postgresql', 'remote_unavailable', 15.125, 0);
    DiscoveryPerformance::parentHydration(2.5, 3, 2);
});

it('keeps combined directory timing distinct from separately measured eager hydration', function (): void {
    config()->set('discovery.performance_logging', true);

    Log::shouldReceive('info')->once()->with('Discovery directory page performance', [
        'surface' => 'institusi',
        'engine' => 'postgresql',
        'page_query_ms' => 20.0,
        'count_ms' => 4.0,
        'selection_with_root_hydration_ms' => 15.0,
        'eager_hydration_ms' => 5.0,
        'hydrated_count' => 12,
        'total' => 20,
        'count_executed' => true,
        'zero_results' => false,
    ]);
    Log::shouldReceive('info')->once()->with('Discovery directory page performance', [
        'surface' => 'rujukan',
        'engine' => 'postgresql',
        'page_query_ms' => 20.0,
        'count_ms' => 0.0,
        'selection_with_root_hydration_ms' => null,
        'eager_hydration_ms' => null,
        'hydrated_count' => 0,
        'total' => 0,
        'count_executed' => false,
        'zero_results' => true,
    ]);

    DiscoveryPerformance::directoryPage('institusi', 20.0, 4.0, 12, 20, true, 5.0);
    DiscoveryPerformance::directoryPage('rujukan', 20.0, 0.0, 0, 0, false);
});

it('records card fact work independently using only aggregate timing and count', function (): void {
    config()->set('discovery.performance_logging', true);

    Log::shouldReceive('info')->once()->with('Discovery directory card facts performance', [
        'surface' => 'rujukan',
        'card_facts_ms' => 12.346,
        'card_count' => 7,
    ]);

    DiscoveryPerformance::directoryCardFacts('rujukan', 12.3456, 7);
});

it('distinguishes candidate routing fallback from final public results', function (): void {
    config()->set('discovery.performance_logging', true);

    Log::shouldReceive('info')->once()->with('Discovery directory candidate performance', [
        'surface' => 'penceramah',
        'mode' => 'direct',
        'engine' => 'postgresql',
        'routing_reason' => 'remote_empty',
        'candidate_ms' => 12.346,
        'candidate_count' => 2,
        'fallback' => true,
        'zero_candidates' => false,
    ]);

    DiscoveryPerformance::directoryCandidates('penceramah', 'direct', 'postgresql', 'remote_empty', 12.3456, 2);
});

it('records final empty and nonempty directory results independently of page attempts', function (): void {
    config()->set('discovery.performance_logging', true);

    Log::shouldReceive('info')->once()->with('Discovery directory result', [
        'surface' => 'institusi',
        'result_ms' => 1.235,
        'total' => 0,
        'card_count' => 0,
        'zero_results' => true,
    ]);
    Log::shouldReceive('info')->once()->with('Discovery directory result', [
        'surface' => 'rujukan',
        'result_ms' => 2.5,
        'total' => 20,
        'card_count' => 0,
        'zero_results' => false,
    ]);

    DiscoveryPerformance::directoryResult('institusi', 1.23456, 0, 0);
    DiscoveryPerformance::directoryResult('rujukan', 2.5, 20, 0);
});

it('does not emit performance events when disabled', function (): void {
    config()->set('discovery.performance_logging', false);
    Log::shouldReceive('info')->never();

    DiscoveryPerformance::parentSelection('postgresql', 'database_configured', 1.0, 0);
    DiscoveryPerformance::parentHydration(1.0, 0, 0);
    DiscoveryPerformance::directoryPage('tempat', 1.0, 0.0, 0, 0, false);
    DiscoveryPerformance::directoryCardFacts('tempat', 1.0, 4);
    DiscoveryPerformance::cacheOutcome('hit');
    DiscoveryPerformance::directoryCandidates('institusi', 'fuzzy', 'typesense', 'remote_selected', 1.0, 0);
    DiscoveryPerformance::directoryResult('institusi', 1.0, 0, 0);
});

it('does not fail discovery when the diagnostic sink fails', function (): void {
    config()->set('discovery.performance_logging', true);
    Log::shouldReceive('info')->once()->with('Discovery parent selection performance', Mockery::type('array'))->andThrow(new RuntimeException('Diagnostic sink unavailable'));

    Log::shouldReceive('info')->once()->with('Discovery directory card facts performance', Mockery::type('array'))->andThrow(new RuntimeException('Diagnostic sink unavailable'));

    Log::shouldReceive('info')->once()->with('Discovery cache outcome', ['outcome' => 'hit'])->andThrow(new RuntimeException('Diagnostic sink unavailable'));

    Log::shouldReceive('info')->once()->with('Discovery directory result', Mockery::type('array'))->andThrow(new RuntimeException('Diagnostic sink unavailable'));

    DiscoveryPerformance::directoryResult('institusi', 1.0, 0, 0);
    DiscoveryPerformance::cacheOutcome('hit');
    DiscoveryPerformance::parentSelection('postgresql', 'remote_error', 1.0, 0);
    DiscoveryPerformance::directoryCardFacts('tempat', 1.0, 4);
    expect(true)->toBeTrue();
});
