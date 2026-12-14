<?php

declare(strict_types=1);

namespace App\Features\Events\Queries;

use App\Features\Events\Models\Builders\EventBuilder;
use App\Platform\Search\DatabaseFuzzyMatcher;
use Closure;

final readonly class FuzzyEventMatcher
{
    public function __construct(
        private DatabaseFuzzyMatcher $fuzzyMatcher,
    ) {}

    public function constrain(EventBuilder $query, string $normalizedSearch): void
    {
        $query->whereRaw(
            'strict_word_similarity(?, lower(events.title)) >= ?',
            [$normalizedSearch, $this->fuzzyMatcher->rankThreshold($normalizedSearch)],
        );
    }

    /**
     * @template TResult
     *
     * @param  Closure(EventBuilder): TResult  $read
     * @return TResult
     */
    public function readIndexed(EventBuilder $query, string $normalizedSearch, Closure $read): mixed
    {
        $threshold = $this->fuzzyMatcher->rankThreshold($normalizedSearch);

        if (! is_finite($threshold) || $threshold <= 0.0 || $threshold > 1.0) {
            return $read($query);
        }

        $connection = $query->getModel()->getConnection();

        return $connection->transaction(function () use ($connection, $query, $normalizedSearch, $threshold, $read): mixed {
            $previous = $connection->scalar("select current_setting('pg_trgm.strict_word_similarity_threshold', true)");
            $candidateThreshold = max(0.0, $threshold - 0.000001);
            $connection->selectOne("select set_config('pg_trgm.strict_word_similarity_threshold', ?, true)", [(string) $candidateThreshold]);
            $query = clone $query;
            $query->whereRaw('lower(events.title) %>> ?', [$normalizedSearch]);

            $result = $read($query);

            $connection->selectOne("select set_config('pg_trgm.strict_word_similarity_threshold', ?, true)", [is_string($previous) && $previous !== '' ? $previous : '0.5']);

            return $result;
        });
    }

    public function order(EventBuilder $query, string $normalizedSearch): void
    {
        $query
            ->orderByRaw('strict_word_similarity(?, lower(events.title)) desc', [$normalizedSearch])
            ->orderByRaw('similarity(?, lower(events.title)) desc', [$normalizedSearch]);
    }
}
