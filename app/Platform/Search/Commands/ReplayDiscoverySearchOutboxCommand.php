<?php

declare(strict_types=1);

namespace App\Platform\Search\Commands;

use App\Platform\Search\Typesense\DiscoverySearchOutboxProcessor;
use App\Platform\Search\Typesense\DiscoverySurface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Description('Replay failed discovery search outbox rows')]
#[Signature('discovery:replay-search-outbox {--surface=}')]
final class ReplayDiscoverySearchOutboxCommand extends Command
{
    public function handle(DiscoverySearchOutboxProcessor $processor): int
    {
        $value = $this->option('surface');
        $surface = null;

        if (is_string($value) && trim($value) !== '') {
            $surface = DiscoverySurface::tryFrom(trim($value));

            if ($surface === null) {
                throw new InvalidArgumentException('Unknown discovery search surface: '.$value);
            }
        }

        $count = $processor->replayFailed($surface);
        $this->components->twoColumnDetail('Replayed', (string) $count);

        return self::SUCCESS;
    }
}
