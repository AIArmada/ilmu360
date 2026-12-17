<?php

declare(strict_types=1);

use App\Features\Events\Api\EventCollections;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use Illuminate\Support\Facades\DB;

it('returns exact totals without a window count for short homepage collection pages', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    Event::factory()->count(2)->create([
        'institution_id' => $institution->getKey(),
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);

    DB::enableQueryLog();
    $result = app(EventCollections::class)->forInstitution(
        institutionId: $institution->getKey(),
        past: false,
        perPage: 12,
    );
    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();

    expect($result['total'])->toBe(2)
        ->and($result['items'])->toHaveCount(2)
        ->and($queries->contains(fn (array $query): bool => str_contains(strtolower($query['query']), 'over ()')))->toBeFalse();
});

it('returns exact totals through a separate count query when a homepage collection page is full', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    Event::factory()->count(13)->create([
        'institution_id' => $institution->getKey(),
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);

    DB::enableQueryLog();
    $result = app(EventCollections::class)->forInstitution(
        institutionId: $institution->getKey(),
        past: false,
        perPage: 12,
    );
    $queries = collect(DB::getQueryLog());
    DB::disableQueryLog();

    expect($result['total'])->toBe(13)
        ->and($result['items'])->toHaveCount(12)
        ->and($queries->contains(fn (array $query): bool => str_contains(strtolower($query['query']), 'over ()')))->toBeFalse();
});

it('returns exact totals when a homepage collection page is exactly full', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    Event::factory()->count(12)->create([
        'institution_id' => $institution->getKey(),
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);

    $result = app(EventCollections::class)->forInstitution(
        institutionId: $institution->getKey(),
        past: false,
        perPage: 12,
    );

    expect($result['total'])->toBe(12)
        ->and($result['items'])->toHaveCount(12);
});
