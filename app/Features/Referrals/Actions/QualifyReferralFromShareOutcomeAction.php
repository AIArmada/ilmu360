<?php

declare(strict_types=1);

namespace App\Features\Referrals\Actions;

use AIArmada\Referrals\Actions\FulfillReferralReward;
use AIArmada\Referrals\Actions\QualifyReferral;
use AIArmada\Referrals\Enums\ReferralInviteStatus;
use AIArmada\Referrals\Enums\ReferralRewardStatus;
use AIArmada\Referrals\Models\ReferralInvite;
use AIArmada\Referrals\Models\ReferralProgram;
use AIArmada\Referrals\Models\ReferralReward;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardSourceFact;
use AIArmada\Rewards\Data\RewardVerificationLevel;
use App\Features\ShareTracking\Api\ActivityRewardBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;

/** Qualifies accepted invitees from the authoritative registration/check-in outcome path. */
final readonly class QualifyReferralFromShareOutcomeAction
{
    private const string QUALIFIER_OUTCOME = 'first_accepted_registration_or_staff_verified_checkin';

    public function __construct(
        private RewardSourceFactReader $sourceFactReader,
        private QualifyReferral $qualifyReferral,
        private FulfillReferralReward $fulfillReferralReward,
    ) {}

    public function handle(string $businessKey): void
    {
        $source = $this->readSupportedSource($businessKey);

        if (! $source instanceof RewardSourceFact
            || ! $source->isValid
            || $source->isCancelled
            || ! $source->isClaimedIdentity
            || ! is_string($source->actorId)
            || ! Str::isUuid($source->actorId)
            || ! $this->hasQualificationVerification($source->outcome, $source->verification)) {
            return;
        }

        $invitee = MorphModelResolver::resolve('user')::query()->whereKey($source->actorId)->first();

        if (! $invitee instanceof Model) {
            return;
        }

        $existing = ReferralInvite::query()
            ->where('qualification_business_key', $businessKey)
            ->with('rewards')
            ->first();

        if ($existing instanceof ReferralInvite) {
            if ($existing->status === ReferralInviteStatus::Qualified
                && $existing->accepted_by_type === $invitee->getMorphClass()
                && (string) $existing->accepted_by_id === (string) $invitee->getKey()) {
                $this->fulfillRewards($existing->rewards, $businessKey);
            }

            return;
        }

        $invites = ReferralInvite::query()
            ->where('status', ReferralInviteStatus::Accepted->value)
            ->where('accepted_by_type', $invitee->getMorphClass())
            ->where('accepted_by_id', (string) $invitee->getKey())
            ->whereHas('program', static function ($query): void {
                $query->whereNull('owner_type')
                    ->whereNull('owner_id')
                    ->where('status', 'active');
            })
            ->with('program')
            ->orderBy('created_at')
            ->orderBy('id')
            ->lazy(100);

        foreach ($invites as $invite) {
            /** @var ReferralProgram|null $program */
            $program = $invite->program;

            if ($program === null
                || $program->qualifier_outcome !== self::QUALIFIER_OUTCOME
                || ! $program->isActiveAt($source->occurredAt)) {
                continue;
            }

            try {
                $qualification = $this->qualifyReferral->handle(
                    $invite,
                    $businessKey,
                    $source->occurredAt,
                );
            } catch (LogicException $exception) {
                Log::warning('Referral qualification was isolated from the committed share outcome.', [
                    'invite_id' => (string) $invite->getKey(),
                    'business_key' => $businessKey,
                    'exception' => $exception,
                ]);

                continue;
            }

            if ($qualification->invite->qualification_business_key === $businessKey) {
                $this->fulfillRewards($qualification->rewards, $businessKey);

                return;
            }
        }
    }

    /** @param iterable<ReferralReward> $rewards */
    private function fulfillRewards(iterable $rewards, string $businessKey): void
    {
        $failure = null;

        foreach ($rewards as $reward) {
            if (! in_array($reward->status, [ReferralRewardStatus::Pending, ReferralRewardStatus::Failed], true)) {
                continue;
            }

            try {
                $source = $this->sourceFactReader->read('referrals:qualified:'.$reward->invite_id.':'.$reward->side->value);

                if (! $source instanceof RewardSourceFact || ! $source->isValid || $source->isCancelled) {
                    continue;
                }

                $fulfilled = $this->fulfillReferralReward->handle($reward);

                if ($fulfilled->status !== ReferralRewardStatus::Fulfilled) {
                    throw new RuntimeException('Referral reward fulfilment did not complete.');
                }
            } catch (Throwable $exception) {
                $failure ??= $exception;
                Log::warning('Referral reward fulfilment failed after qualification.', [
                    'reward_id' => (string) $reward->getKey(),
                    'business_key' => $businessKey,
                    'exception' => $exception,
                ]);
            }
        }

        if ($failure instanceof Throwable) {
            throw $failure;
        }
    }

    private function readSupportedSource(string $businessKey): ?RewardSourceFact
    {
        foreach ([ShareOutcomeType::EventRegistration, ShareOutcomeType::EventCheckin] as $outcome) {
            try {
                $parsed = ShareOutcomeBusinessKey::parse($businessKey, $outcome);
            } catch (\InvalidArgumentException) {
                continue;
            }

            $activityKey = ActivityRewardBusinessKey::for($outcome, $parsed['source_transition_id']);

            return $this->sourceFactReader->read($activityKey);
        }

        return null;
    }

    private function hasQualificationVerification(string $outcome, RewardVerificationLevel $verification): bool
    {
        return match ($outcome) {
            ShareOutcomeType::EventRegistration->value => $verification === RewardVerificationLevel::Accepted,
            ShareOutcomeType::EventCheckin->value => $verification === RewardVerificationLevel::StaffVerified,
            default => false,
        };
    }
}
