<?php

declare(strict_types=1);

namespace App\Features\Communications\EntryPoints\Console\Commands;

use App\Features\Communications\Persistence\AccountInboxSnapshotStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Remove unreferenced account inbox snapshots after the retention grace period')]
#[Signature('communications:prune-account-inbox-snapshots')]
final class PruneAccountInboxSnapshotsCommand extends Command
{
    public function handle(AccountInboxSnapshotStore $snapshots): int
    {
        $this->info(sprintf('Pruned %d account inbox snapshots.', $snapshots->pruneOrphans()));

        return self::SUCCESS;
    }
}
