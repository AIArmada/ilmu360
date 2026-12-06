<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Engagement\Enums\FollowStatus;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use App\Features\Engagement\Contributors\EngagementAccountLifecycleContributor;
use App\Features\Events\Models\Event;
use App\Features\Places\Models\Venue;
use App\Models\User;

it('snapshots, detaches and restores venue follows with the venue morph alias', function (): void {
    $user = User::factory()->create();
    $venue = Venue::factory()->create();

    $follow = OwnerContext::withOwner(null, fn (): Follow => Follow::query()->create([
        'follower_type' => $user->getMorphClass(),
        'follower_id' => $user->getKey(),
        'followable_type' => $venue->getMorphClass(),
        'followable_id' => $venue->getKey(),
        'status' => 'active',
        'followed_at' => now()->subDay()->startOfSecond(),
        'notification_level' => 'none',
        'notification_preferences' => ['reminders' => false],
        'muted_at' => now()->subHours(2)->startOfSecond(),
        'source' => 'account-test',
        'metadata' => ['origin' => 'test'],
    ]));

    expect($follow->followable_type)->toBe('venue');

    $contributor = app(EngagementAccountLifecycleContributor::class);
    $snapshot = $contributor->snapshot((string) $user->getKey());

    expect($snapshot['follows'])->toHaveCount(1)
        ->and($snapshot['follows'][0])
        ->toMatchArray([
            'follower_type' => 'user',
            'follower_id' => (string) $user->getKey(),
            'followable_type' => 'venue',
            'followable_id' => (string) $venue->getKey(),
        ])
        ->and($snapshot['follows'][0]['status'])->toBe(FollowStatus::Active->value);

    $contributor->detach((string) $user->getKey());

    expect(Follow::query()->whereKey($follow->getKey())->exists())->toBeFalse();

    $contributor->restore((string) $user->getKey(), $snapshot);

    $restored = Follow::query()
        ->where('follower_type', $user->getMorphClass())
        ->where('follower_id', $user->getKey())
        ->where('followable_type', 'venue')
        ->where('followable_id', $venue->getKey())
        ->sole();

    expect($restored->status)->toBe(FollowStatus::Active)
        ->and($restored->followable_type)->toBe('venue')
        ->and($restored->notification_level)->toBe('none')
        ->and($restored->source)->toBe('account-test')
        ->and($restored->notification_preferences)->toBe(['reminders' => false])
        ->and($restored->muted_at?->equalTo($follow->muted_at))->toBeTrue()
        ->and($restored->metadata)->toBe(['origin' => 'test'])
        ->and(Follow::query()
            ->where('follower_id', $user->getKey())
            ->where('followable_id', $venue->getKey())
            ->count())->toBe(1);
});

it('rejects an interaction snapshot belonging to another actor', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $venue = Venue::factory()->create();
    OwnerContext::withOwner(null, fn (): Follow => Follow::query()->create([
        'follower_type' => $other->getMorphClass(),
        'follower_id' => $other->getKey(),
        'followable_type' => $venue->getMorphClass(),
        'followable_id' => $venue->getKey(),
        'status' => 'active',
    ]));

    $contributor = app(EngagementAccountLifecycleContributor::class);
    $snapshot = $contributor->snapshot((string) $other->getKey());

    expect(fn () => $contributor->restore((string) $user->getKey(), $snapshot))
        ->toThrow(InvalidArgumentException::class)
        ->and(Follow::query()->where('follower_id', $user->getKey())->exists())->toBeFalse()
        ->and(Follow::query()->where('follower_id', $other->getKey())->exists())->toBeTrue();
});

it('rejects malformed snapshot sections and identifiers', function (): void {
    $user = User::factory()->create();
    $contributor = app(EngagementAccountLifecycleContributor::class);

    expect(fn () => $contributor->restore((string) $user->getKey(), [
        'follows' => [], 'bookmarks' => 'invalid', 'responses' => [], 'collection_items' => [],
    ]))->toThrow(InvalidArgumentException::class)
        ->and(Follow::query()->where('follower_id', $user->getKey())->exists())->toBeFalse();
});

