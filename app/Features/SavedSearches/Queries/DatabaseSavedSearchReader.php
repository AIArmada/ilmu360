<?php

declare(strict_types=1);

namespace App\Features\SavedSearches\Queries;

use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use App\Features\SavedSearches\Api\SavedSearchReader;
use App\Features\SavedSearches\Api\SavedSearchSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

final class DatabaseSavedSearchReader implements SavedSearchReader
{
    public function forOwner(string $ownerType, string $ownerId, ?int $limit = null): array
    {
        if (! Str::isUuid($ownerId) || ($limit !== null && $limit <= 0)) {
            return [];
        }

        $query = $this->ownerQuery($ownerType, $ownerId)->latest()->orderByDesc('id');

        if ($limit !== null) {
            $query->limit($limit);
        }

        return array_values($query->get()->map(fn (SavedSearch $savedSearch): SavedSearchSnapshot => $this->snapshot($savedSearch))->all());
    }

    public function notificationCandidates(): iterable
    {
        $lastUserId = null;
        $lastId = null;

        do {
            $query = SavedSearch::query()->where('notify', '!=', 'off');

            if ($lastUserId !== null && $lastId !== null) {
                $query->where(function (Builder $cursor) use ($lastUserId, $lastId): void {
                    $cursor->where('user_id', '>', $lastUserId)
                        ->orWhere(fn (Builder $sameUser): Builder => $sameUser->where('user_id', $lastUserId)->where('id', '>', $lastId));
                });
            }

            $batch = $query->orderBy('user_id')->orderBy('id')->limit(100)->get();

            foreach ($batch as $savedSearch) {
                $lastUserId = (string) $savedSearch->user_id;
                $lastId = (string) $savedSearch->getKey();

                yield $this->snapshot($savedSearch);
            }
        } while ($batch->count() === 100);
    }

    public function find(string $id): ?SavedSearchSnapshot
    {
        $savedSearch = Str::isUuid($id) ? SavedSearch::query()->find($id) : null;

        return $savedSearch instanceof SavedSearch ? $this->snapshot($savedSearch) : null;
    }

    public function exists(string $id): bool
    {
        return Str::isUuid($id) && SavedSearch::query()->whereKey($id)->exists();
    }

    public function findForOwner(string $ownerType, string $ownerId, string $searchId): ?SavedSearchSnapshot
    {
        if (! Str::isUuid($ownerId) || ! Str::isUuid($searchId)) {
            return null;
        }

        $savedSearch = $this->ownerQuery($ownerType, $ownerId)->find($searchId);

        return $savedSearch instanceof SavedSearch ? $this->snapshot($savedSearch) : null;
    }

    public function hasEarlierForOwner(string $ownerType, string $ownerId, string $excludingId, CarbonImmutable $before): bool
    {
        return Str::isUuid($ownerId) && Str::isUuid($excludingId) && $this->ownerQuery($ownerType, $ownerId)
            ->whereKeyNot($excludingId)
            ->where('created_at', '<', $before->setTimezone(config('app.timezone', 'UTC')))
            ->exists();
    }

    public function restorationSnapshotForOwner(string $ownerType, string $ownerId): array
    {
        if (! Str::isUuid($ownerId)) {
            return [];
        }

        return array_values($this->ownerQuery($ownerType, $ownerId)->get()->map->attributesToArray()->all());
    }

    /** @return Builder<SavedSearch> */
    private function ownerQuery(string $ownerType, string $ownerId): Builder
    {
        return SavedSearch::query()->where('user_type', $ownerType)->where('user_id', $ownerId);
    }

    public function snapshot(SavedSearch $savedSearch): SavedSearchSnapshot
    {
        return new SavedSearchSnapshot(
            id: (string) $savedSearch->getKey(),
            userType: (string) $savedSearch->user_type,
            userId: (string) $savedSearch->user_id,
            name: (string) $savedSearch->name,
            query: $savedSearch->query,
            filters: $savedSearch->filters,
            notify: $savedSearch->notify,
            lat: $savedSearch->lat,
            lng: $savedSearch->lng,
            radiusKm: $savedSearch->radius_km,
            createdAt: $savedSearch->created_at !== null ? CarbonImmutable::instance($savedSearch->created_at) : null,
            payload: $savedSearch->attributesToArray(),
            updatedAt: $savedSearch->updated_at !== null ? CarbonImmutable::instance($savedSearch->updated_at) : null,
        );
    }
}
