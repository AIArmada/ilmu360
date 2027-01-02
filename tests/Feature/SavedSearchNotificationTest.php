<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Governance\Models\EventSubmission;
use App\Features\Communications\Api\NotificationCadence;
use App\Features\Communications\Api\NotificationTrigger;
use App\Features\Discovery\Api\Data\EventSearchSelection;
use App\Features\Discovery\Api\EventSearchReader;
use App\Features\Events\EntryPoints\Jobs\NotifySavedSearchMatchesJob;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use Database\Factories\SavedSearchFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SavedSearchNotificationRecorder;

it('groups matching search snapshots into one owner notification with the fastest cadence', function (): void {
    config(['scout.driver' => 'database']);
    $this->travelTo('2026-04-01 00:00:00');
    $owner = User::factory()->create();
    $event = Event::factory()->for(Institution::factory())->create([
        'title' => 'Kuliah Tafsir',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDays(2),
    ]);
    $searches = SavedSearchFactory::new()->count(4)->sequence(
        ['name' => 'Weekly search', 'notify' => 'weekly'],
        ['name' => 'Daily search', 'notify' => 'daily'],
        ['name' => 'Instant search', 'notify' => 'instant'],
        ['name' => 'Fourth search', 'notify' => 'weekly'],
    )->create([
        'user_id' => $owner->id,
        'query' => 'kuliah',
        'filters' => [],
        'lat' => null, 'lng' => null, 'radius_km' => null,
    ]);
    SavedSearchFactory::new()->create([
        'user_id' => $owner->id, 'query' => 'absentwordxyz', 'filters' => [], 'notify' => 'instant',
        'lat' => null, 'lng' => null, 'radius_km' => null,
    ]);
    SavedSearchFactory::new()->create(['notify' => 'off']);
    SavedSearchFactory::new()->create([
        'user_type' => (new Institution)->getMorphClass(), 'user_id' => $owner->id, 'notify' => 'instant',
    ]);
    SavedSearchFactory::new()->create([
        'user_id' => (string) Str::uuid(), 'notify' => 'instant',
    ]);
    $service = app(SavedSearchNotificationRecorder::class);

    $service->notifySavedSearchMatches($event);

    expect($service->recordedNotifications)->toHaveCount(1)
        ->and($service->recordedNotifications[0]['recipientId'])->toBe($owner->id);
    $notification = $service->recordedNotifications[0]['data'];
    expect($notification->trigger)->toBe(NotificationTrigger::SavedSearchMatch)
        ->and($notification->forcedCadence)->toBe(NotificationCadence::Instant)
        ->and($notification->fingerprint)->toBe('saved-search-match:'.$event->id.':'.$owner->id)
        ->and($notification->meta)->toBe([
            'saved_search_ids' => $searches->modelKeys(),
            'saved_search_names' => ['Weekly search', 'Daily search', 'Instant search', 'Fourth search'],
        ])
        ->and(data_get($notification->render, 'body.params.searches'))->toBe('Weekly search, Daily search, Instant search');
});

it('uses daily cadence for unknown subscriptions with no text query', function (): void {
    config(['scout.driver' => 'database']);
    $this->travelTo('2026-04-01 00:00:00');
    $event = Event::factory()->for(Institution::factory())->create([
        'status' => 'approved', 'visibility' => 'public',
        'published_at' => now(), 'starts_at' => now()->addDays(2),
    ]);
    SavedSearchFactory::new()->create([
        'query' => null, 'filters' => [], 'notify' => 'unrecognized',
        'lat' => null, 'lng' => null, 'radius_km' => null,
    ]);
    $service = app(SavedSearchNotificationRecorder::class);

    $service->notifySavedSearchMatches($event);

    expect($service->recordedNotifications)->toHaveCount(1)
        ->and($service->recordedNotifications[0]['data']->forcedCadence)->toBe(NotificationCadence::Daily);
});

