<?php

declare(strict_types=1);

use App\Platform\Search\DatabaseFuzzyMatcher;
use Tests\TestCase;

pest()->extend(TestCase::class);

it('normalizes discovery text and deduplicates tokens', function (): void {
    $matcher = new DatabaseFuzzyMatcher;

    expect($matcher->normalize('  Masjid   Al-Hidayah! '))->toBe('masjid al hidayah')
        ->and($matcher->normalize('   '))->toBeNull()
        ->and($matcher->tokens('masjid a al hidayah masjid', 2))->toBe(['masjid', 'al', 'hidayah']);
});

it('applies the configured threshold and a minimum phrase threshold', function (): void {
    config()->set('discovery.search.pg_trgm_threshold', 0.31);
    $matcher = new DatabaseFuzzyMatcher;

    expect($matcher->rankThreshold('hidayh'))->toBe(0.31)
        ->and($matcher->rankThreshold('masjid hidayh'))->toBe(0.5);

    config()->set('discovery.search.pg_trgm_threshold', 0.6);

    expect($matcher->rankThreshold('masjid hidayh'))->toBe(0.6);
});
