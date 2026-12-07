<?php

declare(strict_types=1);

namespace App\Features\Events\Queries;

use App\Features\Events\Models\Builders\EventBuilder;
use App\Platform\Search\DatabaseFuzzyMatcher;

final readonly class FuzzyEventMatcher
{
    public function __construct(
        private DatabaseFuzzyMatcher $fuzzyMatcher,
    ) {}

    public function constrain(EventBuilder $query, string $normalizedSearch): void
    {
        $query->whereRaw(
            'strict_word_similarity(?, lower(events.title)) >= ?',
            [$normalizedSearch, $this->fuzzyMatcher->pgTrgmThreshold()],
        );
    }

    public function order(EventBuilder $query, string $normalizedSearch): void
    {
        $query
            ->orderByRaw('strict_word_similarity(?, lower(events.title)) desc', [$normalizedSearch])
            ->orderByRaw('similarity(?, lower(events.title)) desc', [$normalizedSearch])
            ->orderByRaw('length(events.title)')
            ->orderBy('events.title')
            ->orderBy('events.id');
    }
}
