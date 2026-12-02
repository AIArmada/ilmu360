<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\EntryPoints\Jobs;

use AIArmada\CommerceSupport\Contracts\OwnerScopedJob;
use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Traits\OwnerContextJob;
use App\Features\ShareTracking\Services\CommittedShareSignalProducer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Produces the ONE trusted committed-share signal for a committed
 * outbound share. Dispatched after commit by the touchpoint observer,
 * so a Signals outage retries this job and can never roll back the
 * already-committed share. Unique-until-processing per touchpoint
 * collapses duplicate dispatches; the semantic idempotency key makes
 * every retry apply once.
 */
#[Tries(5)]
final class ProduceCommittedShareSignalJob implements OwnerScopedJob, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use OwnerContextJob;
    use Queueable;

    public function __construct(
        public readonly string $touchpointId,
        public readonly OwnerJobContext $context,
    ) {}

    public function uniqueId(): string
    {
        return 'committed-share-signal:'.$this->touchpointId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 300, 600];
    }

    public function ownerContext(): OwnerJobContext
    {
        return $this->context;
    }

    protected function performJob(): void
    {
        app(CommittedShareSignalProducer::class)->produce($this->touchpointId);
    }
}
