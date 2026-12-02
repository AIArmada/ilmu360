<?php

declare(strict_types=1);

use App\Features\Events\EntryPoints\Ui\SubmitterContactPresenter;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use Illuminate\Support\Facades\DB;

it('eager loads only the latest submission per event with a deterministic UUID tie breaker', function (): void {
    $events = Event::factory()->count(2)->create();
    $timestamp = now()->subDay()->startOfSecond();
    $expected = [];

    foreach ($events as $event) {
        EventSubmission::factory()->create([
            'event_id' => $event->getKey(),
            'created_at' => $timestamp->copy()->subDay(),
        ]);

        $submissions = EventSubmission::factory()->count(3)->create([
            'event_id' => $event->getKey(),
            'created_at' => $timestamp,
        ]);

        $expected[(string) $event->getKey()] = $submissions->pluck('id')->sort()->last();
    }

    $loaded = Event::query()->whereKey($events->modelKeys())->with([
        'latestSubmission.submitter',
        'latestSubmission.contactMethods',
    ])->get();

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        foreach ($loaded as $event) {
            expect($event->latestSubmission?->getKey())->toBe($expected[(string) $event->getKey()])
                ->and($event->relationLoaded('submissions'))->toBeFalse();

            SubmitterContactPresenter::labelForEvent($event);
            SubmitterContactPresenter::whatsappUrlForEvent($event);
        }

        expect(DB::getQueryLog())->toBeEmpty();
    } finally {
        DB::disableQueryLog();
    }
});
