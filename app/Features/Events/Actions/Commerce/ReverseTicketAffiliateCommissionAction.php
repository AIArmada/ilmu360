<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Commerce;

use AIArmada\Events\Features\Commerce\Actions\ReverseTicketAffiliateCommissionAction as ReverseCommission;
use AIArmada\Events\Features\Commerce\Api\TicketCommissionReversalResult;
use App\Features\Events\Api\TicketAffiliateReversals;
use App\Features\ShareTracking\Api\EffectReceipts;

final readonly class ReverseTicketAffiliateCommissionAction implements TicketAffiliateReversals
{
    public function __construct(
        private ReverseCommission $reversal,
        private EffectReceipts $effectReceipts,
    ) {}

    public function reverse(string $registrationId, string $reason): ?string
    {
        $result = $this->reversal->reverse($registrationId, $reason);

        if ($result->deferredConversionId !== null && $result->orderId !== null) {
            $this->effectReceipts->ensureTicketReversal(
                effectKey: 'ticket-affiliate-reversal:'.hash('sha256', $result->deferredConversionId),
                registrationId: $registrationId,
                conversionId: $result->deferredConversionId,
                orderId: $result->orderId,
                reason: $reason,
            );
        }

        return $result->reversalId;
    }

    public function reverseDeferred(string $registrationId, string $conversionId, string $orderId, string $reason): TicketCommissionReversalResult
    {
        return $this->reversal->reverseDeferred($registrationId, $conversionId, $orderId, $reason);
    }
}
