<?php

declare(strict_types=1);

namespace App\Platform\Search\Commands;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Platform\Search\Models\DiscoverySearchAliasState;
use App\Platform\Search\Models\DiscoverySearchOutbox;
use App\Platform\Search\Typesense\DiscoveryDocumentProvider;
use App\Platform\Search\Typesense\DiscoverySearchOutboxProcessor;
use App\Platform\Search\Typesense\DiscoverySurface;
use App\Platform\Search\Typesense\DiscoveryTypesenseClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

#[Description('Rebuild a versioned discovery collection and atomically swap its alias')]
#[Signature('discovery:rebuild-search-index {--surface=all} {--chunk=250}')]
final class RebuildDiscoverySearchIndexCommand extends Command
{
    public function handle(
        DiscoveryTypesenseClient $client,
        DiscoveryDocumentProvider $provider,
        DiscoverySearchOutboxProcessor $processor,
    ): int {
        $chunk = max(1, min(1000, (int) $this->option('chunk')));
        $failures = 0;

        foreach ($this->surfaces() as $surface) {
            try {
                $this->rebuildSurface($surface, $chunk, $client, $provider, $processor);
            } catch (Throwable $exception) {
                $failures++;
                $this->error('Rebuild failed for '.$surface->value.': '.$exception::class.': '.$exception->getMessage());
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function rebuildSurface(
        DiscoverySurface $surface,
        int $chunk,
        DiscoveryTypesenseClient $client,
        DiscoveryDocumentProvider $provider,
        DiscoverySearchOutboxProcessor $processor,
    ): void {
        if (! $processor->tryAcquireSurfaceLock($surface)) {
            throw new RuntimeException('Another discovery search publication holds the '.$surface->value.' surface lock.');
        }

        try {
            $this->rebuildLockedSurface($surface, $chunk, $client, $provider, $processor);
        } finally {
            $processor->releaseSurfaceLock($surface);
        }
    }

    private function rebuildLockedSurface(
        DiscoverySurface $surface,
        int $chunk,
        DiscoveryTypesenseClient $client,
        DiscoveryDocumentProvider $provider,
        DiscoverySearchOutboxProcessor $processor,
    ): void {
        $alias = $surface->alias();
        $physical = $alias.'_'.now()->format('YmdHis').'_'.Str::lower((string) Str::ulid());
        $imported = 0;
        $rowErrors = 0;
        /** @var array<string, true> $seenIds */
        $seenIds = [];

        $boundary = $this->outboxBoundary($surface);

        $client->createCollection($provider->schemaFor($surface, $physical));

        try {
            OwnerContext::withOwner(null, function () use ($surface, $chunk, $provider, $client, $physical, &$imported, &$rowErrors, &$seenIds): void {
                $provider->publicQuery($surface)->chunkById($chunk, function ($models) use ($provider, $client, $physical, &$imported, &$rowErrors, &$seenIds): void {
                    $documents = [];

                    foreach ($models as $model) {
                        $seenIds[(string) $model->getKey()] = true;
                        $document = $provider->documentFor($model);

                        if ($document !== null) {
                            $documents[] = $document;
                        } else {
                            unset($seenIds[(string) $model->getKey()]);
                        }
                    }

                    if ($documents === []) {
                        return;
                    }

                    $results = $client->importDocuments($physical, $documents);

                    foreach ($results as $result) {
                        if ($result['success'] === true) {
                            $imported++;
                        } else {
                            $rowErrors++;
                        }
                    }
                });
            });

            if ($rowErrors > 0) {
                throw new RuntimeException('Rebuild row errors for '.$surface->value.': '.$rowErrors.'.');
            }

            $this->replayBoundary($surface, $physical, $boundary, $provider, $processor, $seenIds);
        } catch (Throwable $exception) {
            $this->deleteCollectionIfNotAliased($client, $alias, $physical);

            throw $exception;
        }

        $previous = $this->previousCollection($client, $surface, $alias);

        try {
            $client->upsertAlias($alias, $physical);
        } catch (Throwable $exception) {
            $this->deleteCollectionIfNotAliased($client, $alias, $physical);

            throw $exception;
        }

        try {
            DB::transaction(function () use ($surface, $physical, $previous): void {
                $state = DiscoverySearchAliasState::query()->where('surface', $surface->value)->lockForUpdate()->first();

                if ($state === null) {
                    DiscoverySearchAliasState::create([
                        'surface' => $surface->value,
                        'current_collection' => $physical,
                        'previous_collection' => $previous,
                    ]);

                    return;
                }

                $expectedCurrent = $previous;
                $actualCurrent = (string) $state->current_collection;

                if ($expectedCurrent !== null && $actualCurrent !== $expectedCurrent && $actualCurrent !== $physical) {
                    throw new RuntimeException('Alias state for '.$surface->value.' changed during rebuild.');
                }

                $state->update([
                    'previous_collection' => $actualCurrent !== $physical ? $actualCurrent : $previous,
                    'current_collection' => $physical,
                ]);
            });
        } catch (Throwable $exception) {
            if (! empty($previous)) {
                try {
                    $client->upsertAlias($alias, $previous);
                } catch (Throwable) {
                    $this->error('Alias for '.$surface->value.' may diverge from recorded state after a failed rebuild swap; recorded state was not updated.');
                }
            }

            throw $exception;
        }

        $drained = ['completed' => 0, 'deleted' => 0];

        try {
            $drained = OwnerContext::withOwner(null, fn (): array => $processor->process(500, $surface));
        } catch (Throwable $exception) {
            $this->error('Post-swap drain for '.$surface->value.' failed; outbox rows remain for retry: '.$exception->getMessage());
        }

        $this->components->twoColumnDetail($surface->value, $physical.' imported='.$imported.' drained='.(int) ($drained['completed'] ?? 0));
    }

    /**
     * @return array{created_at: string, id: string}|null
     */
    private function outboxBoundary(DiscoverySurface $surface): ?array
    {
        $latest = DiscoverySearchOutbox::query()
            ->where('surface', $surface->value)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first(['created_at', 'id']);

        if ($latest === null) {
            return null;
        }

        $createdAt = $latest->created_at;

        return [
            'created_at' => $createdAt instanceof \DateTimeInterface ? $createdAt->format('Y-m-d H:i:s.u') : (string) $createdAt,
            'id' => (string) $latest->id,
        ];
    }

    /**
     * @param  array{created_at: string, id: string}|null  $boundary
     * @param  array<string, true>  $seenIds
     */
    private function replayBoundary(
        DiscoverySurface $surface,
        string $physical,
        ?array $boundary,
        DiscoveryDocumentProvider $provider,
        DiscoverySearchOutboxProcessor $processor,
        array &$seenIds,
    ): void {
        if ($boundary === null) {
            $boundary = ['created_at' => '1970-01-01 00:00:00.000000', 'id' => '00000000-0000-0000-0000-000000000000'];
        }

        for ($iteration = 0; $iteration < 10; $iteration++) {
            $stats = OwnerContext::withOwner(null, fn (): array => $processor->process(500, $surface, $physical, $boundary));

            foreach ($stats['affected'] as $affected) {
                if ($affected['outcome'] === 'deleted') {
                    unset($seenIds[$affected['record_id']]);
                } else {
                    $seenIds[$affected['record_id']] = true;
                }
            }

            if ((int) $stats['failed'] > 0 || (int) $stats['retried'] > 0) {
                break;
            }

            if ($this->boundaryRowsRemain($surface, $boundary)) {
                continue;
            }

            $expected = OwnerContext::withOwner(null, fn (): int => $provider->publicQuery($surface)->count());

            if ($expected === count($seenIds)) {
                return;
            }
        }

        throw new RuntimeException('Rebuild for '.$surface->value.' aborted before swap: outbox mutations after the rebuild boundary did not drain cleanly.');
    }

    /**
     * @param  array{created_at: string, id: string}  $boundary
     */
    private function boundaryRowsRemain(DiscoverySurface $surface, array $boundary): bool
    {
        return DiscoverySearchOutbox::query()
            ->where('surface', $surface->value)
            ->whereIn('status', [DiscoverySearchOutbox::STATUS_PENDING, DiscoverySearchOutbox::STATUS_PROCESSING, DiscoverySearchOutbox::STATUS_FAILED])
            ->where(
                fn ($query) => $query->where('created_at', '>', $boundary['created_at'])
                    ->orWhere(fn ($tie) => $tie->where('created_at', $boundary['created_at'])->where('id', '>', $boundary['id'])),
            )
            ->exists();
    }

    private function previousCollection(DiscoveryTypesenseClient $client, DiscoverySurface $surface, string $alias): ?string
    {
        $state = DiscoverySearchAliasState::query()->where('surface', $surface->value)->first();

        if ($state !== null && (string) $state->current_collection !== '') {
            return (string) $state->current_collection;
        }

        $remote = $client->retrieveAlias($alias)['collection_name'] ?? null;

        return is_string($remote) && $remote !== '' ? $remote : null;
    }

    private function deleteCollectionIfNotAliased(DiscoveryTypesenseClient $client, string $alias, string $physical): void
    {
        try {
            $current = $client->retrieveAlias($alias)['collection_name'] ?? null;

            if (is_string($current) && $current === $physical) {
                $this->error('Skipped cleanup of '.$physical.' because the alias points to it.');

                return;
            }

            $client->deleteCollection($physical);
        } catch (Throwable) {
        }
    }

    /**
     * @return list<DiscoverySurface>
     */
    private function surfaces(): array
    {
        $value = $this->option('surface');

        if (! is_string($value) || trim($value) === '' || trim($value) === 'all') {
            return DiscoverySurface::all();
        }

        $surface = DiscoverySurface::tryFrom(trim($value));

        if ($surface === null) {
            throw new InvalidArgumentException('Unknown discovery search surface: '.$value);
        }

        return [$surface];
    }
}
