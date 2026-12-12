<?php

declare(strict_types=1);

namespace App\Platform\Search;

use AIArmada\CommerceSupport\Support\StringSimilarity;

final class DatabaseFuzzyMatcher
{
    public function normalize(string $search): ?string
    {
        $normalized = StringSimilarity::normalize($search);

        return $normalized === '' ? null : $normalized;
    }

    /**
     * @return list<string>
     */
    public function tokens(string $normalizedSearch, int $minLength = 2): array
    {
        $normalized = $this->normalize($normalizedSearch);

        if ($normalized === null) {
            return [];
        }

        return array_values(array_unique(array_filter(
            explode(' ', $normalized),
            static fn (string $token): bool => mb_strlen($token) >= $minLength,
        )));
    }

    public function rankThreshold(string $normalizedSearch): float
    {
        return str_contains($normalizedSearch, ' ')
            ? max(0.5, $this->pgTrgmThreshold())
            : $this->pgTrgmThreshold();
    }

    public function pgTrgmThreshold(): float
    {
        $configured = config('discovery.search.pg_trgm_threshold', 0.25);

        return is_numeric($configured) ? (float) $configured : 0.25;
    }
}
