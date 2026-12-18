<?php

declare(strict_types=1);

namespace App\Platform\Search\Commands;

use App\Platform\Search\Typesense\DiscoverySearchOutboxProcessor;
use App\Platform\Search\Typesense\DiscoverySurface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Description('Process claimed discovery search outbox rows into Typesense')]
#[Signature('discovery:process-search-outbox {--limit=100} {--surface=} {--prune}')]
final class ProcessDiscoverySearchOutboxCommand extends Command
{
    public function handle(DiscoverySearchOutboxProcessor $processor): int
    {
        $surface = $this->surfaceOption();

        $stats = $processor->process(max(1, (int) $this->option('limit')), $surface);

        $this->components->twoColumnDetail('Claimed', (string) $stats['claimed']);
        $this->components->twoColumnDetail('Completed', (string) $stats['completed']);
        $this->components->twoColumnDetail('Deleted', (string) $stats['deleted']);
        $this->components->twoColumnDetail('Superseded', (string) $stats['superseded']);
        $this->components->twoColumnDetail('Retried', (string) $stats['retried']);
        $this->components->twoColumnDetail('Deferred', (string) $stats['deferred']);
        $this->components->twoColumnDetail('Failed', (string) $stats['failed']);

        if ((bool) $this->option('prune')) {
            $this->components->twoColumnDetail('Pruned', (string) $processor->pruneCompleted());
        }

        return self::SUCCESS;
    }

    private function surfaceOption(): ?DiscoverySurface
    {
        $value = $this->option('surface');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $surface = DiscoverySurface::tryFrom(trim($value));

        if ($surface === null) {
            throw new InvalidArgumentException('Unknown discovery search surface: '.$value);
        }

        return $surface;
    }
}
