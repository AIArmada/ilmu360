<?php

declare(strict_types=1);

namespace App\Features\Discovery\EntryPoints\Console;

use App\Features\Discovery\Actions\ProcessDiscoveryProjectionOutboxAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Process queued discovery projection rebuilds from the outbox')]
#[Signature('discovery:process-projection-outbox {--limit=100 : Maximum entries to process}')]
final class ProcessDiscoveryProjectionOutboxCommand extends Command
{
    public function handle(ProcessDiscoveryProjectionOutboxAction $processor): int
    {
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $processed = $processor->handle($limit);

        $this->components->twoColumnDetail('Projection outbox entries processed', (string) $processed);

        return self::SUCCESS;
    }
}
