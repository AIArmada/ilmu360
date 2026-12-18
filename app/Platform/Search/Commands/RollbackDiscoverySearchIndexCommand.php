<?php

declare(strict_types=1);

namespace App\Platform\Search\Commands;

use App\Platform\Search\Models\DiscoverySearchAliasState;
use App\Platform\Search\Typesense\DiscoverySurface;
use App\Platform\Search\Typesense\DiscoveryTypesenseClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

#[Description('Roll a discovery search alias back to its previous physical collection')]
#[Signature('discovery:rollback-search-index {--surface=all}')]
final class RollbackDiscoverySearchIndexCommand extends Command
{
    public function handle(DiscoveryTypesenseClient $client): int
    {
        $failures = 0;

        foreach ($this->surfaces() as $surface) {
            $state = DiscoverySearchAliasState::query()->where('surface', $surface->value)->first();

            if ($state === null || $state->previous_collection === null || $state->previous_collection === '') {
                $this->error('No previous collection recorded for '.$surface->value.'.');
                $failures++;

                continue;
            }

            $client->upsertAlias($surface->alias(), $state->previous_collection);

            DB::transaction(function () use ($state): void {
                $current = $state->current_collection;
                $state->update([
                    'current_collection' => $state->previous_collection,
                    'previous_collection' => $current,
                ]);
            });

            $this->components->twoColumnDetail($surface->value, $state->previous_collection);
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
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
