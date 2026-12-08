<?php

declare(strict_types=1);

use App\Platform\Search\PgTrgmMatch;
use Illuminate\Support\Facades\DB;

it('preserves trigram threshold boundaries and match direction on PostgreSQL', function (): void {
    $connection = DB::connection();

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

it('keeps event typo matches on word boundaries without admitting unrelated title prefixes', function (): void {
    $connection = DB::connection();

    foreach ([
        ['tarmizi', 'Kuliah Tauhid', false],
        ['ahmda', 'Kuliah Ahmad', true],
        ['melawti', 'Kuliah Maghrib Melawati', true],
        ['samdax', 'Samadx Alpha 1', true],
    ] as [$search, $title, $expected]) {
        $row = $connection->selectOne('select strict_word_similarity(?, lower(cast(? as text))) >= ? as matches', [$search, $title, 0.25]);

        expect($row)->not->toBeNull()
            ->and($row->matches)->toBe($expected);
    }
});


it('requires meaningful multiword relevance rather than a shared prefix', function (): void {
    $matcher = app(\App\Platform\Search\DatabaseFuzzyMatcher::class);
    $connection = DB::connection();

    foreach ([
        ['rujukan belum diterbitkan', 'Rujukan Sah Paparan', false],
        ['rujukan belum diterbitkan', 'Rujukan Menunggu Semakan', false],
        ['bulugh al mram', 'Bulugh al Maram', true],
        ['ahmda', 'Kuliah Ahmad', true],
    ] as [$search, $title, $expected]) {
        $row = $connection->selectOne('select strict_word_similarity(?, lower(cast(? as text))) >= ? as matches', [$search, $title, $matcher->rankThreshold($search)]);

        expect($row)->not->toBeNull()
            ->and($row->matches)->toBe($expected);
    }
});
