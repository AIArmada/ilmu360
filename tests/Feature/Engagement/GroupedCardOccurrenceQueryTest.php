<?php

declare(strict_types=1);

use AIArmada\Events\Contracts\EventSearchRelationProvider;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\Api\EventScheduleReads;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function groupedCardEvent(Institution $institution, string $title): Event
{
    $event = Event::factory()->create([
        'title' => $title,
        'institution_id' => $institution->getKey(),
        'default_venue_id' => null,
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now()->subDay(),
        'starts_at' => null,
        'ends_at' => null,
        'delivery_mode' => EventFormat::Physical,
        'metadata' => ['public_submission_group' => ['key' => 'group-'.Str::uuid()]],
    ]);

    $event->occurrences()->create([
        'title' => $title,
        'slug' => Str::slug($title).'-'.Str::lower(Str::random(6)),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => 'published',
        'visibility' => EventVisibility::Public->value,
        'delivery_mode' => EventFormat::Physical->value,
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHours(2),
    ]);

    return $event->refresh();
}

it('renders grouped event cards without per-card occurrence queries', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);

    $events = collect(range(1, 3))
        ->map(fn (int $index): Event => groupedCardEvent($institution, 'Grouped Card '.$index));

    $relations = app(EventSearchRelationProvider::class)->relations();

    $hydrated = Event::query()
        ->whereKey($events->map(fn (Event $event): string => (string) $event->getKey())->all())
        ->with($relations)
        ->get();

    expect($hydrated)->toHaveCount(3)
        ->and($hydrated->every(fn (Event $event): bool => $event->relationLoaded('goingWindowOccurrences')))->toBeTrue();

    $occurrenceQueries = [];

    DB::listen(function (QueryExecuted $query) use (&$occurrenceQueries): void {
        if (str_contains($query->sql, 'from "event_occurrences"')) {
            $occurrenceQueries[] = $query->sql;
        }
    });

    foreach ($hydrated as $event) {
        $window = $event->goingWindow();
        $occurrenceEnd = $event->goingWindowOccurrences->first()?->ends_at;

        expect($window->isOpenAt(now()))->toBeTrue()
            ->and($window->effectiveEnd()?->getTimestamp())->toBe($occurrenceEnd?->getTimestamp());

        view('components.events.card', ['event' => $event])->render();
    }

    expect($occurrenceQueries)->toBeEmpty();
});

it('batch loads the planner occurrence projections without per-event reads', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);

    $groups = collect(range(1, 3))->map(fn (int $index): Event => groupedCardEvent($institution, 'Planner Group '.$index));
    $managed = collect(range(1, 3))->map(fn (int $index): Event => Event::factory()->create([
        'title' => 'Planner Managed '.$index,
        'institution_id' => $institution->getKey(),
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays($index + 3),
    ]));
    $events = $groups->concat($managed);
    $expected = $events->mapWithKeys(static fn (Event $event): array => [
        (string) $event->getKey() => $event->fresh()?->starts_at?->getTimestamp(),
    ])->all();

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $cards = app(EventScheduleReads::class)->plannerEventCardsForIds($events->pluck('id')->all(), true);
        $queries = collect(DB::getQueryLog())->filter(static fn (array $entry): bool => str_contains((string) $entry['query'], 'from "event_occurrences"')
            && ! str_contains((string) $entry['query'], 'from "events"'));

        expect($cards)->toHaveCount(6)
            ->and($queries)->toHaveCount(2);

        foreach ($cards as $card) {
            expect($card->startsAt?->getTimestamp())->toBe($expected[$card->id]);
        }
    } finally {
        DB::disableQueryLog();
    }
});

it('paginates grouped private events and excludes inactive saved-only events', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $public = groupedCardEvent($institution, 'Public planner page');
    $private = Event::factory()->create([
        'title' => 'Private planner page',
        'institution_id' => $institution->getKey(),
        'status' => 'approved',
        'visibility' => EventVisibility::Private,
        'starts_at' => null,
        'ends_at' => null,
        'delivery_mode' => EventFormat::Physical,
        'metadata' => ['public_submission_group' => ['key' => 'private-'.Str::uuid()]],
    ]);
    $private->occurrences()->create([
        'title' => 'Private date',
        'slug' => 'private-date-'.Str::uuid(),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => 'published',
        'visibility' => EventVisibility::Private->value,
        'delivery_mode' => EventFormat::Physical->value,
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
    ]);
    $hidden = Event::factory()->create([
        'status' => 'draft',
        'visibility' => EventVisibility::Private,
        'starts_at' => now()->addHours(2),
    ]);
    $undated = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Private,
        'starts_at' => null,
        'ends_at' => null,
        'metadata' => ['public_submission_group' => ['key' => 'undated-'.Str::uuid()]],
    ]);

    $saved = [(string) $public->id, (string) $hidden->id, (string) $private->id];
    $going = [(string) $private->id, (string) $undated->id];
    $reader = app(EventScheduleReads::class);

    $first = $reader->plannerMajlisPage($saved, $going, 1, 2);
    $second = $reader->plannerMajlisPage($saved, $going, 2, 2);

    expect($first['total'])->toBe(3)
        ->and($second['total'])->toBe(3)
        ->and($first['items'][0]['event']->id)->toBe((string) $private->id)
        ->and($first['items'][0]['roles'])->toBe(['going'])
        ->and($first['items'][0]['event']->startsAt?->getTimestamp())->toBe($private->fresh()?->starts_at?->getTimestamp())
        ->and($first['items'][1]['event']->id)->toBe((string) $public->id)
        ->and($first['items'][1]['roles'])->toBe(['saved'])
        ->and($second['items'][0]['event']->id)->toBe((string) $undated->id)
        ->and($second['items'][0]['event']->startsAt)->toBeNull();
});
