<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\CommittedSignals;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use App\Features\ShareTracking\EntryPoints\Jobs\ProduceCommittedShareSignalJob;
use App\Features\ShareTracking\Services\CommittedShareSignalProducer;
use InvalidArgumentException;

final readonly class EnqueueCommittedShareTouchpointSignalAction
{
    public function handle(AffiliateTouchpoint $touchpoint): void
    {
        if ((string) $touchpoint->getAttribute('touchpoint_type') !== CommittedShareSignalProducer::TOUCHPOINT_TYPE) {
            return;
        }

        $config = OwnerScopeConfigFactory::forModelClass(AffiliateTouchpoint::class);
        $ownerType = $touchpoint->getAttribute($config->ownerTypeColumn);
        $ownerId = $touchpoint->getAttribute($config->ownerIdColumn);

        $context = match (true) {
            $ownerType === null && $ownerId === null => OwnerJobContext::explicitGlobal(),
            is_string($ownerType) && (is_string($ownerId) || is_int($ownerId)) => new OwnerJobContext($ownerType, $ownerId),
            default => throw new InvalidArgumentException('Invalid committed-share owner identity.'),
        };

        ProduceCommittedShareSignalJob::dispatch((string) $touchpoint->getKey(), $context)->afterCommit();
    }
}
