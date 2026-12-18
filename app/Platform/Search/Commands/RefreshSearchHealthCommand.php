<?php

declare(strict_types=1);

namespace App\Platform\Search\Commands;

use App\Platform\Search\CachedSearchHealthCheck;
use App\Platform\Search\Typesense\DiscoverySearchReadiness;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Refresh the search engine health observation outside HTTP requests')]
#[Signature('discovery:refresh-search-health')]
final class RefreshSearchHealthCommand extends Command
{
    public function handle(CachedSearchHealthCheck $health, DiscoverySearchReadiness $readiness): int
    {
        $available = $health->refresh();
        $this->components->twoColumnDetail('Typesense health', $available ? 'healthy' : 'unavailable');

        if (! config('discovery.typesense.outbox_enabled') || blank(config('scout.typesense.client-settings.nodes.0.host'))) {
            return self::SUCCESS;
        }

        foreach ($readiness->refreshAll() as $surface => $ready) {
            $this->components->twoColumnDetail('Typesense '.$surface, $ready ? 'ready' : 'not ready');
        }

        return self::SUCCESS;
    }
}
