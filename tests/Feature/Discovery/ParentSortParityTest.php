<?php

declare(strict_types=1);

use App\Features\Discovery\Services\EventSearchService;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

function parentSortEvent(string $title, string $startsAt, array $attributes = []): Event
{
    $starts = Carbon::parse($startsAt, 'UTC');

    return Event::factory()->create([
        'title' => $title,
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => $starts,
        'ends_at' => $starts->copy()->addHour(),
        'default_venue_id' => null,
        ...$attributes,
    ]);
}

it('orders parent past time newest-first and upcoming oldest-first', function (): void {
    $this->travelTo(Carbon::parse('2026-12-08 17:00:00', 'UTC'));

    try {
        $earlier = parentSortEvent('Parent Sort Earlier', '2026-12-08 13:00:00');
        $later = parentSortEvent('Parent Sort Later', '2026-12-08 15:00:00');
        $ids = [(string) $earlier->getKey(), (string) $later->getKey()];

        $read = static fn (array $filters, string $sort = 'time'): array => app(EventSearchService::class)
            ->searchIds(null, ['matching_event_id' => $ids, ...$filters], 12, $sort)->eventIds;

        expect($read(['time_scope' => 'past']))->toBe([$ids[1], $ids[0]])
            ->and($read(['time_scope' => 'all']))->toBe($ids)
            ->and($read(['time_scope' => 'past'], 'popular'))->toBe([$ids[1], $ids[0]]);
    } finally {
        $this->travelBack();
    }
});

it('breaks equal-start parent ties by title in the scope direction', function (): void {
    $this->travelTo(Carbon::parse('2026-12-08 17:00:00', 'UTC'));

    try {
        $beta = parentSortEvent('Parent Tie Beta', '2026-12-09 10:00:00');
        $alpha = parentSortEvent('Parent Tie Alpha', '2026-12-09 10:00:00');
        $ids = [(string) $beta->getKey(), (string) $alpha->getKey()];

        $read = static fn (array $filters): array => app(EventSearchService::class)
            ->searchIds(null, ['matching_event_id' => $ids, ...$filters], 12, 'time')->eventIds;

        expect($read(['time_scope' => 'upcoming']))->toBe([$ids[1], $ids[0]])
            ->and($read(['time_scope' => 'all']))->toBe([$ids[1], $ids[0]]);
    } finally {
        $this->travelBack();
    }
});

it('orders parent past relevance newest-first within the same title tier', function (): void {
    $this->travelTo(Carbon::parse('2026-12-08 17:00:00', 'UTC'));

    try {
        $older = parentSortEvent('Parent Relevance Majlis Older', '2026-12-08 13:00:00');
        $newer = parentSortEvent('Parent Relevance Majlis Newer', '2026-12-08 15:00:00');
        $ids = [(string) $older->getKey(), (string) $newer->getKey()];

        $result = app(EventSearchService::class)->searchIds(
            'Majlis',
            ['matching_event_id' => $ids, 'time_scope' => 'past'],
            12,
            'relevance',
        )->eventIds;

        expect($result)->toBe([$ids[1], $ids[0]]);
    } finally {
        $this->travelBack();
    }
});

it('preserves fuzzy best-match surfacing in parent relevance search', function (): void {
    $this->travelTo(Carbon::parse('2026-12-08 17:00:00', 'UTC'));

    try {
        $older = parentSortEvent('Parent Fuzzy Majlis Older', '2026-12-08 13:00:00');
        $newer = parentSortEvent('Parent Fuzzy Majlis Newer', '2026-12-08 15:00:00');
        $ids = [(string) $older->getKey(), (string) $newer->getKey()];

        $result = app(EventSearchService::class)->searchIds(
            'Majlisss',
            ['matching_event_id' => $ids, 'time_scope' => 'all'],
            12,
            'relevance',
        )->eventIds;

        expect($result)->toContain($ids[0], $ids[1]);
    } finally {
        $this->travelBack();
    }
});

it('orders parent nearby past ties newest-first at equal distance', function (): void {
    if (Schema::hasColumn(AIArmada\Addressing\Support\AddressingTableResolver::resolve('addresses'), 'location') === false) {
        $this->markTestSkipped('Requires a migrated PostGIS geography column.');
    }

    $this->travelTo(Carbon::parse('2026-12-08 17:00:00', 'UTC'));

    try {
        config()->set('addressing.features.spatial.postgis', true);
        config()->set('scout.driver', 'database');

        $institution = Institution::factory()->create(['status' => 'verified']);
        syncPrimaryAddressForTest($institution, ['latitude' => 3.15, 'longitude' => 101.65]);

        $older = parentSortEvent('Parent Nearby Older', '2026-12-08 13:00:00', ['institution_id' => $institution->getKey()]);
        $newer = parentSortEvent('Parent Nearby Newer', '2026-12-08 15:00:00', ['institution_id' => $institution->getKey()]);
        $ids = [(string) $older->getKey(), (string) $newer->getKey()];

        $result = app(EventSearchService::class)->searchNearbyIds(
            lat: 3.15,
            lng: 101.65,
            radiusKm: 5,
            filters: ['matching_event_id' => $ids, 'time_scope' => 'past'],
            perPage: 12,
        )->eventIds;

        expect($result)->toBe([$ids[1], $ids[0]]);
    } finally {
        $this->travelBack();
    }
});
