<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\EffectReceipts;

use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkAdministration;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use App\Features\Events\Api\TicketAffiliateReversals;
use App\Features\ShareTracking\Api\EffectReceipts;
use App\Features\ShareTracking\Api\EffectReceiptSnapshot;
use App\Features\ShareTracking\Api\OutcomeCorrections;
use App\Features\ShareTracking\Api\PendingShareEffects;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class DispatchShareEffectReceiptsAction implements PendingShareEffects
{
    /**
     * Effect types this dispatcher owns: downstream outcome projection
     * effects (conversion/link payloads). Every other effect type
     * belongs to its own named consumer and is never selected here —
     * the generic dispatcher cannot steal foreign receipts.
     *
     * @var list<string>
     */
    public const array OWNED_EFFECT_TYPES = ['projection', 'ticket_affiliate_reversal'];

    public function __construct(
        private TicketAffiliateReversals $reverseTicketAffiliateCommission,
        private EffectReceipts $effectReceipts,
        private OutcomeCorrections $outcomeCorrections,
        private TrackingLinkAdministration $trackingLinks,
    ) {}

    public function dispatch(int $limit = 50, ?string $workerId = null): int
    {
        $limit = max(1, min($limit, 200));
        $workerId ??= 'dispatch-'.gethostname().'-'.getmypid();
        $processed = 0;

        $receipts = $this->effectReceipts->claimableBatch(
            ownedEffectTypes: self::OWNED_EFFECT_TYPES,
            limit: $limit,
        );

        foreach ($receipts as $receipt) {
            if ($this->processReceipt($receipt->id, $workerId)) {
                $processed++;
            }
        }

        return $processed;
    }

    private function processReceipt(string $receiptId, string $workerId): bool
    {
        $leaseToken = (string) Str::uuid();

        $claimed = $this->effectReceipts->claim(
            receiptId: $receiptId,
            ownedEffectTypes: self::OWNED_EFFECT_TYPES,
            workerId: $workerId,
            leaseToken: $leaseToken,
        );

        if (! $claimed instanceof EffectReceiptSnapshot) {
            return false;
        }

        return DB::transaction(function () use ($receiptId, $workerId, $leaseToken): bool {
            $locked = $this->effectReceipts->lockLease(
                receiptId: $receiptId,
                workerId: $workerId,
                leaseToken: $leaseToken,
            );

            if (! $locked instanceof EffectReceiptSnapshot) {
                return false;
            }

            if ($locked->effectType === 'ticket_affiliate_reversal') {
                return $this->processDeferredTicketReversal($locked, $workerId, $leaseToken);
            }

            $conversionId = $locked->payload['conversion_id'] ?? null;
            $linkId = $locked->payload['link_id'] ?? null;

            $conversion = is_string($conversionId) && $conversionId !== ''
                ? AffiliateConversion::query()->whereKey($conversionId)->lockForUpdate()->first()
                : null;

            if (! $conversion instanceof AffiliateConversion) {
                $this->effectReceipts->markFailed($receiptId, $workerId, $leaseToken);

                return true;
            }

            $status = $conversion->status;
            $value = $status instanceof ConversionStatus
                ? $status->getValue()
                : (string) $status;

            $correctionExists = $this->outcomeCorrections->hasForBusinessKeyUnderLock($locked->sourceId);

            if (in_array($value, ['rejected', 'reversed'], true) || $correctionExists) {
                $this->effectReceipts->markCancelled($receiptId, $workerId, $leaseToken);

                return true;
            }

            if (! is_string($linkId) || $linkId === '') {
                $this->effectReceipts->markCancelled($receiptId, $workerId, $leaseToken);

                return true;
            }

            $link = AffiliateLink::query()->whereKey($linkId)->lockForUpdate()->first();

            if (! $link instanceof AffiliateLink) {
                $this->effectReceipts->markCancelled($receiptId, $workerId, $leaseToken);

                return true;
            }

            $this->trackingLinks->recordConversion($linkId);

            $this->effectReceipts->markSucceeded($receiptId, $workerId, $leaseToken);

            return true;
        });
    }

    private function processDeferredTicketReversal(
        EffectReceiptSnapshot $receipt,
        string $workerId,
        string $leaseToken,
    ): bool {
        $registrationId = $receipt->payload['registration_id'] ?? null;
        $conversionId = $receipt->payload['conversion_id'] ?? null;
        $reason = $receipt->payload['reason'] ?? null;
        $orderId = $receipt->payload['order_id'] ?? null;

        if (! is_string($registrationId) || ! Str::isUuid($registrationId)
            || ! is_string($conversionId) || ! Str::isUuid($conversionId)
            || ! is_string($orderId) || ! Str::isUuid($orderId)
            || ! is_string($reason) || mb_trim($reason) === ''
            || $receipt->sourceType !== 'event_registration' || $receipt->sourceId !== $registrationId
            || $receipt->effectKey !== 'ticket-affiliate-reversal:'.hash('sha256', $conversionId)) {
            $this->effectReceipts->markFailed($receipt->id, $workerId, $leaseToken);

            return true;
        }

        $result = $this->reverseTicketAffiliateCommission->reverseDeferred($registrationId, $conversionId, $orderId, $reason);

        if ($result->reversalId !== null) {
            $this->effectReceipts->markSucceeded($receipt->id, $workerId, $leaseToken);
        } elseif ($result->deferredConversionId === $conversionId && $result->orderId === $orderId) {
            $this->effectReceipts->releaseToPending($receipt->id, $workerId, $leaseToken);
        } else {
            $this->effectReceipts->markFailed($receipt->id, $workerId, $leaseToken);
        }

        return true;
    }
}
