<?php

declare(strict_types=1);

use App\Features\Engagement\Api\EngagementActivityReader;
use App\Features\Engagement\Api\EngagementSubjectType;
use App\Features\Engagement\Api\EventEngagement;
use App\Features\Engagement\Api\SubjectFollows;
use App\Features\Engagement\Queries\EloquentEngagementReader;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\Series;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('binds the engagement read contracts to the root reader', function (): void {
    expect(app(EventEngagement::class))->toBeInstanceOf(EloquentEngagementReader::class)
        ->and(app(SubjectFollows::class))->toBeInstanceOf(EloquentEngagementReader::class)
        ->and(app(EngagementActivityReader::class))->toBeInstanceOf(EloquentEngagementReader::class);
});

it('reads saved and going state with the card counts for one event', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $event = Event::factory()->create();

    $user->bookmark($event);
    $user->respond($event, 'going');
    $other->bookmark($event);
    $other->respond($event, 'going');

    $state = app(EventEngagement::class)->stateFor((string) $user->getKey(), (string) $event->getKey());

    expect($state->isSaved)->toBeTrue()
        ->and($state->isGoing)->toBeTrue()
        ->and($state->savesCount)->toBe(2)
        ->and($state->goingCount)->toBe(2);
});

it('batch reads saved and going state without changing the per-event counts', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $savedOnly = Event::factory()->create();
    $goingOnly = Event::factory()->create();
    $empty = Event::factory()->create();

    $user->bookmark($savedOnly);
    $user->respond($goingOnly, 'going');
    $other->bookmark($savedOnly);
    $other->respond($savedOnly, 'going');

    DB::enableQueryLog();
    DB::flushQueryLog();

    $states = app(EventEngagement::class)->statesFor((string) $user->getKey(), [
        (string) $savedOnly->getKey(),
        (string) $goingOnly->getKey(),
        (string) $empty->getKey(),
        '',
    ]);

    $queries = collect(DB::getQueryLog())->filter(static fn (array $entry): bool => str_contains((string) $entry['query'], 'account_matches'));
    DB::disableQueryLog();

    expect($queries)->toHaveCount(2)
        ->and(array_keys($states))->toBe([
            (string) $savedOnly->getKey(),
            (string) $goingOnly->getKey(),
            (string) $empty->getKey(),
        ])
        ->and($states[(string) $savedOnly->getKey()]->isSaved)->toBeTrue()
        ->and($states[(string) $savedOnly->getKey()]->isGoing)->toBeFalse()
        ->and($states[(string) $savedOnly->getKey()]->savesCount)->toBe(2)
        ->and($states[(string) $savedOnly->getKey()]->goingCount)->toBe(1)
        ->and($states[(string) $goingOnly->getKey()]->isSaved)->toBeFalse()
        ->and($states[(string) $goingOnly->getKey()]->isGoing)->toBeTrue()
        ->and($states[(string) $empty->getKey()]->isSaved)->toBeFalse()
        ->and($states[(string) $empty->getKey()]->isGoing)->toBeFalse()
        ->and($states[(string) $empty->getKey()]->savesCount)->toBe(0)
        ->and($states[(string) $empty->getKey()]->goingCount)->toBe(0);
});

it('still returns the event id lists used by listing filters', function (): void {
    $user = User::factory()->create();
    $saved = Event::factory()->create();
    $going = Event::factory()->create();

    $user->bookmark($saved);
    $user->respond($going, 'going');

    $reader = app(EventEngagement::class);

    expect($reader->savedEventIds((string) $user->getKey()))->toBe([(string) $saved->getKey()])
        ->and($reader->goingEventIds((string) $user->getKey()))->toBe([(string) $going->getKey()]);
});

it('reads follow state and follower counts across directory subjects', function (string $subjectType): void {
    $subject = match ($subjectType) {
        'institution' => Institution::factory()->create(),
        'person' => Person::factory()->create(),
        'reference' => Reference::factory()->create(),
        'series' => Series::factory()->create(),
    };

    $user = User::factory()->create();
    $other = User::factory()->create();

    $user->follow($subject);
    $other->follow($subject);

    $reader = app(SubjectFollows::class);
    $type = EngagementSubjectType::from($subjectType);

    $state = $reader->followStateFor((string) $user->getKey(), $type, (string) $subject->getKey());

    expect($state->isFollowing)->toBeTrue()
        ->and($state->followersCount)->toBe(2)
        ->and($reader->followerCount($type, (string) $subject->getKey()))->toBe(2)
        ->and($reader->followedSubjectIds((string) $user->getKey(), $type))->toBe([(string) $subject->getKey()]);
})->with(['institution', 'person', 'reference', 'series']);

