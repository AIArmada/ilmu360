<?php

declare(strict_types=1);

namespace App\Platform\Search\Commands;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Platform\Search\Models\DiscoverySearchAliasState;
use App\Platform\Search\Models\DiscoverySearchOutbox;
use App\Platform\Search\Models\DiscoverySearchStatus;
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
        $chunk = clamp((int) $this->option('chunk'), 1, 1000);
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
        $client->createCollection($provider->schemaFor($surface, $physical));

        try {
            OwnerContext::withOwner(null, function () use ($surface, $chunk, $provider, $client, $physical, &$imported, &$rowErrors): void {
                $provider->publicQuery($surface)->chunkById($chunk, function ($models) use ($provider, $client, $physical, &$imported, &$rowErrors): void {
                    $provider->prepareBatch($models);
                    $documents = [];

                    foreach ($models as $model) {
                        $document = $provider->documentFor($model);

                        if ($document !== null) {
                            $documents[] = $document;

                        }
                    }

                    if ($documents === []) {
                        return;
                    }

                    $results = $client->importDocuments($physical, $documents);

                    if (count($results) !== count($documents)) {
                        throw new RuntimeException('Incomplete Typesense import response.');
                    }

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

            $previous = $this->previousCollection($client, $surface, $alias);
            DB::transaction(function () use ($surface, $physical, $previous, $processor, $client, $alias, $provider): void {
                OwnerContext::withOwner(null, function () use ($surface, $physical, $processor, $client, $provider): void {
                    for ($iteration = 0; $iteration < 10; $iteration++) {
                        $stats = $processor->process(500, $surface, $physical);
                        if ($stats['claimed'] < 500 || $stats['failed'] > 0 || $stats['retried'] > 0) {
                            break;
                        }
                    }

                    if (DiscoverySearchOutbox::query()->where('surface', $surface->value)
                        ->whereIn('status', [DiscoverySearchStatus::Pending, DiscoverySearchStatus::Retrying, DiscoverySearchStatus::Processing, DiscoverySearchStatus::Failed])
                        ->exists()) {
                        throw new RuntimeException('Rebuild has outstanding mutations.');
                    }

                    $expected = $provider->publicQuery($surface)->count();
                    if (($client->retrieveCollection($physical)['num_documents'] ?? null) !== $expected) {
                        throw new RuntimeException('Rebuilt collection count differs from PostgreSQL.');
                    }
                });

                $state = DiscoverySearchAliasState::query()->where('surface', $surface->value)->lockForUpdate()->first();

                if ($state !== null && $previous !== null && $state->current_collection !== $previous) {
                    throw new RuntimeException('Alias state changed during rebuild.');
                }

                $client->upsertAlias($alias, $physical);

                if ($state === null) {
                    DiscoverySearchAliasState::create([
                        'surface' => $surface->value,
                        'current_collection' => $physical,
                        'previous_collection' => $previous,
                        'rolled_back_at' => null,
                    ]);

                    return;
                }

                $state->update([
                    'previous_collection' => $previous,
                    'rolled_back_at' => null,
                    'current_collection' => $physical,
                ]);
            });
        } catch (Throwable $exception) {
            if (isset($previous) && ($client->retrieveAlias($alias)['collection_name'] ?? null) === $physical) {
                $client->upsertAlias($alias, $previous);
            }
            $this->deleteCollectionIfNotAliased($client, $alias, $physical);

            throw $exception;
        }

        $this->components->twoColumnDetail($surface->value, $physical.' imported='.$imported);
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
