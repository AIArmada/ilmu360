<?php

declare(strict_types=1);

use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Events\Data\EventFormat;
use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Events\Api\EventScheduleReads;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function projectionParityEvent(string $title, string $startsAt, array $attributes = []): Event
{
    $starts = Carbon::parse($startsAt, 'UTC');

    return Event::factory()->create([
        'title' => $title,
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => $starts,
        'ends_at' => $starts->copy()->addHour(),
        ...$attributes,
    ]);
}

/**
 * @return list<string>
 */
function projectionParityIds(array $result): array
{
    return array_column($result['rows'], 'event_id');
}

it('matches normalized ordering for upcoming, past and popular schedule pages', function (): void {
    $this->travelTo(Carbon::parse('2026-12-08 17:00:00', 'UTC'));

    try {
        $earlier = projectionParityEvent('Parity Majlis Earlier', '2026-12-08 13:00:00');
        $later = projectionParityEvent('Parity Majlis Later', '2026-12-08 15:00:00');
        $upcoming = projectionParityEvent('Parity Majlis Upcoming', '2026-12-09 10:00:00');
        $ids = [(string) $earlier->getKey(), (string) $later->getKey(), (string) $upcoming->getKey()];

        Bookmark::factory()->create([
            'bookmarker_type' => (string) (new App\Models\User)->getMorphClass(),
            'bookmarker_id' => (string) App\Models\User::factory()->create()->getKey(),
            'bookmarkable_type' => $earlier->getMorphClass(),
            'bookmarkable_id' => $earlier->getKey(),
        ]);

        app(DiscoveryProjectionSync::class)->syncEvent((string) $earlier->getKey());

        $reader = app(EventScheduleReads::class);
        $read = static fn (array $filters, string $sort = 'time'): array => $reader->paginatePublicScheduleOccurrences(
            null,
            ['matching_event_id' => $ids, ...$filters],
            1,
            12,
            $sort,
        );

        expect(projectionParityIds($read(['time_scope' => 'all'])))->toBe($ids)
            ->and(projectionParityIds($read(['time_scope' => 'past'])))->toBe([$ids[1], $ids[0]])
            ->and(projectionParityIds($read(['time_scope' => 'upcoming'])))->toBe([$ids[2]])
            ->and(projectionParityIds($read(['time_scope' => 'past'], 'popular')))->toBe([$ids[0], $ids[1]])
            ->and($read(['time_scope' => 'past'])['total'])->toBe(2);
    } finally {
        $this->travelBack();
    }
});

it('matches direct and fuzzy text search through projections', function (): void {
    $this->travelTo(Carbon::parse('2026-12-08 17:00:00', 'UTC'));

    try {
        $institution = Institution::factory()->create(['name' => 'Parity Institution Unik', 'status' => 'verified']);
        $older = projectionParityEvent('Parity Kuliah Maghrib', '2026-12-09 10:00:00', ['institution_id' => $institution->getKey()]);
        $other = projectionParityEvent('Parity Kuliah Subuh', '2026-12-09 11:00:00');
        $ids = [(string) $older->getKey(), (string) $other->getKey()];

        $reader = app(EventScheduleReads::class);

        $direct = $reader->paginatePublicScheduleOccurrences(
            'Kuliah Maghrib',
            ['matching_event_id' => $ids, 'time_scope' => 'all'],
            1,
            12,
            'relevance',
        );

        expect(projectionParityIds($direct))->toBe([$ids[0], $ids[1]])
            ->and($direct['total'])->toBe(2);

        $institutionSearch = $reader->paginatePublicScheduleOccurrences(
            'Institution Unik',
            ['matching_event_id' => $ids, 'time_scope' => 'all'],
            1,
            12,
            'relevance',
        );

        expect(projectionParityIds($institutionSearch))->toBe([$ids[0]]);

        $institutionExcluded = $reader->paginatePublicScheduleOccurrences(
            'Institution Unik',
            ['matching_event_id' => $ids, 'time_scope' => 'all', 'search_include_institutions' => false],
            1,
            12,
            'relevance',
        );

        expect($institutionExcluded['total'])->toBe(0);

        $fuzzy = $reader->paginatePublicScheduleOccurrences(
            'Kuliah Magribh',
            ['matching_event_id' => $ids, 'time_scope' => 'all'],
            1,
            12,
            'relevance',
        );

        expect(projectionParityIds($fuzzy))->toContain($ids[0]);
    } finally {
        $this->travelBack();
    }
});

