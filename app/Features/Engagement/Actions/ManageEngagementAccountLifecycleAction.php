<?php

declare(strict_types=1);

namespace App\Features\Engagement\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Contracts\Followable;
use AIArmada\Engagement\Contracts\Respondable;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use App\Platform\Models\MorphModelResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;

/**
 * Preserves an account's follow, save and going state across deletion and
 * restoration. Snapshot and writes are one account lifecycle use case.
 */
final readonly class ManageEngagementAccountLifecycleAction
{
    public function __construct(private ManageInteractionsAction $engagementManager) {}

    /** @return array<string, mixed> */
    public function snapshot(string $accountId): array
    {
        return [
            'user_venue' => $this->venueFollows($accountId)
                ->get()
                ->map(fn (Follow $follow): array => [
                    'follower_type' => $follow->follower_type,
                    'follower_id' => $follow->follower_id,
                    'followable_type' => $follow->followable_type,
                    'followable_id' => $follow->followable_id,
                    'status' => $follow->status,
                    'followed_at' => $follow->followed_at?->toIso8601String(),
                    'unfollowed_at' => $follow->unfollowed_at?->toIso8601String(),
                    'notification_level' => $follow->notification_level,
                    'notification_preferences' => $follow->notification_preferences,
                    'muted_at' => $follow->muted_at?->toIso8601String(),
                    'blocked_at' => $follow->blocked_at?->toIso8601String(),
                    'metadata' => $follow->metadata,
                    'source' => $follow->source,
                    'created_at' => $follow->created_at?->toIso8601String(),
                    'updated_at' => $follow->updated_at?->toIso8601String(),
                ])
                ->all(),
            'event_saves' => $this->eventBookmarks($accountId)
                ->active()
                ->get()
                ->map(fn (Bookmark $bookmark): array => [
                    'bookmarkable_id' => $bookmark->bookmarkable_id,
                    'bookmarker_type' => $bookmark->bookmarker_type,
                    'bookmarker_id' => $bookmark->bookmarker_id,
                    'bookmarked_at' => $bookmark->bookmarked_at?->toIso8601String(),
                    'created_at' => $bookmark->created_at?->toIso8601String(),
                    'updated_at' => $bookmark->updated_at?->toIso8601String(),
                ])
                ->all(),
            'event_attendees' => Response::query()
                ->where('responder_type', $this->modelMorphClass('user'))
                ->where('responder_id', $accountId)
                ->where('respondable_type', $this->modelMorphClass('event'))
                ->where('response_type', 'going')
                ->active()
                ->get()
                ->map(fn (Response $response): array => [
                    'event_id' => $response->respondable_id,
                    'response_type' => $response->response_type,
                    'visibility' => $response->visibility,
                    'source' => $response->source,
                    'metadata' => $response->metadata,
                    'created_at' => $response->created_at?->toIso8601String(),
                    'updated_at' => $response->updated_at?->toIso8601String(),
                ])
                ->all(),
            'followings' => Follow::query()
                ->where('follower_type', $this->modelMorphClass('user'))
                ->where('follower_id', $accountId)
                ->get()
                ->map(fn (Follow $follow): array => [
                    'follower_type' => $follow->follower_type,
                    'follower_id' => $follow->follower_id,
                    'followable_id' => $follow->followable_id,
                    'followable_type' => $follow->followable_type,
                    'status' => $follow->status,
                    'followed_at' => $follow->followed_at?->toISOString(),
                    'unfollowed_at' => $follow->unfollowed_at?->toISOString(),
                    'notification_level' => $follow->notification_level,
                    'notification_preferences' => $follow->notification_preferences,
                    'muted_at' => $follow->muted_at?->toIso8601String(),
                    'blocked_at' => $follow->blocked_at?->toIso8601String(),
                    'metadata' => $follow->metadata,
                    'source' => $follow->source,
                ])
                ->all(),
        ];
    }

    public function detach(string $accountId): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($accountId): void {
            $this->venueFollows($accountId)->delete();
            $this->eventBookmarks($accountId)->delete();

            Response::query()
                ->where('responder_type', $this->modelMorphClass('user'))
                ->where('responder_id', $accountId)
                ->where('respondable_type', $this->modelMorphClass('event'))
                ->where('response_type', 'going')
                ->eachById(static function (Response $response): void {
                    if (! $response->delete()) {
                        throw new \RuntimeException('Response deletion was vetoed.');
                    }
                });

            Follow::query()
                ->where('follower_type', $this->modelMorphClass('user'))
                ->where('follower_id', $accountId)
                ->delete();
        });
    }

    /** @param array<string, mixed> $snapshot */
    public function restore(string $accountId, array $snapshot): void
    {
        if (! $this->validId($accountId)) {
            return;
        }

        \Illuminate\Support\Facades\DB::transaction(fn () => $this->restoreSnapshot($accountId, $snapshot));
    }

    /** @param array<string, mixed> $snapshot */
    private function restoreSnapshot(string $accountId, array $snapshot): void
    {
        $userClass = MorphModelResolver::resolve('user');
        $user = $userClass::query()->lockForUpdate()->find($accountId);

        if (! $user instanceof Model || ! $user instanceof CanInteract) {
            return;
        }

        foreach ($this->snapshotRows($snapshot['user_venue'] ?? null) as $data) {
            if (! $this->validId($data['followable_id'] ?? null)
                || ($data['followable_type'] ?? null) !== $this->modelMorphClass('venue')) {
                continue;
            }

            OwnerContext::withOwner(null, function () use ($data, $user): void {
                $follow = Follow::query()->firstOrCreate(
                    [
                        'follower_type' => $user->getMorphClass(),
                        'follower_id' => $user->getKey(),
                        'followable_type' => $data['followable_type'],
                        'followable_id' => $data['followable_id'],
                    ],
                    [
                        'status' => $data['status'] ?? 'active',
                        'followed_at' => $data['followed_at'] ?? now(),
                        'unfollowed_at' => $data['unfollowed_at'] ?? null,
                        'notification_level' => $data['notification_level'] ?? null,
                        'notification_preferences' => $data['notification_preferences'] ?? null,
                        'muted_at' => $data['muted_at'] ?? null,
                        'blocked_at' => $data['blocked_at'] ?? null,
                        'metadata' => $data['metadata'] ?? null,
                        'source' => $data['source'] ?? 'restore',
                    ],
                );

                if (! $follow->exists) {
                    throw new \RuntimeException('Follow restoration was vetoed.');
                }
            });
        }

        foreach ($this->snapshotRows($snapshot['event_saves'] ?? null) as $data) {
            if (! $this->validId($data['bookmarkable_id'] ?? null)) {
                continue;
            }

            OwnerContext::withOwner(null, function () use ($data, $user): void {
                $bookmark = Bookmark::query()->firstOrCreate(
                    [
                        'bookmarker_type' => $user->getMorphClass(),
                        'bookmarker_id' => $user->getKey(),
                        'bookmarkable_type' => $this->modelMorphClass('event'),
                        'bookmarkable_id' => $data['bookmarkable_id'],
                    ],
                    [
                        'status' => 'active',
                        'bookmarked_at' => $data['bookmarked_at'] ?? now(),
                    ],
                );

                if (! $bookmark->exists) {
                    throw new \RuntimeException('Bookmark restoration was vetoed.');
                }
            });
        }

        foreach ($this->snapshotRows($snapshot['event_attendees'] ?? null) as $data) {
            $visibility = $data['visibility'] ?? null;

            if (! $this->validId($data['event_id'] ?? null)
                || ($data['response_type'] ?? null) !== 'going'
                || ! is_string($visibility)
                || trim($visibility) === ''
                || mb_strlen($visibility) > 255) {
                continue;
            }

            OwnerContext::withOwner(null, function () use ($data, $user, $visibility): void {
                $eventClass = MorphModelResolver::resolve('event');
                $event = $eventClass::query()->find($data['event_id'] ?? null);

                if (! $event instanceof Model || ! $event instanceof Respondable) {
                    return;
                }

                if (Response::query()->forOwner()->forResponder($user)->forRespondable($event)->lockForUpdate()->first() instanceof Response) {
                    return;
                }

                $this->engagementManager->respond($user, $event, 'going', [
                    'visibility' => $visibility,
                    'source' => $data['source'] ?? null,
                    'metadata' => $data['metadata'] ?? null,
                ]);
            });
        }

        foreach ($this->snapshotRows($snapshot['followings'] ?? null) as $data) {
            $type = $data['followable_type'] ?? null;
            $model = is_string($type) ? Relation::getMorphedModel($type) : null;

            if (! $this->validId($data['followable_id'] ?? null) || $model === null || ! is_a($model, Followable::class, true)) {
                continue;
            }

            OwnerContext::withOwner(null, function () use ($data, $user): void {
                $follow = Follow::query()->firstOrCreate(
                    [
                        'follower_type' => $user->getMorphClass(),
                        'follower_id' => $user->getKey(),
                        'followable_type' => $data['followable_type'],
                        'followable_id' => $data['followable_id'],
                    ],
                    [
                        'status' => $data['status'] ?? 'active',
                        'followed_at' => isset($data['followed_at']) ? CarbonImmutable::parse($data['followed_at']) : CarbonImmutable::now(),
                        'unfollowed_at' => $data['unfollowed_at'] ?? null,
                        'notification_level' => $data['notification_level'] ?? null,
                        'notification_preferences' => $data['notification_preferences'] ?? null,
                        'muted_at' => $data['muted_at'] ?? null,
                        'blocked_at' => $data['blocked_at'] ?? null,
                        'metadata' => $data['metadata'] ?? null,
                        'source' => $data['source'] ?? 'restore',
                    ],
                );

                if (! $follow->exists) {
                    throw new \RuntimeException('Follow restoration was vetoed.');
                }
            });
        }
    }

    /** @return list<array<string, mixed>> */
    private function snapshotRows(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) && Str::isUuid($id);
    }

    /**
     * @return Builder<Follow>
     */
    private function venueFollows(string $accountId): Builder
    {
        return Follow::query()
            ->where('follower_type', $this->modelMorphClass('user'))
            ->where('follower_id', $accountId)
            ->where('followable_type', $this->modelMorphClass('venue'));
    }

    /**
     * @return Builder<Bookmark>
     */
    private function eventBookmarks(string $accountId): Builder
    {
        return Bookmark::query()
            ->where('bookmarker_type', $this->modelMorphClass('user'))
            ->where('bookmarker_id', $accountId)
            ->where('bookmarkable_type', $this->modelMorphClass('event'));
    }

    private function modelMorphClass(string $alias): string
    {
        $modelClass = MorphModelResolver::resolve($alias);

        return (new $modelClass)->getMorphClass();
    }
}
