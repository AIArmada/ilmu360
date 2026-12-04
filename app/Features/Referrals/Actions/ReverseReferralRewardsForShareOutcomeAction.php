<?php

declare(strict_types=1);

namespace App\Features\Referrals\Actions;

use AIArmada\Referrals\Actions\ReverseReferralReward;
use AIArmada\Referrals\Enums\ReferralRewardStatus;
use AIArmada\Referrals\Models\ReferralInvite;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardSourceFact;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Reverses both referral rails after their qualifying share source is invalidated. */
final readonly class ReverseReferralRewardsForShareOutcomeAction
{
    public function __construct(
        private ReverseReferralReward $reverseReferralReward,
        private RewardSourceFactReader $sourceFactReader,
    ) {}

    public function handle(string $businessKey, string $reason): void
    {
        if (! $this->isSupportedBusinessKey($businessKey)) {
            return;
        }

        $invite = ReferralInvite::query()
            ->where('qualification_business_key', $businessKey)
            ->with('rewards')
            ->first();

        if (! $invite instanceof ReferralInvite) {
            return;
        }

        $failure = null;

        foreach ($invite->rewards as $reward) {
            if ($reward->status !== ReferralRewardStatus::Fulfilled) {
                continue;
            }

            try {
                $source = $this->sourceFactReader->read('referrals:qualified:'.$invite->getKey().':'.$reward->side->value);

                if ($source instanceof RewardSourceFact && $source->isValid && ! $source->isCancelled) {
                    continue;
                }

                $this->reverseReferralReward->handle($reward, $reason);
            } catch (Throwable $exception) {
                $failure ??= $exception;
                Log::warning('Referral reward reversal failed after a source correction.', [
                    'invite_id' => (string) $invite->getKey(),
                    'reward_id' => (string) $reward->getKey(),
                    'business_key' => $businessKey,
                    'reason' => $reason,
                    'exception' => $exception,
                ]);
            }
        }

        if ($failure instanceof Throwable) {
            throw $failure;
        }
    }

    private function isSupportedBusinessKey(string $businessKey): bool
    {
        foreach ([ShareOutcomeType::EventRegistration, ShareOutcomeType::EventCheckin] as $outcome) {
            try {
                ShareOutcomeBusinessKey::parse($businessKey, $outcome);

                return true;
            } catch (\InvalidArgumentException) {
                continue;
            }
        }

        return false;
    }
}
