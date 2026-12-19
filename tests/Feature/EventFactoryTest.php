<?php

use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Models\Event;

it('coerces factory windows where the end precedes the start', function (): void {
    $event = Event::factory()->create([
        'timing_mode' => TimingMode::Absolute->value,
        'starts_at' => now()->addDays(10),
        'ends_at' => now()->addDays(10)->subHour(),
    ]);

    $occurrence = $event->occurrences()->firstOrFail();

    expect($occurrence->ends_at)->not->toBeNull()
        ->and($occurrence->ends_at->greaterThan($occurrence->starts_at))->toBeTrue();
});

it('accepts a starts_at override without an explicit end', function (): void {
    $event = Event::factory()->create([
        'timing_mode' => TimingMode::Absolute->value,
        'starts_at' => now()->addDays(55),
    ]);

    $occurrence = $event->occurrences()->firstOrFail();
    $endsAt = $occurrence->ends_at;

    expect($endsAt === null || $endsAt->greaterThan($occurrence->starts_at))->toBeTrue();
});
