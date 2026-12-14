<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

/**
 * @phpstan-type ProductSignalsDashboard array{
 *     zero_result_filters: list<array{key: string, count: int}>,
 *     search_to_result: array{searches: int, with_results: int, rate: float},
 *     moderation_minutes: array{median: float, p90: float},
 *     imminent_pending: int
 * }
 */
interface ProductSignalsInsights
{
    /** @return ProductSignalsDashboard */
    public function dashboard(int $days = 30, int $limit = 5000): array;
}
