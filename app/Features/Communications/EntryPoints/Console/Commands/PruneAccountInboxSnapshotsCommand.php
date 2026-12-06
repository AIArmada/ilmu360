<?php

declare(strict_types=1);

namespace App\Features\Communications\EntryPoints\Console\Commands;

use App\Features\Communications\Persistence\AccountInboxSnapshotStore;
use Illuminate\Console\Command;

final class PruneAccountInboxSnapshotsCommand extends Command
{
    protected $signature = 'communications:prune-account-inbox-snapshots';

    protected $description = 'Remove unreferenced account inbox snapshots after the retention grace period';

    public function handle(AccountInboxSnapshotStore $snapshots): int
    {
        $this->info(sprintf('Pruned %d account inbox snapshots.', $snapshots->pruneOrphans()));

        return self::SUCCESS;
    }
}