it('matches geography and speaker filters through projections', function (): void {
    $this->travelTo(Carbon::parse('2026-12-08 17:00:00', 'UTC'));

    try {
        $country = ensureTestMalaysiaCountry();
        $geography = createTestPackageGeography('Selangor', 'Petaling', 'Petaling Jaya', country: $country);
        $venue = Venue::factory()->create(['status' => 'verified', 'visibility' => 'public']);
        syncPrimaryAddressForTest($venue, [
            'country_id' => (string) $country->getKey(),
            'state_id' => (string) $geography['state']->getKey(),
            'latitude' => 3.15,
            'longitude' => 101.65,
            'line1' => '1 Jalan Parity',
            'area_assignments' => ['administrative_district' => (string) $geography['district']->getKey()],
        ]);

        $speaker = Person::factory()->create(['status' => 'verified']);
        $matched = projectionParityEvent('Parity Geo Majlis', '2026-12-09 10:00:00', [
            'default_venue_id' => $venue->getKey(),
            'delivery_mode' => EventFormat::InPerson->value,
        ]);
        $unmatched = projectionParityEvent('Parity Geo Lain', '2026-12-09 11:00:00', [
            'delivery_mode' => EventFormat::Online->value,
        ]);
        $ids = [(string) $matched->getKey(), (string) $unmatched->getKey()];

        DB::table('event_involvements')->insert([
            'id' => (string) Str::uuid(),
            'event_id' => $matched->getKey(),
            'involveable_type' => 'person',
            'involveable_id' => $speaker->getKey(),
            'role_code' => 'speaker',
            'status' => 'active',
            'visibility' => 'public',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(DiscoveryProjectionSync::class)->syncEvent((string) $matched->getKey());

        $reader = app(EventScheduleReads::class);
        $read = static fn (array $filters, ?float $lat = null, ?float $lng = null, ?int $radiusKm = null, string $sort = 'time'): array => $reader->paginatePublicScheduleOccurrences(
            null,
            ['matching_event_id' => $ids, ...$filters],
            1,
            12,
            $sort,
            $lat,
            $lng,
            $radiusKm,
        );

        expect(projectionParityIds($read(['time_scope' => 'all', 'state_id' => (string) $geography['state']->getKey()])))->toBe([$ids[0]])
            ->and(projectionParityIds($read(['time_scope' => 'all', 'area_assignments' => ['administrative_district' => (string) $geography['district']->getKey()]])))->toBe([$ids[0]])
            ->and(projectionParityIds($read(['time_scope' => 'all', 'person_ids' => [(string) $speaker->getKey()]])))->toBe([$ids[0]])
            ->and(projectionParityIds($read(['time_scope' => 'all'], 3.15, 101.65, 5, 'distance')))->toBe([$ids[0]]);

        $hybrid = projectionParityEvent('Parity Geo Hybrid', '2026-12-09 12:00:00', [
            'default_venue_id' => $venue->getKey(),
            'delivery_mode' => EventFormat::Hybrid->value,
        ]);

        expect(projectionParityIds($read(['time_scope' => 'all', 'matching_event_id' => [(string) $hybrid->getKey()]], 3.15, 101.65, 5, 'distance')))->toBe([(string) $hybrid->getKey()])
            ->and(projectionParityIds($read(['time_scope' => 'all', 'matching_event_id' => [$ids[1]]], 3.15, 101.65, 5, 'distance')))->toBeEmpty();
    } finally {
        $this->travelBack();
    }
});

it('matches prayer-time and absolute clock filters through projections', function (): void {
    $this->travelTo(Carbon::parse('2026-12-08 17:00:00', 'UTC'));
    request()->headers->set('X-Timezone', 'Asia/Kuala_Lumpur');

    try {
        $prayer = projectionParityEvent('Parity Prayer Majlis', '2026-12-09 10:00:00', ['timing_mode' => 'prayer_relative']);
        $plain = projectionParityEvent('Parity Plain Majlis', '2026-12-09 11:00:00', ['timing_mode' => 'absolute']);
        $ids = [(string) $prayer->getKey(), (string) $plain->getKey()];

        DB::table('event_time_expressions')->insert([
            'id' => (string) Str::uuid(),
            'event_id' => $prayer->getKey(),
            'event_occurrence_id' => $prayer->occurrences()->firstOrFail()->getKey(),
            'time_mode' => 'prayer_relative',
            'anchor_type' => 'prayer',
            'anchor_code' => 'maghrib',
            'relation' => 'after',
            'display_label' => 'Selepas Maghrib',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(DiscoveryProjectionSync::class)->syncEvent((string) $prayer->getKey());

        $reader = app(EventScheduleReads::class);
        $read = static fn (array $filters): array => $reader->paginatePublicScheduleOccurrences(
            null,
            ['matching_event_id' => $ids, ...$filters],
            1,
            12,
        );

        expect(projectionParityIds($read(['time_scope' => 'all', 'prayer_time' => ['maghrib']])))->toBe([$ids[0]])
            ->and(projectionParityIds($read(['time_scope' => 'all', 'timing_mode' => 'prayer_relative'])))->toBe([$ids[0]])
            ->and(projectionParityIds($read(['time_scope' => 'all', 'timing_mode' => 'absolute'])))->toBe([$ids[1]]);

        $daytime = projectionParityEvent('Parity Clock Day', '2026-12-09 07:00:00', ['timing_mode' => 'absolute']);
        $night = projectionParityEvent('Parity Clock Night', '2026-12-09 18:30:00', ['timing_mode' => 'absolute']);
        $clockIds = [(string) $daytime->getKey(), (string) $night->getKey()];

        $clockRead = static fn (): array => $reader->paginatePublicScheduleOccurrences(
            null,
            ['matching_event_id' => $clockIds, 'time_scope' => 'all', 'timing_mode' => 'absolute', 'starts_time_from' => '14:00', 'starts_time_until' => '16:00'],
            1,
            12,
        );

        expect(projectionParityIds($clockRead()))->toBe([$clockIds[0]]);
    } finally {
        request()->headers->remove('X-Timezone');
        $this->travelBack();
    }
});
