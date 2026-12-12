<?php

declare(strict_types=1);

use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Support\EventListingFilterState;
use Tests\TestCase;

pest()->extend(TestCase::class);

it('normalizes shared URL and control state through one canonical implementation', function (): void {
    $raw = [
        'search' => '  Kuliah Maghrib  ',
        'language_codes' => ['ms', '', ['invalid']],
        'gender' => 'all',
        'children_allowed' => '0',
        'radius_km' => 5000,
        'sort' => 'unknown',
        'time_scope' => 'unknown',
        'timing_mode' => TimingMode::Absolute->value,
        'starts_time_from' => '08:30',
        'prayer_time' => ['subuh'],
    ];

    $url = EventListingFilterState::fromUrl($raw);
    $controls = EventListingFilterState::fromControls($raw);

    expect($url)->toBe($controls)
        ->and($url['search'])->toBe('Kuliah Maghrib')
        ->and($url['language_codes'])->toBe(['ms'])
        ->and($url['children_allowed'])->toBeFalse()
        ->and($url['radius_km'])->toBe(1000)
        ->and($url['sort'])->toBe('time')
        ->and($url['time_scope'])->toBe('upcoming')
        ->and($url['prayer_time'])->toBe([])
        ->and($url['starts_time_from'])->toBe('08:30');
});

it('preserves explicit shared URL clock ranges while clearing inactive control ranges', function (): void {
    $raw = ['starts_time_from' => '09:00', 'starts_time_until' => '12:00'];

    expect(EventListingFilterState::fromUrl($raw)['starts_time_from'])->toBe('09:00')
        ->and(EventListingFilterState::fromUrl($raw)['starts_time_until'])->toBe('12:00')
        ->and(EventListingFilterState::fromControls($raw)['starts_time_from'])->toBeNull()
        ->and(EventListingFilterState::fromControls($raw)['starts_time_until'])->toBeNull();
});