it('does not resurrect cancelled attendance or removed bookmarks during account restoration', function (): void {
    $user = User::factory()->create();
    $activeEvent = Event::factory()->create();
    $cancelledEvent = Event::factory()->create();

    foreach ([$activeEvent, $cancelledEvent] as $event) {
        $active = $event->is($activeEvent);
        Response::query()->create([
            'responder_type' => $user->getMorphClass(),
            'responder_id' => $user->getKey(),
            'respondable_type' => $event->getMorphClass(),
            'respondable_id' => $event->getKey(),
            'response_type' => 'going',
            'status' => $active ? 'active' : 'cancelled',
            'visibility' => 'public',
            'responded_at' => now(),
        ]);
        Bookmark::query()->create([
            'bookmarker_type' => $user->getMorphClass(),
            'bookmarker_id' => $user->getKey(),
            'bookmarkable_type' => $event->getMorphClass(),
            'bookmarkable_id' => $event->getKey(),
            'status' => $active ? 'active' : 'removed',
            'bookmarked_at' => now(),
        ]);
    }

    $accountId = (string) $user->getKey();
    $contributor = app(EngagementAccountLifecycleContributor::class);
    $snapshot = $contributor->snapshot($accountId);

    expect(array_column($snapshot['responses'], 'respondable_id'))->toBe([(string) $activeEvent->getKey()])
        ->and(array_column($snapshot['bookmarks'], 'bookmarkable_id'))->toBe([(string) $activeEvent->getKey()]);

    $contributor->detach($accountId);

    expect(Response::query()->where('responder_id', $accountId)->exists())->toBeFalse()
        ->and(Bookmark::query()->where('bookmarker_id', $accountId)->exists())->toBeFalse();

    $contributor->restore($accountId, $snapshot);

    expect(Response::query()->where('responder_id', $accountId)->active()->pluck('respondable_id')->all())->toBe([(string) $activeEvent->getKey()])
        ->and(Bookmark::query()->where('bookmarker_id', $accountId)->active()->pluck('bookmarkable_id')->all())->toBe([(string) $activeEvent->getKey()]);
});

it('rolls back earlier restored interactions when a later creation is vetoed', function (): void {
    $user = User::factory()->create();
    $venue = Venue::factory()->create();
    $event = Event::factory()->create();
    $accountId = (string) $user->getKey();

    OwnerContext::withOwner(null, function () use ($user, $venue, $event): void {
        Follow::query()->create([
            'follower_type' => $user->getMorphClass(), 'follower_id' => $user->getKey(),
            'followable_type' => $venue->getMorphClass(), 'followable_id' => $venue->getKey(),
            'status' => 'active',
        ]);
        Bookmark::query()->create([
            'bookmarker_type' => $user->getMorphClass(), 'bookmarker_id' => $user->getKey(),
            'bookmarkable_type' => $event->getMorphClass(), 'bookmarkable_id' => $event->getKey(),
            'status' => 'active',
        ]);
    });

    $contributor = app(EngagementAccountLifecycleContributor::class);
    $snapshot = $contributor->snapshot($accountId);
    $contributor->detach($accountId);
    Bookmark::creating(static fn (): bool => false);

    expect(fn () => $contributor->restore($accountId, $snapshot))
        ->toThrow(RuntimeException::class, 'Interaction restoration failed.')
        ->and(Follow::query()->where('follower_id', $accountId)->exists())->toBeFalse()
        ->and(Bookmark::query()->where('bookmarker_id', $accountId)->exists())->toBeFalse();
});

it('preserves private responses and never overwrites existing attendance on restoration', function (): void {
    $user = User::factory()->create();
    $private = Event::factory()->create();
    $changed = Event::factory()->create();
    $accountId = (string) $user->getKey();
    $contributor = app(EngagementAccountLifecycleContributor::class);
    foreach ([$private, $changed] as $event) {
        Response::query()->create([
            'responder_type' => $user->getMorphClass(),
            'responder_id' => $accountId,
            'respondable_type' => $event->getMorphClass(),
            'respondable_id' => $event->getKey(),
            'response_type' => 'going',
            'status' => 'active',
            'visibility' => 'private',
            'responded_at' => now(),
            'source' => 'test',
            'metadata' => ['preference' => 'private'],
        ]);
    }

    $snapshot = $contributor->snapshot($accountId);
    $contributor->detach($accountId);
    $current = Response::query()->create([
        'responder_type' => $user->getMorphClass(),
        'responder_id' => $accountId,
        'respondable_type' => $changed->getMorphClass(),
        'respondable_id' => $changed->getKey(),
        'response_type' => 'going',
        'status' => 'cancelled',
        'visibility' => 'public',
    ]);
    $contributor->restore($accountId, $snapshot);

    $restored = Response::query()->forResponder($user)->forRespondable($private)->sole();
    expect($restored->visibility)->toBe('private')
        ->and($restored->source)->toBe('test')
        ->and($restored->metadata)->toBe(['preference' => 'private'])
        ->and($current->fresh()->isCancelled())->toBeTrue()
        ->and($current->fresh()->visibility)->toBe('public')
        ->and(Response::query()->forResponder($user)->forRespondable($private)->public()->exists())->toBeFalse()
        ->and(fn () => $contributor->restore($accountId, ['responses' => [['respondable_id' => 'invalid']]]))->toThrow(InvalidArgumentException::class)
        ->and(Response::query()->forResponder($user)->count())->toBe(2);
});