it('matches complete geographic searches nearby and falls back to text for incomplete coordinates', function (): void {
    config(['scout.driver' => 'database']);
    $this->travelTo('2026-04-01 00:00:00');
    $institution = Institution::factory()->create();
    syncPrimaryAddressForTest($institution, ['latitude' => 3.1390, 'longitude' => 101.6869]);
    $event = Event::factory()->for($institution)->create([
        'default_venue_id' => null,
        'status' => 'approved', 'visibility' => 'public',
        'published_at' => now(), 'starts_at' => now()->addDays(2),
    ]);
    $near = SavedSearchFactory::new()->create([
        'query' => null, 'filters' => [], 'notify' => 'weekly',
        'lat' => 3.1390, 'lng' => 101.6869, 'radius_km' => 12,
    ]);
    SavedSearchFactory::new()->create([
        'query' => null, 'filters' => [], 'notify' => 'weekly',
        'lat' => 5.4, 'lng' => 100.3, 'radius_km' => 12,
    ]);
    SavedSearchFactory::new()->create([
        'query' => 'absentwordxyz', 'filters' => [], 'notify' => 'weekly',
        'lat' => 3.1390, 'lng' => null, 'radius_km' => 12,
    ]);
    SavedSearchFactory::new()->create([
        'query' => 'absentwordxyz', 'filters' => [], 'notify' => 'weekly',
        'lat' => 3.1390, 'lng' => 101.6869, 'radius_km' => 12,
    ]);
    request()->query->set('page', '2');
    $service = app(SavedSearchNotificationRecorder::class);

    $service->notifySavedSearchMatches($event);

    expect($service->recordedNotifications)->toHaveCount(1)
        ->and($service->recordedNotifications[0]['recipientId'])->toBe($near->user_id)
        ->and($service->recordedNotifications[0]['data']->forcedCadence)->toBe(NotificationCadence::Weekly);
});

it('notifies matching saved searches for an owned published event and ignores malformed job identifiers', function (): void {
    config(['scout.driver' => 'database', 'events.owner.enabled' => true]);
    $this->travelTo('2026-04-01 00:00:00');
    $owner = User::factory()->create();
    $recipient = User::factory()->create();
    $institution = Institution::factory()->create();
    $event = OwnerContext::withOwner($owner, fn (): Event => Event::factory()->for($institution)->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
        'title' => 'Owned Kuliah Tafsir',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDays(2),
    ]));
    SavedSearchFactory::new()->create([
        'user_id' => $recipient->getKey(),
        'query' => 'owned kuliah',
        'filters' => [],
        'notify' => 'instant',
        'lat' => null, 'lng' => null, 'radius_km' => null,
    ]);
    $service = app(SavedSearchNotificationRecorder::class);

    new NotifySavedSearchMatchesJob('malformed')->handle($service);
    expect($service->recordedNotifications)->toBeEmpty();

    new NotifySavedSearchMatchesJob((string) $event->getKey())->handle($service);
    expect($service->recordedNotifications)->toHaveCount(1)
        ->and($service->recordedNotifications[0]['recipientId'])->toBe($recipient->getKey());
});

it('matches a newly published event independently of its position in a saved search page', function (): void {
    config(['scout.driver' => 'database']);
    $this->travelTo('2026-04-01 00:00:00');
    $institution = Institution::factory()->create();
    $user = User::factory()->create();
    Event::factory()->count(50)->for($institution)->create([
        'title' => 'Earlier Kuliah Tafsir',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Later Kuliah Tafsir',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDays(3),
    ]);
    SavedSearchFactory::new()->create([
        'user_id' => $user->getKey(),
        'query' => null,
        'filters' => [],
        'notify' => 'instant',
        'lat' => null, 'lng' => null, 'radius_km' => null,
    ]);
    request()->query->set('page', '2');
    expect(Illuminate\Pagination\Paginator::resolveCurrentPage())->toBe(2);

    $service = app(SavedSearchNotificationRecorder::class);
    $service->notifySavedSearchMatches($event);

    expect($service->recordedNotifications)->toHaveCount(1)
        ->and($service->recordedNotifications[0]['recipientId'])->toBe($user->getKey());
});

