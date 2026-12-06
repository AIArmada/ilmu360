<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\EffectReceipts;

use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkAdministration;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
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

        $registration = is_string($registrationId) && Str::isUuid($registrationId)
            ? EventRegistration::query()->whereKey($registrationId)->first()
            : null;

        if (! $registration instanceof EventRegistration || ! is_string($reason) || $reason === ''
            || $receipt->sourceType !== 'event_registration' || $receipt->sourceId !== $registrationId
            || ! is_string($orderId) || $orderId === '' || $registration->external_order_id !== $orderId) {
            $this->effectReceipts->markFailed($receipt->id, $workerId, $leaseToken);

            return true;
        }

        $conversion = is_string($conversionId) && Str::isUuid($conversionId)
            ? AffiliateConversion::query()->withoutOwnerScope()
                ->whereKey($conversionId)
                ->where('external_reference', sprintf('ticket:%s:registration:%s', $orderId, $registrationId))
                ->where('conversion_type', 'purchase')
                ->where('metadata->order_id', $orderId)
                ->where('metadata->registration_id', $registrationId)
                ->lockForUpdate()
                ->first()
            : null;

        if ($conversion instanceof AffiliateConversion) {
            $tuple = OwnerTupleParser::fromRow($conversion, OwnerTupleColumns::forModelClass(AffiliateConversion::class), allowMalformed: true);

            if (! $tuple->isUnresolved()) {
                return OwnerContext::withOwner($tuple->toOwnerModel(), function () use ($receipt, $workerId, $leaseToken, $registration, $reason, $conversion): bool {
                    $this->reverseTicketAffiliateCommission->reverse((string) $registration->getKey(), $reason);
                    $conversion->refresh();

                    if ($conversion->status->equals(ReversedConversion::class)) {
                        $this->effectReceipts->markSucceeded($receipt->id, $workerId, $leaseToken);

                        return true;
                    }

                    if ($this->reverseTicketAffiliateCommission->hasOpenPayoutReservation((string) $conversion->getKey())) {
                        $this->effectReceipts->releaseToPending($receipt->id, $workerId, $leaseToken);

                        return true;
                    }

                    $this->effectReceipts->markFailed($receipt->id, $workerId, $leaseToken);

                    return true;
                });
            }
        }

        $this->effectReceipts->markFailed($receipt->id, $workerId, $leaseToken);

        return true;
    }
}
