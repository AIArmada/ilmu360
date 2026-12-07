<?php

declare(strict_types=1);

namespace App\Features\Rewards\EntryPoints\Listeners;

use AIArmada\Affiliates\Events\AffiliateConversionFraudConfirmed;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs\RecheckRewardAwardsJob;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Features\ShareTracking\Api\SourceAttributionReceiptSnapshot;
use App\Features\ShareTracking\Api\SourceReceiptReader;
use InvalidArgumentException;

final readonly class QueueConfirmedShareFraudRecheck
{
    public function __construct(private SourceReceiptReader $receipts) {}

    public function handle(AffiliateConversionFraudConfirmed $event): void
    {
        $key = $event->externalReference;

        if ($key === null || $event->signal->conversionId === null || $event->signal->affiliateId !== $event->affiliate->id
            || $event->attributionId === null || ! hash_equals($event->businessKeyDigest, hash('sha256', $key))) {
            return;
        }

        $parts = explode(':', $key, 3);
        $type = ShareOutcomeType::tryFrom($parts[1] ?? '');

        if ($type === null) {
            return;
        }

        try {
            $parsed = ShareOutcomeBusinessKey::parse($key, $type);
        } catch (InvalidArgumentException) {
            return;
        }

        $receipt = $this->receipts->findByBusinessKey($key);

        if (! $receipt instanceof SourceAttributionReceiptSnapshot || $receipt->businessKey !== $key || $receipt->attributionId !== $event->attributionId
            || $receipt->outcomeType !== $type->value || $receipt->sourceTransitionId !== $parsed['source_transition_id']) {
            return;
        }

        OwnerContext::withOwner(null, static function () use ($key): void {
            RecheckRewardAwardsJob::dispatch($key, systemEnumeration: true)->afterCommit();
        });
    }
}
