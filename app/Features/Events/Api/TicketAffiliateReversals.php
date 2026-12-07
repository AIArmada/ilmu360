<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

use AIArmada\Events\Features\Commerce\Api\TicketCommissionReversalResult;

/** Reverses one frozen ticket commission, retaining payout-reservation deferrals. */
interface TicketAffiliateReversals
{
    /** Return the reversed conversion ID; null for missing, guarded, or deferred. */
    public function reverse(string $registrationId, string $reason): ?string;

    public function reverseDeferred(string $registrationId, string $conversionId, string $orderId, string $reason): TicketCommissionReversalResult;
}
