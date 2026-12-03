<?php

declare(strict_types=1);

namespace App\Features\Engagement\Queries;

use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use App\Features\Engagement\Api\EngagementActivity;
use App\Features\Engagement\Api\EngagementActivityReader;
use App\Features\Engagement\Api\EngagementSubjectType;
use App\Features\Engagement\Api\EventEngagement;
use App\Features\Engagement\Api\EventEngagementState;
use App\Features\Engagement\Api\FollowState;
use App\Features\Engagement\Api\SubjectFollows;
use App\Features\Institutions\Api\InstitutionLookup;
use App\Features\Persons\Api\PersonLookup;
use App\Features\References\Api\ReferenceLookup;
use App\Models\User;
use App\Platform\Models\MorphModelResolver;
use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Engagement-owned reader over the package interaction tables.
 *
 * Returns immutable follow, bookmark and response state through Engagement APIs.
 */
final readonly class EloquentEngagementReader implements EngagementActivityReader, EventEngagement, SubjectFollows
{
    public function __construct(
        private InstitutionLookup $institutions,
        private PersonLookup $persons,
        private ReferenceLookup $references,
    ) {}

    public function followedSubjectIds(string $accountId, EngagementSubjectType $subjectType): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(Follow::query()
            ->where('follower_type', (new User)->getMorphClass())
            ->where('follower_id', $accountId)
            ->where('followable_type', $this->subjectMorphClass($subjectType))
            ->where('status', 'active')
            ->pluck('followable_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @param  list<EngagementSubjectType>  $subjectTypes
     * @return array<string, list<string>>
     */
    public function followedSubjectIdsByTypes(string $accountId, array $subjectTypes): array
    {
        /** @var array<string, EngagementSubjectType> $morphToType */
        $morphToType = [];

        foreach ($subjectTypes as $subjectType) {
            $morphToType[$this->subjectMorphClass($subjectType)] = $subjectType;
        }

        if ($morphToType === []) {
            return [];
        }

        $result = [];

        foreach ($subjectTypes as $subjectType) {
            $result[$subjectType->value] = [];
        }

        if (! Str::isUuid($accountId)) {
            return $result;
        }

        foreach (Follow::query()
            ->where('follower_type', (new User)->getMorphClass())
            ->where('follower_id', $accountId)
            ->whereIn('followable_type', array_keys($morphToType))
            ->where('status', 'active')
            ->select(['id', 'followable_type', 'followable_id'])->lazyById(100) as $follow) {
            $subjectType = $morphToType[(string) $follow->getAttribute('followable_type')] ?? null;

            if (! $subjectType instanceof EngagementSubjectType) {
                continue;
            }

            $result[$subjectType->value][] = (string) $follow->getAttribute('followable_id');
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    public function followerAccountIds(EngagementSubjectType $subjectType, string $subjectId): array
    {
        if (! Str::isUuid($subjectId)) {
            return [];
        }

        return array_values(Follow::query()
            ->where('follower_type', (new User)->getMorphClass())
            ->where('followable_type', $this->subjectMorphClass($subjectType))
            ->where('followable_id', $subjectId)
            ->where('status', 'active')
            ->pluck('follower_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function savedEventIds(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(Bookmark::query()
            ->where('bookmarker_type', (new User)->getMorphClass())
            ->where('bookmarker_id', $accountId)
            ->where('bookmarkable_type', $this->morphType('event'))
            ->where('status', 'active')
            ->pluck('bookmarkable_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @param  list<string>  $eventIds
     * @return list<string>
     */
    public function savedEventIdsFor(string $accountId, array $eventIds): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        $eventIds = $this->uniqueIds($eventIds);

        if (count($eventIds) > 500) {
            $result = [];

            foreach (array_chunk($eventIds, 500) as $batch) {
                array_push($result, ...$this->savedEventIdsFor($accountId, $batch));
            }

            return $result;
        }

        if ($eventIds === []) {
            return [];
        }

        return array_values(Bookmark::query()
            ->where('bookmarker_type', (new User)->getMorphClass())
            ->where('bookmarker_id', $accountId)
            ->where('bookmarkable_type', $this->morphType('event'))
            ->whereIn('bookmarkable_id', $eventIds)
            ->where('status', 'active')
            ->pluck('bookmarkable_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function goingEventIds(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(Response::query()
            ->where('responder_type', (new User)->getMorphClass())
            ->where('responder_id', $accountId)
            ->where('respondable_type', $this->morphType('event'))
            ->where('response_type', 'going')
            ->where('status', 'active')
            ->pluck('respondable_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @param  list<string>  $eventIds
     * @return list<string>
     */
    public function goingEventIdsFor(string $accountId, array $eventIds): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        $eventIds = $this->uniqueIds($eventIds);

        if (count($eventIds) > 500) {
            $result = [];

            foreach (array_chunk($eventIds, 500) as $batch) {
                array_push($result, ...$this->goingEventIdsFor($accountId, $batch));
            }

            return $result;
        }

        if ($eventIds === []) {
            return [];
        }

        return array_values(Response::query()
            ->where('responder_type', (new User)->getMorphClass())
            ->where('responder_id', $accountId)
            ->where('respondable_type', $this->morphType('event'))
            ->whereIn('respondable_id', $eventIds)
            ->where('response_type', 'going')
            ->where('status', 'active')
            ->pluck('respondable_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function hasSavedEvent(string $accountId, string $eventId): bool
    {
        if (! Str::isUuid($accountId) || ! Str::isUuid($eventId)) {
            return false;
        }

        return Bookmark::query()
            ->where('bookmarker_type', (new User)->getMorphClass())
            ->where('bookmarker_id', $accountId)
            ->where('bookmarkable_type', $this->morphType('event'))
            ->where('bookmarkable_id', $eventId)
            ->where('status', 'active')
            ->exists();
    }

    public function isGoingToEvent(string $accountId, string $eventId): bool
    {
        if (! Str::isUuid($accountId) || ! Str::isUuid($eventId)) {
            return false;
        }

        return Response::query()
            ->where('responder_type', (new User)->getMorphClass())
            ->where('responder_id', $accountId)
            ->where('respondable_type', $this->morphType('event'))
            ->where('respondable_id', $eventId)
            ->where('response_type', 'going')
            ->where('status', 'active')
            ->exists();
    }

    public function stateFor(string $accountId, string $eventId): EventEngagementState
    {
        return $this->statesFor($accountId, [$eventId])[$eventId]
            ?? new EventEngagementState(false, false, 0, 0);
    }

    /**
     * @param  list<string>  $eventIds
     * @return array<string, EventEngagementState>
     */
    public function statesFor(string $accountId, array $eventIds): array
    {
        $eventIds = $this->uniqueIds($eventIds);

        if (count($eventIds) > 500) {
            $result = [];

            foreach (array_chunk($eventIds, 500) as $batch) {
                $result += $this->statesFor($accountId, $batch);
            }

            return $result;
        }

        if ($eventIds === []) {
            return [];
        }

        $eventMorphClass = $this->morphType('event');

        $accountType = (new User)->getMorphClass();

        $saved = Bookmark::query()
            ->where('bookmarkable_type', $eventMorphClass)
            ->whereIn('bookmarkable_id', $eventIds)
            ->where('status', 'active')
            ->selectRaw('bookmarkable_id, count(*) as aggregate, max(case when bookmarker_type = ? and bookmarker_id = ? then 1 else 0 end) as account_matches', [$accountType, Str::isUuid($accountId) ? $accountId : null])
            ->groupBy('bookmarkable_id')
            ->toBase()
            ->get()
            ->keyBy('bookmarkable_id');

        $going = Response::query()
            ->where('respondable_type', $eventMorphClass)
            ->whereIn('respondable_id', $eventIds)
            ->where('response_type', 'going')
            ->where('status', 'active')
            ->selectRaw('respondable_id, count(*) as aggregate, max(case when responder_type = ? and responder_id = ? then 1 else 0 end) as account_matches', [$accountType, Str::isUuid($accountId) ? $accountId : null])
            ->groupBy('respondable_id')
            ->toBase()
            ->get()
            ->keyBy('respondable_id');

        $states = [];

        foreach ($eventIds as $eventId) {
            $savedRow = $saved->get($eventId);
            $goingRow = $going->get($eventId);

            $states[$eventId] = new EventEngagementState(
                isSaved: (int) ($savedRow->account_matches ?? 0) === 1,
                isGoing: (int) ($goingRow->account_matches ?? 0) === 1,
                savesCount: (int) ($savedRow->aggregate ?? 0),
                goingCount: (int) ($goingRow->aggregate ?? 0),
            );
        }

        return $states;
    }

    public function followStateFor(
        string $accountId,
        EngagementSubjectType $subjectType,
        string $subjectId,
    ): FollowState {
        return $this->followStatesFor($accountId, $subjectType, [$subjectId])[$subjectId]
            ?? new FollowState(false, 0);
    }

    /**
     * @param  list<string>  $subjectIds
     * @return array<string, FollowState>
     */
    public function followStatesFor(
        string $accountId,
        EngagementSubjectType $subjectType,
        array $subjectIds,
    ): array {
        $subjectIds = $this->uniqueIds($subjectIds);

        if (count($subjectIds) > 500) {
            $result = [];

            foreach (array_chunk($subjectIds, 500) as $batch) {
                $result += $this->followStatesFor($accountId, $subjectType, $batch);
            }

            return $result;
        }

        if ($subjectIds === []) {
            return [];
        }

        $subjectMorphClass = $this->subjectMorphClass($subjectType);

        $follows = Follow::query()
            ->where('followable_type', $subjectMorphClass)
            ->whereIn('followable_id', $subjectIds)
            ->where('status', 'active')
            ->selectRaw('followable_id, count(*) as aggregate, max(case when follower_type = ? and follower_id = ? then 1 else 0 end) as account_matches', [(new User)->getMorphClass(), Str::isUuid($accountId) ? $accountId : null])
            ->groupBy('followable_id')
            ->toBase()
            ->get()
            ->keyBy('followable_id');

        $states = [];

        foreach ($subjectIds as $subjectId) {
            $row = $follows->get($subjectId);

            $states[$subjectId] = new FollowState(
                isFollowing: (int) ($row->account_matches ?? 0) === 1,
                followersCount: (int) ($row->aggregate ?? 0),
            );
        }

        return $states;
    }

    public function followerCount(EngagementSubjectType $subjectType, string $subjectId): int
    {
        if (! Str::isUuid($subjectId)) {
            return 0;
        }

        return Follow::query()
            ->where('followable_type', $this->subjectMorphClass($subjectType))
            ->where('followable_id', $subjectId)
            ->where('status', 'active')
            ->count();
    }

    public function bookmarkActivity(string $bookmarkId): ?EngagementActivity
    {
        if (! Str::isUuid($bookmarkId)) {
            return null;
        }

        return $this->activity(
            Bookmark::query()->whereKey($bookmarkId)->first(),
            'bookmarker_type',
            'bookmarker_id',
            'bookmarked_at',
        );
    }

    public function responseActivity(string $responseId): ?EngagementActivity
    {
        if (! Str::isUuid($responseId)) {
            return null;
        }

        return $this->activity(
            Response::query()->whereKey($responseId)->first(),
            'responder_type',
            'responder_id',
            'responded_at',
        );
    }

    public function followActivity(string $followId): ?EngagementActivity
    {
        if (! Str::isUuid($followId)) {
            return null;
        }

        return $this->activity(
            Follow::query()->whereKey($followId)->first(),
            'follower_type',
            'follower_id',
            'followed_at',
        );
    }

    public function hasEarlierBookmarkActivity(
        string $actorType,
        string $actorId,
        CarbonImmutable $before,
        string $excludingId,
    ): bool {
        return $this->hasEarlierActivity(
            Bookmark::class,
            'bookmarker_type',
            'bookmarker_id',
            'bookmarked_at',
            $actorType,
            $actorId,
            $before,
            $excludingId,
        );
    }

    public function hasEarlierResponseActivity(
        string $actorType,
        string $actorId,
        CarbonImmutable $before,
        string $excludingId,
    ): bool {
        return $this->hasEarlierActivity(
            Response::class,
            'responder_type',
            'responder_id',
            'responded_at',
            $actorType,
            $actorId,
            $before,
            $excludingId,
        );
    }

    public function hasEarlierFollowActivity(
        string $actorType,
        string $actorId,
        CarbonImmutable $before,
        string $excludingId,
    ): bool {
        return $this->hasEarlierActivity(
            Follow::class,
            'follower_type',
            'follower_id',
            'followed_at',
            $actorType,
            $actorId,
            $before,
            $excludingId,
        );
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function hasEarlierActivity(
        string $modelClass,
        string $actorTypeColumn,
        string $actorIdColumn,
        string $occurredColumn,
        string $actorType,
        string $actorId,
        CarbonImmutable $before,
        string $excludingId,
    ): bool {
        return Str::isUuid($actorId) && Str::isUuid($excludingId) && $modelClass::query()
            ->where($actorTypeColumn, $actorType)
            ->where($actorIdColumn, $actorId)
            ->where($occurredColumn, '<', $before->setTimezone(config('app.timezone', 'UTC')))
            ->whereKeyNot($excludingId)
            ->exists();
    }

    private function activity(
        ?Model $source,
        string $actorTypeColumn,
        string $actorIdColumn,
        string $occurredColumn,
    ): ?EngagementActivity {
        if (! $source instanceof Model) {
            return null;
        }

        $actorType = $this->scalarString($source->getAttribute($actorTypeColumn));
        $actorId = $this->scalarString($source->getAttribute($actorIdColumn));

        if ($actorType === null || $actorId === null) {
            return null;
        }

        $status = $source->getAttribute('status');
        $status = $status instanceof BackedEnum
            ? (string) $status->value
            : $this->scalarString($status);

        $occurredAt = $source->getAttribute($occurredColumn) ?? $source->getAttribute('created_at');
        $occurredAt = $occurredAt instanceof DateTimeInterface
            ? CarbonImmutable::instance($occurredAt)->utc()
            : null;

        $metadata = $source->getAttribute('metadata');
        $metadata = is_array($metadata) ? $metadata : [];

        return new EngagementActivity(
            id: (string) $source->getKey(),
            actorType: $actorType,
            actorId: $actorId,
            status: $status,
            occurredAt: $occurredAt,
            metadata: $metadata,
        );
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function uniqueIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            $ids,
            Str::isUuid(...),
        )));
    }

    private function scalarString(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if ($value instanceof BackedEnum && is_string($value->value)) {
            return $value->value;
        }

        return null;
    }

    private function subjectMorphClass(EngagementSubjectType $subjectType): string
    {
        return match ($subjectType) {
            EngagementSubjectType::Venue => $this->morphType('venue'),
            EngagementSubjectType::Person => $this->persons->personMorphType(),
            EngagementSubjectType::Institution => $this->institutions->institutionMorphType(),
            EngagementSubjectType::Reference => $this->references->referenceMorphType(),
            EngagementSubjectType::Series => $this->morphType('series'),
        };
    }

    private function morphType(string $alias): string
    {
        $modelClass = MorphModelResolver::resolve($alias);

        return (new $modelClass)->getMorphClass();
    }
}
