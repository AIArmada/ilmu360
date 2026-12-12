<?php

declare(strict_types=1);

use App\Features\Discovery\Actions\ProcessDiscoveryProjectionOutboxAction;
use App\Features\Discovery\Actions\SyncDiscoveryProjectionsAction;
use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Discovery\Models\DiscoveryProjectionOutboxEntry;
use App\Features\Discovery\Models\EventDiscoveryProjection;
use App\Features\Events\Models\Event;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function outboxPublicEvent(): Event
{
    return Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
}

it('processes an enqueued projection rebuild', function (): void {
    $event = outboxPublicEvent();

    EventDiscoveryProjection::query()->whereKey($event->getKey())->delete();
    app(DiscoveryProjectionSync::class)->enqueueEvent((string) $event->getKey());

    $processed = app(ProcessDiscoveryProjectionOutboxAction::class)->handle(10);

    expect($processed)->toBe(1)
        ->and(EventDiscoveryProjection::query()->whereKey($event->getKey())->exists())->toBeTrue()
        ->and(DiscoveryProjectionOutboxEntry::query()->where('status', 'completed')->count())->toBe(1);
});

it('deduplicates pending entries for the same revision', function (): void {
    $event = outboxPublicEvent();

    app(DiscoveryProjectionSync::class)->enqueueEvent((string) $event->getKey());
    app(DiscoveryProjectionSync::class)->enqueueEvent((string) $event->getKey());

    expect(DiscoveryProjectionOutboxEntry::query()->where('event_id', $event->getKey())->whereIn('status', ['pending', 'processing'])->count())->toBe(1);
});

it('rebuilds the latest authoritative state when a queued revision is older', function (): void {
    $event = outboxPublicEvent();
    app(DiscoveryProjectionSync::class)->enqueueEvent((string) $event->getKey());

    DB::table('event_occurrences')->where('event_id', $event->getKey())->update([
        'title' => 'Stale Guard Baharu',
        'updated_at' => now()->addMinute(),
    ]);

    $processed = app(ProcessDiscoveryProjectionOutboxAction::class)->handle(10);

    $row = DB::table('event_occurrence_discovery')
        ->where('event_id', $event->getKey())
        ->value('effective_title');

    expect($processed)->toBe(1)
        ->and($row)->toBe('Stale Guard Baharu');
});

it('tombstones projections when the source event is deleted', function (): void {
    $event = outboxPublicEvent();
    $eventId = (string) $event->getKey();

    expect(EventDiscoveryProjection::query()->whereKey($eventId)->exists())->toBeTrue();

    DB::table('events')->where('id', $eventId)->delete();
    app(DiscoveryProjectionSync::class)->enqueueEvent($eventId);
    app(ProcessDiscoveryProjectionOutboxAction::class)->handle(10);

    expect(EventDiscoveryProjection::query()->whereKey($eventId)->exists())->toBeFalse();
});

it('reclaims expired processing leases', function (): void {
    $event = outboxPublicEvent();

    $entry = DiscoveryProjectionOutboxEntry::query()->create([
        'id' => (string) Str::uuid(),
        'event_id' => (string) $event->getKey(),
        'revision' => app(SyncDiscoveryProjectionsAction::class)->sourceRevision((string) $event->getKey()),
        'status' => 'processing',
        'attempts' => 1,
        'claim_token' => (string) Str::uuid(),
        'claimed_at' => Carbon::now()->subMinutes(5),
        'available_at' => Carbon::now()->subMinutes(5),
    ]);

    EventDiscoveryProjection::query()->whereKey($event->getKey())->delete();

    $processed = app(ProcessDiscoveryProjectionOutboxAction::class)->handle(10);

    expect($processed)->toBe(1)
        ->and($entry->fresh()->status)->toBe('completed')
        ->and(EventDiscoveryProjection::query()->whereKey($event->getKey())->exists())->toBeTrue();
});

it('retries failed projections with backoff instead of completing them', function (): void {
    $event = outboxPublicEvent();
    app(DiscoveryProjectionSync::class)->enqueueEvent((string) $event->getKey());

    $failing = Mockery::mock(DiscoveryProjectionSync::class);
    $failing->shouldReceive('syncEvent')->once()->andThrow(new RuntimeException('projection boom'));
    app()->instance(DiscoveryProjectionSync::class, $failing);

    $processed = app(ProcessDiscoveryProjectionOutboxAction::class)->handle(10);

    $entry = DiscoveryProjectionOutboxEntry::query()->where('event_id', $event->getKey())->firstOrFail();

    expect($processed)->toBe(1)
        ->and($entry->status)->toBe('pending')
        ->and($entry->attempts)->toBe(1)
        ->and($entry->last_error)->toContain('projection boom')
        ->and(Carbon::parse($entry->available_at)->isFuture())->toBeTrue();
});

it('does not claim rows locked by another connection', function (): void {
    $event = outboxPublicEvent();
    $entryId = (string) Str::uuid();

    config()->set('database.connections.pgsql2', config('database.connections.pgsql'));
    DB::purge('pgsql2');

    DB::connection('pgsql2')->table('discovery_projection_outbox')->insert([
        'id' => $entryId,
        'event_id' => (string) $event->getKey(),
        'revision' => app(SyncDiscoveryProjectionsAction::class)->sourceRevision((string) $event->getKey()),
        'status' => 'pending',
        'attempts' => 0,
        'available_at' => Carbon::now(),
        'created_at' => Carbon::now(),
        'updated_at' => Carbon::now(),
    ]);

    DB::connection('pgsql2')->beginTransaction();

    try {
        DB::connection('pgsql2')->table('discovery_projection_outbox')
            ->where('id', $entryId)
            ->lockForUpdate()
            ->first();

        $processed = app(ProcessDiscoveryProjectionOutboxAction::class)->handle(10);

        expect($processed)->toBe(0);
    } finally {
        DB::connection('pgsql2')->rollBack();
    }

    expect(app(ProcessDiscoveryProjectionOutboxAction::class)->handle(10))->toBe(1);
});


it('does not lose another change while the earlier rebuild is processing', function (): void {
    $event = outboxPublicEvent();
    $eventId = (string) $event->getKey();
    app(DiscoveryProjectionSync::class)->enqueueEvent($eventId);

    DiscoveryProjectionOutboxEntry::query()->where('event_id', $eventId)->update([
        'status' => 'processing',
        'attempts' => 1,
        'claim_token' => (string) Str::uuid(),
        'claimed_at' => now(),
    ]);

    app(DiscoveryProjectionSync::class)->enqueueEvent($eventId);
    app(DiscoveryProjectionSync::class)->enqueueEvent($eventId);

    expect(DiscoveryProjectionOutboxEntry::query()->where('event_id', $eventId)->where('status', 'processing')->count())->toBe(1)
        ->and(DiscoveryProjectionOutboxEntry::query()->where('event_id', $eventId)->where('status', 'pending')->count())->toBe(1);
});