it('batch reads follow state with counts and without inactive rows', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $followed = Institution::factory()->create();
    $notFollowed = Institution::factory()->create();
    $inactive = Person::factory()->create();

    $user->follow($followed);
    $other->follow($followed);
    $other->follow($notFollowed);
    $user->follow($inactive);
    $user->unfollow($inactive);

    $reader = app(SubjectFollows::class);

    DB::enableQueryLog();
    DB::flushQueryLog();

    $states = $reader->followStatesFor((string) $user->getKey(), EngagementSubjectType::Institution, [
        (string) $followed->getKey(),
        (string) $notFollowed->getKey(),
        '',
    ]);

    $queries = collect(DB::getQueryLog())->filter(static fn (array $entry): bool => str_contains((string) $entry['query'], 'account_matches'));
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and(array_keys($states))->toBe([
            (string) $followed->getKey(),
            (string) $notFollowed->getKey(),
        ])
        ->and($states[(string) $followed->getKey()]->isFollowing)->toBeTrue()
        ->and($states[(string) $followed->getKey()]->followersCount)->toBe(2)
        ->and($states[(string) $notFollowed->getKey()]->isFollowing)->toBeFalse()
        ->and($states[(string) $notFollowed->getKey()]->followersCount)->toBe(1)
        ->and($reader->followStateFor((string) $user->getKey(), EngagementSubjectType::Person, (string) $inactive->getKey())->isFollowing)->toBeFalse()
        ->and($reader->followerCount(EngagementSubjectType::Person, (string) $inactive->getKey()))->toBe(0);
});

it('returns only active follower account ids for notification reads', function (): void {
    $institution = Institution::factory()->create();
    $active = User::factory()->create();
    $inactive = User::factory()->create();

    $active->follow($institution);
    $inactive->follow($institution);
    $inactive->unfollow($institution);

    expect(app(SubjectFollows::class)->followerAccountIds(
        EngagementSubjectType::Institution,
        (string) $institution->getKey(),
    ))->toBe([(string) $active->getKey()]);
});

it('projects package activity records without exposing package models', function (): void {
    $user = User::factory()->create();
    $event = Event::factory()->create();
    $institution = Institution::factory()->create();

    $bookmark = $user->bookmark($event);
    $response = $user->respond($event, 'going');
    $follow = $user->follow($institution);

    $reader = app(EngagementActivityReader::class);

    $bookmarkActivity = $reader->bookmarkActivity((string) $bookmark->getKey());
    $responseActivity = $reader->responseActivity((string) $response->getKey());
    $followActivity = $reader->followActivity((string) $follow->getKey());

    expect($bookmarkActivity?->id)->toBe((string) $bookmark->getKey())
        ->and($bookmarkActivity?->actorType)->toBe($user->getMorphClass())
        ->and($bookmarkActivity?->actorId)->toBe((string) $user->getKey())
        ->and($bookmarkActivity?->status)->toBe('active')
        ->and($bookmarkActivity?->occurredAt)->not->toBeNull()
        ->and($responseActivity?->status)->toBe('active')
        ->and($followActivity?->status)->toBe('active');
});

it('detects earlier bookmark and follow activity for the same actor', function (): void {
    $user = User::factory()->create();
    $firstEvent = Event::factory()->create();
    $secondEvent = Event::factory()->create();
    $institution = Institution::factory()->create();

    $earlierBookmark = $user->bookmark($firstEvent);
    $earlierBookmark->forceFill(['bookmarked_at' => now()->subDay()])->save();

    $laterBookmark = $user->bookmark($secondEvent);
    $laterBookmark->forceFill(['bookmarked_at' => now()])->save();

    $earlierFollow = $user->follow($institution);
    $earlierFollow->forceFill(['followed_at' => now()->subDay()])->save();

    $reader = app(EngagementActivityReader::class);

    expect($reader->hasEarlierBookmarkActivity(
        $user->getMorphClass(),
        (string) $user->getKey(),
        $laterBookmark->bookmarked_at,
        (string) $laterBookmark->getKey(),
    ))->toBeTrue()
        ->and($reader->hasEarlierBookmarkActivity(
            $user->getMorphClass(),
            (string) $user->getKey(),
            $earlierBookmark->bookmarked_at,
            (string) $earlierBookmark->getKey(),
        ))->toBeFalse()
        ->and($reader->hasEarlierFollowActivity(
            $user->getMorphClass(),
            (string) $user->getKey(),
            now()->addMinute(),
            (string) $earlierFollow->getKey(),
        ))->toBeFalse();
});

it('bounds engagement state queries and preserves public counts for anonymous identifiers', function (): void {
    $user = User::factory()->create();
    $event = Event::factory()->create();
    $user->bookmark($event);
    $user->respond($event, 'going');
    $id = (string) $event->getKey();
    $ids = array_map(static fn (): string => (string) Str::uuid(), range(1, 501));
    $reader = app(EventEngagement::class);
    $states = $reader->statesFor('', [...$ids, $id, $id, 'invalid-uuid']);

    expect($states)->toHaveCount(502)
        ->and($states[$id]->savesCount)->toBe(1)
        ->and($states[$id]->goingCount)->toBe(1)
        ->and($states[$id]->isSaved)->toBeFalse()
        ->and($states[$id]->isGoing)->toBeFalse()
        ->and($reader->hasSavedEvent('invalid-id', $id))->toBeFalse()
        ->and($reader->savedEventIdsFor((string) $user->getKey(), [...$ids, $id, 'invalid-uuid']))->toBe([$id]);
});

it('rejects malformed engagement mutation identifiers before querying UUID columns', function (): void {
    $event = Event::factory()->create();
    $user = User::factory()->create();
    $saves = app(\App\Features\Engagement\Api\EventSaveCommands::class);
    $follows = app(\App\Features\Engagement\Api\SubjectFollowCommands::class);

    expect(fn () => $saves->save('invalid', (string) $user->getKey()))
        ->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class)
        ->and(fn () => $saves->save((string) $event->getKey(), 'invalid'))
        ->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class)
        ->and(fn () => $follows->unfollow('institution', 'invalid', (string) $user->getKey()))
        ->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
});