it('enqueues saved search matching only after publication commits and never after rollback', function (): void {
    config(['scout.driver' => 'database', 'queue.default' => 'database']);
    $event = Event::factory()->for(Institution::factory())->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDays(2),
    ]);
    $service = app(SavedSearchNotificationRecorder::class);
    $jobCount = static fn (): int => DB::table('jobs')->whereLike('payload', '%NotifySavedSearchMatchesJob%')->count();
    $before = $jobCount();

    expect(fn () => DB::transaction(function () use ($service, $event, $jobCount, $before): never {
        $service->notifyPublication($event);
        expect($jobCount())->toBe($before);

        throw new RuntimeException('Rollback publication.');
    }))->toThrow(RuntimeException::class, 'Rollback publication.')
        ->and($jobCount())->toBe($before);

    DB::transaction(function () use ($service, $event, $jobCount, $before): void {
        $service->notifyPublication($event);
        expect($jobCount())->toBe($before);
    });

    expect($jobCount())->toBe($before + 1);
});

it('dispatches all matching recipients across the 500-user notification boundary', function (): void {
    config(['scout.driver' => 'database']);
    $event = Event::factory()->for(Institution::factory())->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDays(2),
    ]);
    $userType = (new User)->getMorphClass();
    $userIds = array_map(static fn (): string => (string) Str::uuid(), range(1, 501));
    sort($userIds);
    $users = array_map(static fn (string $id): array => ['id' => $id, 'name' => 'Recipient '.$id], $userIds);
    $searches = array_map(static fn (string $id): array => [
        'id' => (string) Str::uuid(),
        'user_id' => $id,
        'user_type' => $userType,
        'name' => 'Matching search',
        'notify' => 'daily',
    ], $userIds);
    $duplicate = $searches[499];
    $duplicate['id'] = (string) Str::uuid();
    $duplicate['notify'] = 'instant';
    $searches[] = $duplicate;

    foreach (array_chunk($users, 200) as $batch) {
        User::query()->insert($batch);
    }

    foreach (array_chunk($searches, 200) as $batch) {
        SavedSearch::query()->insert($batch);
    }

    $selection = new EventSearchSelection(
        eventIds: [(string) $event->getKey()],
        distances: [],
        total: 1,
        perPage: 1,
        currentPage: 1,
        lastPage: 1,
        from: 1,
        to: 1,
        hasMorePages: false,
    );
    $this->mock(EventSearchReader::class)->shouldReceive('selectPage')->times(502)->andReturn($selection);

    $service = app(SavedSearchNotificationRecorder::class);
    $service->notifySavedSearchMatches($event);

    expect(array_column($service->recordedNotifications, 'recipientId'))->toEqualCanonicalizing($userIds)
        ->and($service->recordedNotifications)->toHaveCount(501);

    $notification = collect($service->recordedNotifications)->firstWhere('recipientId', $userIds[499]);
    expect($notification['data']->forcedCadence)->toBe(NotificationCadence::Instant)
        ->and($notification['data']->meta['saved_search_ids'])->toHaveCount(2);
});

it('ignores submission recipients of another morph type or without a valid account identifier', function (): void {
    $event = Event::factory()->for(Institution::factory())->create(['status' => 'approved']);
    $user = User::factory()->create();
    $submission = EventSubmission::query()->create([
        'event_id' => $event->getKey(),
        'submitter_type' => (new Institution)->getMorphClass(),
        'submitter_id' => $user->getKey(),
        'status' => 'pending',
        'submitted_at' => now(),
        'submission_data' => ['submission_kind' => 'event'],
    ]);
    $service = app(SavedSearchNotificationRecorder::class);

    $service->notifySubmissionReceived($event);
    expect($service->recordedNotifications)->toBeEmpty();

    $submission->forceFill(['submitter_type' => $user->getMorphClass(), 'submitter_id' => null])->save();
    $service->notifySubmissionReceived($event);
    expect($service->recordedNotifications)->toBeEmpty();

    $submission->forceFill(['submitter_id' => $user->getKey()])->save();
    $service->notifySubmissionReceived($event);

    expect(array_column($service->recordedNotifications, 'recipientId'))->toBe([$user->getKey()]);
});
