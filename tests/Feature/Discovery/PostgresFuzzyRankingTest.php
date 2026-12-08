<?php

declare(strict_types=1);

use App\Platform\Search\DatabaseFuzzyMatcher;
use Illuminate\Support\Facades\DB;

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
    $matcher = app(DatabaseFuzzyMatcher::class);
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
