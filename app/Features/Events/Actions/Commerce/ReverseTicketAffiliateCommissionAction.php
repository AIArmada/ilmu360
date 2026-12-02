<?php

namespace App\Features\Events\Actions\Commerce;

use AIArmada\Affiliates\Features\Conversions\Actions\ReverseAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\States\CancelledPayout;
use AIArmada\Affiliates\Features\Payouts\States\CompletedPayout;
use AIArmada\Affiliates\Features\Payouts\States\FailedPayout;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\Events\Features\Registrations\Models\EventRegistration as PackageEventRegistration;
use App\Features\Events\Api\TicketAffiliateReversals;
use App\Features\ShareTracking\Api\EffectReceipts;

final readonly class ReverseTicketAffiliateCommissionAction implements TicketAffiliateReversals
{
    public function __construct(
        private ReverseAffiliateConversion $reverseAffiliateConversion,
        private EffectReceipts $effectReceipts,
    ) {}

    public function reverse(string $registrationId, string $reason): ?string
    {
        $registration = PackageEventRegistration::query()->whereKey($registrationId)->first();

        if (! $registration instanceof PackageEventRegistration) {
            return null;
        }

        $reversal = $this->handle($registration, $reason);

        return $reversal instanceof AffiliateConversion ? (string) $reversal->getKey() : null;
    }

    public function hasOpenPayoutReservation(string $conversionId): bool
    {
        $conversion = AffiliateConversion::query()
            ->withoutOwnerScope()
            ->whereKey($conversionId)
            ->first();

        return $conversion instanceof AffiliateConversion && $this->isPayoutReservationOpen($conversion);
    }

    private function handle(PackageEventRegistration $registration, string $reason): ?AffiliateConversion
    {
        $orderId = $registration->external_order_id;

        if (! is_string($orderId) || $orderId === '') {
            return null;
        }

        $externalReference = sprintf('ticket:%s:registration:%s', $orderId, $registration->getKey());

        // Registration UUIDs are globally unique. This exact-key read is
        // followed by order/registration snapshot checks and owner-scoped
        // reversal; it does not expose a tenant-wide conversion query.
        $conversion = AffiliateConversion::query()
            ->withoutOwnerScope()
            ->where('external_reference', $externalReference)
            ->where('conversion_type', 'purchase')
            ->first();

        if (! $conversion instanceof AffiliateConversion
            || (string) data_get($conversion->metadata ?? [], 'order_id', '') !== $orderId
            || (string) data_get($conversion->metadata ?? [], 'registration_id', '') !== (string) $registration->getKey()) {
            return null;
        }

        if ($this->isPayoutReservationOpen($conversion)) {
            $this->deferReversal($conversion, $registration, $reason);

            return null;
        }

        $config = OwnerScopeConfigFactory::forModelClass(AffiliateConversion::class);
        $ownerType = $conversion->getAttribute($config->ownerTypeColumn);
        $ownerId = $conversion->getAttribute($config->ownerIdColumn);

        if ($ownerType === null && $ownerId === null) {
            return OwnerContext::withOwner(null, fn (): AffiliateConversion => $this->reverseAffiliateConversion->handle($conversion, $reason));
        }

        if (! is_string($ownerType) || ! is_string($ownerId)) {
            return null;
        }

        $owner = OwnerTupleParser::fromTypeAndId($ownerType, $ownerId)->toOwnerModel();

        /** @var AffiliateConversion $reversal */
        $reversal = OwnerContext::withOwner(
            $owner,
            fn (): AffiliateConversion => $this->reverseAffiliateConversion->handle($conversion, $reason),
        );

        return $reversal;
    }

    private function isPayoutReservationOpen(AffiliateConversion $conversion): bool
    {
        if (! is_string($conversion->affiliate_payout_id) || $conversion->affiliate_payout_id === '') {
            return false;
        }

        $payout = AffiliatePayout::query()
            ->withoutOwnerScope()
            ->whereKey($conversion->affiliate_payout_id)
            ->first();

        if (! $payout instanceof AffiliatePayout) {
            return false;
        }

        return ! $payout->status->equals(CompletedPayout::class)
            && ! $payout->status->equals(FailedPayout::class)
            && ! $payout->status->equals(CancelledPayout::class);
    }

    private function deferReversal(
        AffiliateConversion $conversion,
        PackageEventRegistration $registration,
        string $reason,
    ): void {
        $conversionId = (string) $conversion->getKey();

        $this->effectReceipts->ensureTicketReversal(
            effectKey: 'ticket-affiliate-reversal:'.hash('sha256', $conversionId),
            registrationId: (string) $registration->getKey(),
            conversionId: $conversionId,
            orderId: (string) $registration->external_order_id,
            reason: $reason,
        );
    }
}
