<?php

declare(strict_types=1);

namespace App\Platform\Search\Commands;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Platform\Search\Typesense\DiscoveryDocumentProvider;
use App\Platform\Search\Typesense\DiscoverySearchEnqueuer;
use App\Platform\Search\Typesense\DiscoverySurface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Description('Enqueue discovery search index work for existing records, including bulk-writer backfill')]
#[Signature('discovery:enqueue-search-index {surface} {--ids=} {--chunk=250}')]
final class EnqueueDiscoverySearchIndexCommand extends Command
{
    public function handle(
        DiscoverySearchEnqueuer $enqueuer,
        DiscoveryDocumentProvider $provider,
    ): int {
        $surfaceArgument = (string) $this->argument('surface');
        $surface = DiscoverySurface::tryFrom($surfaceArgument);

        if ($surface === null) {
            throw new InvalidArgumentException('Unknown discovery search surface: '.$surfaceArgument);
        }

        if (! $enqueuer->enabled()) {
            $this->error('Discovery search outbox is disabled. Set DISCOVERY_TYPESENSE_OUTBOX_ENABLED=true.');

            return self::FAILURE;
        }

        $chunk = clamp((int) $this->option('chunk'), 1, 1000);
        $idsOption = (string) $this->option('ids');
        $count = 0;

        OwnerContext::withOwner(null, function () use ($provider, $enqueuer, $surface, $chunk, $idsOption, &$count): void {
            if (trim($idsOption) !== '') {
                $ids = array_values(array_filter(array_map(trim(...), explode(',', $idsOption))));

                foreach (array_chunk($ids, $chunk) as $idChunk) {
                    foreach ($idChunk as $id) {
                        $model = $provider->loadModel($surface, $id);

                        if ($model instanceof \Illuminate\Database\Eloquent\Model) {
                            if ($enqueuer->enqueueModel($model) instanceof \App\Platform\Search\Models\DiscoverySearchOutbox) {
                                $count++;
                            }
                        } else {
                            if ($enqueuer->enqueue($surface, $id) instanceof \App\Platform\Search\Models\DiscoverySearchOutbox) {
                                $count++;
                            }
                        }
                    }
                }

                return;
            }

            $provider->publicQuery($surface)
                ->chunkById($chunk, function ($models) use ($enqueuer, &$count): void {
                    $count += $enqueuer->enqueueModels($models);
                });
        });

        $this->components->twoColumnDetail('Enqueued', (string) $count);

        return self::SUCCESS;
    }
}
