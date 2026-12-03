<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\EntryPoints\Console\Commands;

use App\Features\ShareTracking\Api\CommittedShareSignals;
use App\Features\ShareTracking\Services\CommittedShareSignalProducer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Project committed-share Signals into the cohort projection (durable cursor, crash-safe).')]
#[Signature('signals:drain-committed-shares {--batch=25 : Maximum signal events to project}')]
final class DrainCommittedShareSignalsCommand extends Command
{
    public function handle(CommittedShareSignals $signals, CommittedShareSignalProducer $producer): int
    {
        $batch = max(1, (int) $this->option('batch'));
        $recovered = $producer->recoverMissing($batch);
        $drained = $signals->drain($batch);

        $this->info("Signals recovered: {$recovered['recovered']}; failed {$recovered['failed']}.");

        $this->info("Signals processed: {$drained['processed']}; projected {$drained['projected']}; failed {$drained['failed']}.");

        return $recovered['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
