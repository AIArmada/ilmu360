<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\Effects;

use AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs\EvaluateRewardEntitlementJob;
use App\Features\ShareTracking\Models\ShareSourceAttributionReceipt;

final readonly class ScheduleShareReceiptEffectsAction
{
    public function created(ShareSourceAttributionReceipt $receipt): void
    {
        EvaluateRewardEntitlementJob::dispatch((string) $receipt->getAttribute('business_key'))->afterCommit();

    }
}
