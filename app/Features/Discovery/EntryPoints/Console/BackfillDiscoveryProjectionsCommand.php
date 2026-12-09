<?php

declare(strict_types=1);

namespace App\Features\Discovery\EntryPoints\Console;

use App\Features\Discovery\Actions\SyncDiscoveryProjectionsAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Rebuild every discovery projection row from current source data in chunks')]
#[Signature('discovery:backfill-projections {--chunk=500 : Events per chunk}')]
final class BackfillDiscoveryProjectionsCommand extends Command
{
    public function handle(SyncDiscoveryProjectionsAction $sync): int
    {
        $chunk = max(1, min(5000, (int) $this->option('chunk')));
        $processed = 0;
        $afterId = null;

        do {
            $result = $sync->backfillChunk($chunk, $afterId);
            $processed += $result['processed'];
            $afterId = $result['last_id'];
        } while ($result['processed'] === $chunk);

        $this->components->twoColumnDetail('Projection backfill processed', (string) $processed);

        return self::SUCCESS;
    }
}
