<?php

declare(strict_types=1);

use AIArmada\Seating\Features\Maps\Models\SeatMap;
use App\Features\Events\Actions\Authoring\SyncEventSeatMapsAction;
use App\Features\Events\Models\Event;
use Illuminate\Validation\ValidationException;

it('attaches unassigned maps and preserves deselected maps', function (): void {
    $event = Event::factory()->create();
    $otherEvent = Event::factory()->create();

    $kept = SeatMap::factory()->create([
        'seatable_type' => $event->getMorphClass(),
        'seatable_id' => $event->getKey(),
    ]);
    $stale = SeatMap::factory()->create([
        'seatable_type' => $event->getMorphClass(),
        'seatable_id' => $event->getKey(),
    ]);
    $adopted = SeatMap::factory()->create();
    $untouched = SeatMap::factory()->create([
        'seatable_type' => $otherEvent->getMorphClass(),
        'seatable_id' => $otherEvent->getKey(),
    ]);

    app(SyncEventSeatMapsAction::class)->handle($event, [$kept->id, $adopted->id]);

    expect($kept->refresh()->seatable_type)->toBe($event->getMorphClass())
        ->and($kept->seatable_id)->toBe($event->getKey())
        ->and($adopted->refresh()->seatable_type)->toBe($event->getMorphClass())
        ->and($adopted->seatable_id)->toBe($event->getKey())
        ->and($stale->refresh()->seatable_type)->toBeNull()
        ->and($stale->seatable_id)->toBeNull()
        ->and($event->seatMaps()->pluck('id')->sort()->values()->all())->toBe(collect([$kept->id, $adopted->id])->sort()->values()->all())
        ->and($untouched->refresh()->seatable_id)->toBe($otherEvent->getKey());
});

it('detaches every seat map without deleting it when the selection is empty', function (): void {
    $event = Event::factory()->create();

    $first = SeatMap::factory()->create([
        'seatable_type' => $event->getMorphClass(),
        'seatable_id' => $event->getKey(),
    ]);
    $second = SeatMap::factory()->create([
        'seatable_type' => $event->getMorphClass(),
        'seatable_id' => $event->getKey(),
    ]);

    app(SyncEventSeatMapsAction::class)->handle($event, []);

    expect(SeatMap::query()->whereKey([$first->id, $second->id])->count())->toBe(2)
        ->and($first->refresh()->seatable_id)->toBeNull()
        ->and($second->refresh()->seatable_id)->toBeNull()
        ->and($event->seatMaps()->count())->toBe(0);
});

it('preserves selected maps when a replacement contains an invalid or unavailable identity', function (string $invalidId): void {
    $event = Event::factory()->create();
    $map = SeatMap::factory()->create([
        'seatable_type' => $event->getMorphClass(),
        'seatable_id' => $event->getKey(),
    ]);

    expect(fn () => app(SyncEventSeatMapsAction::class)->handle($event, [$invalidId]))
        ->toThrow(ValidationException::class)
        ->and($event->seatMaps()->whereKey($map->getKey())->exists())->toBeTrue();
})->with(['invalid', '0195b86a-3c15-73fa-a2d8-5a45f6a7f701']);

it('rejects cross-event reassignment without changing either event', function (): void {
    $event = Event::factory()->create();
    $other = Event::factory()->create();
    $existing = SeatMap::factory()->create([
        'seatable_type' => $event->getMorphClass(),
        'seatable_id' => $event->getKey(),
    ]);
    $foreign = SeatMap::factory()->create([
        'seatable_type' => $other->getMorphClass(),
        'seatable_id' => $other->getKey(),
    ]);

    expect(fn () => app(SyncEventSeatMapsAction::class)->handle($event, [$foreign->id]))
        ->toThrow(ValidationException::class)
        ->and($existing->refresh()->seatable_id)->toBe($event->getKey())
        ->and($foreign->refresh()->seatable_id)->toBe($other->getKey());
});
