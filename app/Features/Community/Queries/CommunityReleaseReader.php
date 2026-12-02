<?php

declare(strict_types=1);

namespace App\Features\Community\Queries;

use App\Features\Community\Models\CommunityRelease;
use App\Features\Community\Persistence\CommunityReleaseCacheStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class CommunityReleaseReader
{
    /** @return array<string, mixed> */
    public function latest(): array
    {
        $query = CommunityRelease::query()
            ->useWritePdo()
            ->orderByDesc('period_end')
            ->orderByDesc('published_at')
            ->orderByDesc('id');

        $payload = $query->getConnection()->transactionLevel() > 0
            ? $this->payload($query->first())
            : $this->cachedPayload($query);

        $payload['freshness']['read_at'] = CarbonImmutable::now('UTC')->toIso8601String();

        return $payload;
    }

    /**
     * @param  Builder<CommunityRelease>  $query
     * @return array{status: string, freshness: array<string, string|null>, period?: array{start: string, end: string}, sharer_count?: int, participant_count?: int, cells?: array<string, mixed>, message?: string}
     */
    private function cachedPayload(Builder $query): array
    {
        $id = (clone $query)->value('id');

        if (! is_string($id)) {
            return $this->payload(null);
        }

        return app(CommunityReleaseCacheStore::class)->remember(
            $id,
            fn (): array => $this->payload(CommunityRelease::query()->useWritePdo()->find($id)),
        );
    }

    /** @return array{status: string, freshness: array<string, string|null>, period?: array{start: string, end: string}, sharer_count?: int, participant_count?: int, cells?: array<string, mixed>, message?: string} */
    private function payload(?CommunityRelease $release): array
    {
        if (! $release instanceof CommunityRelease) {
            return [
                'status' => 'insufficient-data',
                'message' => 'No community release has been published yet.',
                'freshness' => [],
            ];
        }

        return [
            'status' => 'released',
            'period' => ['start' => (string) $release->period_start, 'end' => (string) $release->period_end],
            'sharer_count' => (int) $release->sharer_count,
            'participant_count' => (int) $release->participant_count,
            'cells' => $release->cells,
            'freshness' => ['published_at' => $release->published_at?->toIso8601String()],
        ];
    }
}
