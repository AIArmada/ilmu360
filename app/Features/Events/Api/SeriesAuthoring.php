<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

use App\Shared\Directory\FollowableSubject;

interface SeriesAuthoring
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function save(array $data, ?string $seriesId = null): string;

    public function delete(string $seriesId): bool;

    public function findFollowableSeries(string $identifier): ?FollowableSubject;

    /**
     * @param  list<string>  $seriesIds
     */
    public function deleteMany(array $seriesIds): int;

    /** @return array<string, string> */
    public function titleOptions(): array;

    /**
     * @return array{id: string, slug: string, title: string}|null
     */
    public function shareIdentityBySlug(string $slug): ?array;

    public function isPubliclyReachable(string $seriesId): bool;
}
