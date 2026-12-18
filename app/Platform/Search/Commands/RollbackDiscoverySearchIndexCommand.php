<?php

declare(strict_types=1);

namespace App\Platform\Search\Commands;

use App\Platform\Search\Models\DiscoverySearchAliasState;
use App\Platform\Search\Typesense\DiscoverySearchOutboxProcessor;
use App\Platform\Search\Typesense\DiscoverySurface;
use App\Platform\Search\Typesense\DiscoveryTypesenseClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

#[Description('Roll a discovery search alias back to its previous physical collection')]
#[Signature('discovery:rollback-search-index {--surface=all}')]
final class RollbackDiscoverySearchIndexCommand extends Command
{
    public function handle(DiscoveryTypesenseClient $client, DiscoverySearchOutboxProcessor $processor): int
    {
        $failures = 0;

        foreach ($this->surfaces() as $surface) {
            try {
                $this->rollbackSurface($surface, $client, $processor);
            } catch (Throwable $exception) {
                $failures++;
                $this->error('Rollback failed for '.$surface->value.': '.$exception->getMessage());
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function rollbackSurface(DiscoverySurface $surface, DiscoveryTypesenseClient $client, DiscoverySearchOutboxProcessor $processor): void
    {
        if (! $processor->tryAcquireSurfaceLock($surface)) {
            throw new RuntimeException('Another discovery search publication holds the '.$surface->value.' surface lock.');
        }

        try {
            $this->rollbackLockedSurface($surface, $client);
        } finally {
            $processor->releaseSurfaceLock($surface);
        }
    }

    private function rollbackLockedSurface(DiscoverySurface $surface, DiscoveryTypesenseClient $client): void
    {
        $state = DiscoverySearchAliasState::query()->where('surface', $surface->value)->first();

        if ($state === null || $state->previous_collection === null || $state->previous_collection === '') {
            throw new RuntimeException('No previous collection recorded for '.$surface->value.'.');
        }

        $previous = (string) $state->previous_collection;
        $expectedCurrent = (string) $state->current_collection;
        $alias = $surface->alias();

        if ($client->retrieveCollection($previous) === null) {
            throw new RuntimeException('Previous collection '.$previous.' for '.$surface->value.' does not exist remotely; alias left unchanged.');
        }

        if (($client->retrieveAlias($alias)['collection_name'] ?? null) !== $expectedCurrent) {
            throw new RuntimeException('Remote alias differs from recorded state.');
        }

        app(\App\Platform\Search\Typesense\DiscoverySearchReadiness::class)->invalidate($surface);

        try {
            $client->upsertAlias($alias, $previous);
        } catch (Throwable $exception) {
            if (($client->retrieveAlias($alias)['collection_name'] ?? '') !== $previous) {
                throw $exception;
            }
        }

        try {
            DB::transaction(function () use ($surface, $previous, $expectedCurrent): void {
                $lockedState = DiscoverySearchAliasState::query()->where('surface', $surface->value)->lockForUpdate()->first();

                if ($lockedState === null || (string) $lockedState->current_collection !== $expectedCurrent) {
                    throw new RuntimeException('Alias state for '.$surface->value.' changed during rollback.');
                }

                $lockedState->update([
                    'current_collection' => $previous,
                    'previous_collection' => $expectedCurrent,
                    'rolled_back_at' => now(),
                ]);
            });
        } catch (Throwable $exception) {
            try {
                $client->upsertAlias($alias, $expectedCurrent);
            } catch (Throwable) {
                $this->error('Alias for '.$surface->value.' may diverge from recorded state after a failed rollback; recorded state was not updated.');
            }

            throw $exception;
        }

        $this->components->twoColumnDetail($surface->value, $previous);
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
