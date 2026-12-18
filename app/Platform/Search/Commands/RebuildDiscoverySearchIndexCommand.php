<?php

declare(strict_types=1);

namespace App\Platform\Search\Commands;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Platform\Search\Models\DiscoverySearchAliasState;
use App\Platform\Search\Typesense\DiscoveryDocumentProvider;
use App\Platform\Search\Typesense\DiscoverySearchOutboxProcessor;
use App\Platform\Search\Typesense\DiscoverySurface;
use App\Platform\Search\Typesense\DiscoveryTypesenseClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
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
                $this->error('Rebuild failed for '.$surface->value.': '.$exception::class);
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
        $alias = $surface->alias();
        $physical = $alias.'_'.now()->format('YmdHis');
        $imported = 0;
        $rowErrors = 0;

        $client->createCollection($provider->schemaFor($surface, $physical));

        try {
            $expected = OwnerContext::withOwner(null, fn (): int => $provider->publicQuery($surface)->count());

            OwnerContext::withOwner(null, function () use ($surface, $chunk, $provider, $client, $physical, &$imported, &$rowErrors): void {
                $provider->publicQuery($surface)->chunkById($chunk, function ($models) use ($provider, $client, $physical, &$imported, &$rowErrors): void {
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

                    foreach ($results as $result) {
                        if ($result['success'] === true) {
                            $imported++;
                        } else {
                            $rowErrors++;
                        }
                    }
                });
            });

            if ($rowErrors > 0 || $imported !== $expected) {
                throw new \RuntimeException('Rebuild count mismatch for '.$surface->value.': imported '.$imported.', expected '.$expected.', row errors '.$rowErrors.'.');
            }
        } catch (Throwable $exception) {
            $client->deleteCollection($physical);

            throw $exception;
        }

        $previous = $client->retrieveAlias($alias)['collection_name'] ?? null;
        $previous = is_string($previous) && $previous !== '' ? $previous : null;

        $client->upsertAlias($alias, $physical);

        DB::transaction(function () use ($surface, $physical, $previous): void {
            $state = DiscoverySearchAliasState::query()->where('surface', $surface->value)->first();

            if ($state === null) {
                DiscoverySearchAliasState::create([
                    'surface' => $surface->value,
                    'current_collection' => $physical,
                    'previous_collection' => $previous,
                ]);
            } else {
                $state->update([
                    'previous_collection' => $state->current_collection !== $physical ? $state->current_collection : $previous,
                    'current_collection' => $physical,
                ]);
            }
        });

        $drained = OwnerContext::withOwner(null, fn (): array => $processor->process(500, $surface));

        $this->components->twoColumnDetail($surface->value, $physical.' imported='.$imported.' drained='.$drained['completed']);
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
