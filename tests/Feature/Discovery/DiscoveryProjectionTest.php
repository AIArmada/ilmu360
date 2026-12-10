<?php

declare(strict_types=1);

use App\Features\Discovery\Actions\SyncDiscoveryProjectionsAction;
use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Discovery\Models\EventDiscoveryProjection;
use App\Features\Discovery\Models\EventOccurrenceDiscovery;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

it('projects a public event and its occurrences', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $event = Event::factory()->create([
        'title' => 'Projection Majlis Pertama',
        'institution_id' => $institution->getKey(),
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
    ]);

    app(DiscoveryProjectionSync::class)->syncEvent((string) $event->getKey());

    $projection = EventDiscoveryProjection::query()->whereKey($event->getKey())->firstOrFail();
    $occurrences = EventOccurrenceDiscovery::query()->where('event_id', $event->getKey())->get();

    expect($projection->getAttribute('effective_title'))->toBe('Projection Majlis Pertama')
        ->and((string) $projection->getAttribute('institution_id'))->toBe((string) $institution->getKey())
        ->and((int) $projection->getAttribute('saves_count'))->toBe(0)
        ->and((int) $projection->getAttribute('revision'))->toBeGreaterThan(0)
        ->and($occurrences)->toHaveCount(1)
        ->and((string) $occurrences[0]->getAttribute('effective_title'))->toBe('Projection Majlis Pertama')
        ->and($occurrences[0]->getAttribute('starts_at') !== null)->toBeTrue()
        ->and($occurrences[0]->getAttribute('effective_end_at') !== null)->toBeTrue();
});

