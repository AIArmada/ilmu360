<?php

declare(strict_types=1);

use App\Platform\Search\PgTrgmMatch;
use Illuminate\Support\Facades\DB;

it('preserves trigram threshold boundaries and match direction on PostgreSQL', function (): void {
    $connection = DB::connection();

    if ($connection->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Requires PostgreSQL pg_trgm.');
    }

    $predicate = new PgTrgmMatch('candidate')->getValue($connection->getQueryGrammar());

    foreach ([
        ['hidayh', 'Masjid Al Hidayah'],
        ['ahmda', 'Kuliah Ahmad'],
        ['kuala lumpur', 'Kuala Lumpur'],
        ['مدرسة', 'المدرسة'],
        ['école', 'École'],
        ['hidayh', ''],
        ['hidayh', null],
    ] as [$search, $candidate]) {
        $similarity = $connection->selectOne('select word_similarity(?, lower(coalesce(cast(? as text), \'\'))) as score', [$search, $candidate]);

        expect($similarity)->not->toBeNull();

        $score = (float) $similarity->score;

        foreach (array_unique([-0.1, 0.0, 0.25, 0.31, max(0.0001, $score), $score + 0.0001]) as $threshold) {
            $row = $connection->selectOne(
                "select ((lower(coalesce(candidate, '')) % ? or word_similarity(?, lower(coalesce(candidate, ''))) >= ?) is true) as previous_match, ({$predicate} is true) as current_match from (select cast(? as text) as candidate) as candidates",
                [$search, $search, $threshold, $search, $search, $threshold, $candidate],
            );

            expect($row)->not->toBeNull()
                ->and($row->current_match)->toBe($row->previous_match);
        }
    }
});
