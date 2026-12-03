<?php

use App\Features\Events\EntryPoints\Http\Data\EventPayloadData;
use App\Features\Events\Models\Event;
use App\Features\References\Models\Reference;
use Illuminate\Support\Facades\DB;

it('keeps the stable event payload fields serialized at the API boundary', function () {
    $event = Event::factory()->featured()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
        'timing_mode' => 'absolute',
    ]);

    expect($event->displayOccurrence?->is_featured)->toBeTrue();

    $payload = EventPayloadData::fromModel($event)->toArray();

    expect($payload)
        ->toHaveKey('id', $event->id)
        ->toHaveKey('status', 'approved')
        ->not->toHaveKey('is_featured')
        ->toHaveKey('event_categories')
        ->toHaveKey('change_announcements')
        ->toHaveKey('replacement_event')
        ->toHaveKey('display_occurrence')
        ->and($payload['display_occurrence'])->toHaveKey('is_featured', true);
});

it('serializes package-native event fields', function () {
    $event = Event::factory()->create([
        'delivery_mode' => 'online',
        'default_venue_id' => null,
    ]);

    $payload = EventPayloadData::fromModel($event)->toArray();

    expect($payload)
        ->toHaveKey('delivery_mode', 'online')
        ->toHaveKey('default_venue_id');
});

it('batch loads occurrence reference authors without per-reference queries', function (): void {
    $event = Event::factory()->featured()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
        'timing_mode' => 'absolute',
    ]);

    $occurrence = $event->displayOccurrence()->firstOrFail();
    $references = Reference::factory()->count(3)->withAuthors(1)->create();

    foreach ($references as $index => $reference) {
        $occurrence->references()->create([
            'event_id' => $event->getKey(),
            'referenceable_type' => $reference->getMorphClass(),
            'referenceable_id' => $reference->getKey(),
            'reference_type' => 'book',
            'title' => $reference->title,
            'visibility' => 'public',
            'sort_order' => $index,
        ]);
    }

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $payload = EventPayloadData::fromModel($event->fresh())->toArray();
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    expect(collect($payload['display_occurrence']['references'])->pluck('id')->all())
        ->toBe($references->modelKeys());

    foreach ($payload['display_occurrence']['references'] as $reference) {
        expect($reference['authors'])->toHaveCount(1);
    }

    $titleQueries = collect($queries)->filter(static fn (array $query): bool => str_contains(strtolower($query['query']), 'title_assignments'));

    expect($titleQueries->count())->toBeLessThanOrEqual(3);
});