it('does not project unpublished events', function (): void {
    $event = Event::factory()->create([
        'status' => 'draft',
        'visibility' => 'public',
        'published_at' => null,
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);

    app(DiscoveryProjectionSync::class)->syncEvent((string) $event->getKey());

    expect(EventDiscoveryProjection::query()->whereKey($event->getKey())->exists())->toBeFalse();
});

it('resolves venue geography into the event projection', function (): void {
    $country = ensureTestMalaysiaCountry();
    $geography = createTestPackageGeography('Selangor', 'Petaling', 'Petaling Jaya', country: $country);
    $venue = Venue::factory()->create(['status' => 'verified', 'visibility' => 'public']);
    syncPrimaryAddressForTest($venue, [
        'country_id' => (string) $country->getKey(),
        'state_id' => (string) $geography['state']->getKey(),
        'latitude' => 3.15,
        'longitude' => 101.65,
        'line1' => '1 Jalan Proyeksi',
    ]);

    $event = Event::factory()->create([
        'default_venue_id' => $venue->getKey(),
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);

    app(DiscoveryProjectionSync::class)->syncEvent((string) $event->getKey());

    $projection = EventDiscoveryProjection::query()->whereKey($event->getKey())->firstOrFail();

    expect((string) $projection->getAttribute('country_id'))->toBe((string) $country->getKey())
        ->and((string) $projection->getAttribute('state_id'))->toBe((string) $geography['state']->getKey())
        ->and($projection->getAttribute('location_point') !== null)->toBeTrue();
});

it('projects audience, link and role facets', function (): void {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    $now = now();
    $picId = (string) Person::factory()->create(['status' => 'verified'])->getKey();

    DB::table('event_audiences')->insert([
        ['id' => (string) Illuminate\Support\Str::uuid(), 'event_id' => $event->getKey(), 'audience_type' => 'gender', 'value' => 'female', 'created_at' => $now, 'updated_at' => $now],
        ['id' => (string) Illuminate\Support\Str::uuid(), 'event_id' => $event->getKey(), 'audience_type' => 'age_group', 'value' => 'adults', 'created_at' => $now, 'updated_at' => $now],
        ['id' => (string) Illuminate\Support\Str::uuid(), 'event_id' => $event->getKey(), 'audience_type' => 'religion', 'value' => 'muslim_only', 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('event_audience_profiles')->insert([
        'id' => (string) Illuminate\Support\Str::uuid(), 'event_id' => $event->getKey(), 'is_child_friendly' => true, 'created_at' => $now, 'updated_at' => $now,
    ]);
    DB::table('event_links')->insert([
        ['id' => (string) Illuminate\Support\Str::uuid(), 'event_id' => $event->getKey(), 'link_type' => 'external', 'url' => 'https://example.test', 'visibility' => 'public', 'created_at' => $now, 'updated_at' => $now],
        ['id' => (string) Illuminate\Support\Str::uuid(), 'event_id' => $event->getKey(), 'link_type' => 'streaming', 'url' => 'https://live.example.test', 'visibility' => 'public', 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('event_involvements')->insert([
        'id' => (string) Illuminate\Support\Str::uuid(), 'event_id' => $event->getKey(), 'involveable_type' => 'person', 'involveable_id' => $picId,
        'role_code' => 'person_in_charge', 'status' => 'active', 'visibility' => 'public', 'created_at' => $now, 'updated_at' => $now,
    ]);

    app(DiscoveryProjectionSync::class)->syncEvent((string) $event->getKey());

    $projection = EventDiscoveryProjection::query()->whereKey($event->getKey())->firstOrFail();

    expect($projection->getAttribute('genders'))->toContain('female')
        ->and($projection->getAttribute('age_groups'))->toContain('adults')
        ->and($projection->getAttribute('is_muslim_only'))->toBeTrue()
        ->and($projection->getAttribute('children_flags'))->toContain(true)
        ->and($projection->getAttribute('has_event_url'))->toBeTrue()
        ->and($projection->getAttribute('has_live_url'))->toBeTrue()
        ->and($projection->getAttribute('person_in_charge_ids'))->toContain($picId);
});

it('backfills projections in keyset chunks', function (): void {
    foreach (range(1, 3) as $index) {
        Event::factory()->create([
            'title' => 'Backfill Majlis '.$index,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(),
        ]);
    }

    EventDiscoveryProjection::query()->delete();

    $sync = app(SyncDiscoveryProjectionsAction::class);
    $first = $sync->backfillChunk(2);

    expect($first['processed'])->toBe(2)
        ->and($first['last_id'])->not->toBeNull()
        ->and(EventDiscoveryProjection::query()->count())->toBe(2);

    $second = $sync->backfillChunk(2, $first['last_id']);

    expect($second['processed'])->toBe(1)
        ->and(EventDiscoveryProjection::query()->count())->toBe(3);
});

it('rolls back projections with the surrounding transaction', function (): void {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);

    EventDiscoveryProjection::query()->whereKey($event->getKey())->delete();

    expect(EventDiscoveryProjection::query()->whereKey($event->getKey())->exists())->toBeFalse();

    DB::beginTransaction();

    try {
        app(DiscoveryProjectionSync::class)->syncEvent((string) $event->getKey());

        expect(EventDiscoveryProjection::query()->whereKey($event->getKey())->exists())->toBeTrue();
    } finally {
        DB::rollBack();
    }

    expect(EventDiscoveryProjection::query()->whereKey($event->getKey())->exists())->toBeFalse();
});

it('refreshes projections when an occurrence changes through the canonical observer path', function (): void {
    $event = Event::factory()->create([
        'title' => 'Observer Majlis',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);

    $occurrence = $event->occurrences()->firstOrFail();
    $occurrence->forceFill(['title' => 'Observer Majlis Baharu'])->save();

    $projection = EventOccurrenceDiscovery::query()
        ->where('occurrence_id', $occurrence->getKey())
        ->first();

    expect($projection)->not->toBeNull()
        ->and((string) $projection->getAttribute('effective_title'))->toBe('Observer Majlis Baharu');
});

it('removes projections when the source event is gone', function (): void {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);

    app(DiscoveryProjectionSync::class)->syncEvent((string) $event->getKey());

    expect(EventDiscoveryProjection::query()->whereKey($event->getKey())->exists())->toBeTrue();

    DB::table('events')->where('id', $event->getKey())->delete();

    app(DiscoveryProjectionSync::class)->syncEvent((string) $event->getKey());

    expect(EventDiscoveryProjection::query()->whereKey($event->getKey())->exists())->toBeFalse()
        ->and(EventOccurrenceDiscovery::query()->where('event_id', $event->getKey())->exists())->toBeFalse();
});


it('rolls back the whole rebuild when occurrence replacement fails', function (): void {
    $event = Event::factory()->create([
        'title' => 'Atomic Projection Original',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    $eventId = (string) $event->getKey();
    $occurrenceId = (string) $event->occurrences()->firstOrFail()->getKey();

    DB::table('events')->where('id', $eventId)->update(['title' => 'Atomic Projection Changed']);

    $fail = true;
    DB::listen(function (QueryExecuted $query) use (&$fail): void {
        if ($fail && str_contains($query->sql, 'delete from "event_occurrence_discovery"')) {
            $fail = false;

            throw new RuntimeException('injected occurrence replacement failure');
        }
    });

    expect(fn () => app(DiscoveryProjectionSync::class)->syncEvent($eventId))
        ->toThrow(RuntimeException::class, 'injected occurrence replacement failure')
        ->and(EventDiscoveryProjection::query()->whereKey($eventId)->value('effective_title'))->toBe('Atomic Projection Original')
        ->and(EventOccurrenceDiscovery::query()->whereKey($occurrenceId)->exists())->toBeTrue();

    app(DiscoveryProjectionSync::class)->syncEvent($eventId);

    expect(EventDiscoveryProjection::query()->whereKey($eventId)->value('effective_title'))->toBe('Atomic Projection Changed')
        ->and(EventOccurrenceDiscovery::query()->whereKey($occurrenceId)->exists())->toBeTrue();
});

it('clears obsolete projected geography when the source no longer resolves an address', function (): void {
    $event = Event::factory()->create([
        'institution_id' => null,
        'default_venue_id' => null,
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    $eventId = (string) $event->getKey();

    DB::table('event_locations')->where('event_id', $eventId)->delete();
    DB::table('events')->where('id', $eventId)->update(['institution_id' => null, 'default_venue_id' => null]);
    DB::table('event_discovery_projections')->where('event_id', $eventId)->update([
        'location_point' => DB::raw('ST_SetSRID(ST_MakePoint(101.65, 3.15), 4326)::geography'),
    ]);

    expect(EventDiscoveryProjection::query()->whereKey($eventId)->value('location_point'))->not->toBeNull();

    app(DiscoveryProjectionSync::class)->syncEvent($eventId);

    expect(EventDiscoveryProjection::query()->whereKey($eventId)->value('location_point'))->toBeNull();
});
