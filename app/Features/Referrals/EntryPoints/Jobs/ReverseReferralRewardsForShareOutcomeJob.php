<?php

declare(strict_types=1);

namespace App\Features\Referrals\EntryPoints\Jobs;

use AIArmada\CommerceSupport\Contracts\OwnerScopedJob;
use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Traits\OwnerContextJob;
use App\Features\Referrals\Api\ReferralOutcomeWorkflow;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class ReverseReferralRewardsForShareOutcomeJob implements OwnerScopedJob, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use OwnerContextJob;
    use Queueable;

    public function __construct(
        public readonly string $businessKey,
        public readonly string $reason,
    ) {}

    public function ownerContext(): OwnerJobContext
    {
        return OwnerJobContext::explicitGlobal();
    }

    protected function performJob(): void
    {
        app(ReferralOutcomeWorkflow::class)->reverseRewards($this->businessKey, $this->reason);
    }
}
