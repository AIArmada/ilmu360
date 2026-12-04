<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Queries;

use App\Features\ShareTracking\Contracts\ClaimRecipients;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Support\ClaimRecipientSnapshot;
use App\Models\User;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Root adapter over the affiliate share-tracking service for guest claims.
 *
 * The feature passes a scalar claimant id, so this adapter loads the account
 * and keeps the service's owner-context, uniqueness and eligibility rules
 * authoritative.
 */
final readonly class ClaimRecipientLookup implements ClaimRecipients
{
    public function __construct(
        private AffiliatesShareTrackingService $shareTrackingService,
    ) {}

    public function ensureForClaimant(string $claimantId): ClaimRecipientSnapshot
    {
        if (! Str::isUuid($claimantId)) {
            throw new InvalidArgumentException('Claim recipient account does not exist.');
        }

        $claimant = User::query()->whereKey($claimantId)->first();

        if (! $claimant instanceof User) {
            throw new InvalidArgumentException('Claim recipient account does not exist.');
        }

        return new ClaimRecipientSnapshot(
            affiliateId: (string) $this->shareTrackingService->ensureClaimRecipientAffiliate($claimant)->getKey(),
        );
    }
}
