<?php

declare(strict_types=1);

use App\Features\Institutions\Models\Institution;
use App\Platform\Search\ScoutRawHitExtractor;
use Tests\TestCase;

pest()->extend(TestCase::class);

it('extracts normalized ids from typesense, meilisearch, algolia, and generic scout payloads', function (): void {
    $extractor = new ScoutRawHitExtractor;

    $typesense = [
        'hits' => [
            ['document' => ['id' => 'id-1']],
            ['document' => ['id' => 'id-2']],
            ['document' => ['id' => 'id-1']],
            ['document' => []],
        ],
    ];

    $meilisearch = [
        'hits' => [
            ['id' => 'ms-1', 'name' => 'Alpha'],
            ['id' => 42],
        ],
    ];

    $algolia = [
        'hits' => [
            ['objectID' => 'alg-1'],
            ['objectID' => '  alg-2  '],
        ],
    ];

    $model = new Institution(['name' => 'Test']);
    $model->setAttribute('id', 'model-1');

    $genericResults = [
        'results' => [$model, ['id' => 'arr-1']],
    ];

    expect($extractor->extractIds($typesense))->toBe(['id-1', 'id-2'])
        ->and($extractor->extractIds($meilisearch))->toBe(['ms-1', '42'])
        ->and($extractor->extractIds($algolia))->toBe(['alg-1', 'alg-2'])
        ->and($extractor->extractIds($genericResults))->toBe(['model-1', 'arr-1'])
        ->and($extractor->extractIds(['raw-1', 'raw-2']))->toBe(['raw-1', 'raw-2'])
        ->and($extractor->extractIds(null))->toBeEmpty()
        ->and($extractor->extractIds([]))->toBeEmpty();
});

it('collects every Typesense page in search order with a bounded page size', function (): void {
    $calls = [];
    $ids = (new ScoutRawHitExtractor)->collectTypesenseIds(2, static function (int $perPage, int $page) use (&$calls): array {
        $calls[] = [$perPage, $page];
        $documents = array_slice(['third', 'first', 'second', 'fifth', 'fourth'], ($page - 1) * $perPage, $perPage);

        return [
            'found' => 5,
            'hits' => array_map(static fn (string $id): array => ['document' => ['id' => $id]], $documents),
        ];
    });

    expect($ids)->toBe(['third', 'first', 'second', 'fifth', 'fourth'])
        ->and($calls)->toBe([[2, 1], [2, 2], [2, 3]]);
});

it('rejects truncated Typesense pages rather than returning incomplete matches', function (): void {
    expect(fn (): array => (new ScoutRawHitExtractor)->collectTypesenseIds(2, static fn (int $perPage, int $page): array => [
        'found' => 4,
        'hits' => $page === 1 ? [['document' => ['id' => 'a']], ['document' => ['id' => 'b']]] : [],
    ]))->toThrow(RuntimeException::class, 'Incomplete Typesense search page.');
});

it('rejects duplicate Typesense hits across pages', function (): void {
    expect(fn (): array => (new ScoutRawHitExtractor)->collectTypesenseIds(1, static fn (): array => [
        'found' => 2,
        'hits' => [['document' => ['id' => 'a']]],
    ]))->toThrow(RuntimeException::class, 'Duplicate Typesense search result.');
});

it('returns an empty Typesense result without requesting another page', function (): void {
    $calls = 0;
    $ids = (new ScoutRawHitExtractor)->collectTypesenseIds(1000, static function (int $perPage) use (&$calls): array {
        $calls++;
        expect($perPage)->toBe(250);

        return ['found' => 0, 'hits' => []];
    });

    expect($ids)->toBeEmpty()->and($calls)->toBe(1);
});

it('rejects an over-budget Typesense candidate set before requesting more pages', function (): void {
    $calls = 0;

    expect(function () use (&$calls): array {
        return (new ScoutRawHitExtractor)->collectTypesenseIds(2, static function () use (&$calls): array {
            $calls++;

            return [
                'found' => 9,
                'hits' => [['document' => ['id' => 'a']], ['document' => ['id' => 'b']]],
            ];
        });
    })->toThrow(RuntimeException::class, 'Typesense candidate page budget exceeded.')
        ->and($calls)->toBe(1);
});
