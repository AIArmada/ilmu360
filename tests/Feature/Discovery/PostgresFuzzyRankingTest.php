<?php

declare(strict_types=1);

use App\Features\Events\Models\Builders\EventBuilder;
use App\Features\Events\Models\Event;
use App\Features\Events\Queries\FuzzyEventMatcher;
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

it('retains the exact fuzzy boundary and restores the connection threshold across indexed reads', function (): void {
    $connection = DB::connection();
    $matcher = app(FuzzyEventMatcher::class);
    $connection->selectOne("select set_config('pg_trgm.strict_word_similarity_threshold', '0.73', true)");

    foreach (['Kuliah Ahmad', 'Kuliah Tauhid', 'Bulugh al Maram', 'تفسير', 'مجليس علمو'] as $title) {
        Event::factory()->create(['title' => $title]);
    }

    foreach ([['ahmda', 0.25], ['bulugh al mram', 0.5], ['مجليس علمو', 0.25], ['ahmda', 0.0], ['ahmda', 1.0]] as [$search, $threshold]) {
        config()->set('discovery.search.pg_trgm_threshold', $threshold);
        $query = Event::query();
        $matcher->constrain($query, $search);
        $expected = (clone $query)->orderBy('events.id')->pluck('events.id')->all();
        $actual = $matcher->readIndexed($query, $search, function (EventBuilder $indexed) use ($threshold): array {
            if ($threshold > 0) {
                expect($indexed->toSql())->toContain('lower(events.title) %>> ?');
            }

            return $indexed->orderBy('events.id')->pluck('events.id')->all();
        });

        expect($actual)->toBe($expected)
            ->and($connection->scalar("select current_setting('pg_trgm.strict_word_similarity_threshold')"))->toBe('0.73');
    }

    config()->set('discovery.search.pg_trgm_threshold', 0.25);
    $query = Event::query();
    $matcher->constrain($query, 'ahmda');

    expect(fn () => $matcher->readIndexed($query, 'ahmda', static function (): never {
        throw new RuntimeException('read failed');
    }))->toThrow(RuntimeException::class, 'read failed')
        ->and($connection->scalar("select current_setting('pg_trgm.strict_word_similarity_threshold')"))->toBe('0.73');
});
