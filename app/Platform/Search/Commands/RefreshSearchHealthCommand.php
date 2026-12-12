<?php

declare(strict_types=1);

namespace App\Platform\Search\Commands;

use App\Platform\Search\CachedSearchHealthCheck;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Refresh the search engine health observation outside HTTP requests')]
#[Signature('discovery:refresh-search-health')]
final class RefreshSearchHealthCommand extends Command
{
    public function handle(CachedSearchHealthCheck $health): int
    {
        $available = $health->refresh();
        $this->components->twoColumnDetail('Typesense health', $available ? 'healthy' : 'unavailable');

        return self::SUCCESS;
    }
}
