<?php

declare(strict_types=1);

namespace App\Features\Rewards\Queries;

use AIArmada\Referrals\Enums\ReferralInviteStatus;
use AIArmada\Referrals\Enums\ReferralRewardSide;
use AIArmada\Referrals\Enums\ReferralRewardStatus;
use AIArmada\Referrals\Models\ReferralInvite;
use AIArmada\Referrals\Models\ReferralProgram;
use AIArmada\Referrals\Models\ReferralReward;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardSourceCorrectionStatus;
use AIArmada\Rewards\Data\RewardSourceFact;
use AIArmada\Rewards\Data\RewardSourceFraudStatus;
use AIArmada\Rewards\Data\RewardVerificationLevel;
use App\Features\ShareTracking\Api\ActivityRewardBusinessKey;
use App\Features\ShareTracking\Api\OutcomeCorrections;
use App\Features\ShareTracking\Api\OutcomeCorrectionSnapshot;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** Reads referral fulfilment facts from the package lifecycle and its source transition. */
final readonly class ReferralRewardSourceFactReader implements RewardSourceFactReader
{
    public function __construct(private ActivityRewardSourceFactReader $activityReader) {}

    /**
     * @param  list<string>  $sourceBusinessKeys
     * @return array<string, RewardSourceFact|null>
     */
    public function readMany(array $sourceBusinessKeys): array
    {
        $facts = [];

        foreach (array_unique($sourceBusinessKeys) as $sourceBusinessKey) {
            $facts[$sourceBusinessKey] = $this->read($sourceBusinessKey);
        }

        return $facts;
    }

    public function read(string $sourceBusinessKey): ?RewardSourceFact
    {
        $parsed = $this->parse($sourceBusinessKey);

        if ($parsed === null) {
            return null;
        }

        [$inviteId, $side] = $parsed;
        $reward = ReferralReward::query()
            ->where('invite_id', $inviteId)
            ->where('side', $side->value)
            ->first();

        if (! $reward instanceof ReferralReward) {
            return null;
        }

        /** @var ReferralInvite|null $invite */
        $invite = $reward->invite;
        /** @var ReferralProgram|null $program */
        $program = $invite?->program;
        $acceptedBy = $invite?->acceptedBy;
        $occurredAt = $invite?->qualified_at;
        $qualificationKey = $invite?->qualification_business_key;

        if (! $invite instanceof ReferralInvite
            || $program === null
            || ! $acceptedBy instanceof User
            || ! is_string($qualificationKey)
            || $qualificationKey === ''
            || ! $occurredAt instanceof CarbonImmutable) {
            return null;
        }

        $source = $this->readQualifyingSource($qualificationKey);
        $correction = app(OutcomeCorrections::class)->findByBusinessKey($qualificationKey);
        $beneficiaryId = $side === ReferralRewardSide::Referrer
            ? $this->userId($invite->referrer_type, $invite->referrer_id)
            : $this->userId($invite->accepted_by_type, $invite->accepted_by_id);
        $expectedBeneficiaryId = $side === ReferralRewardSide::Referrer
            ? $beneficiaryId
            : (string) $acceptedBy->getKey();
        $acceptedByMatchesSource = $source instanceof RewardSourceFact
            && $source->actorId === (string) $acceptedBy->getKey()
            && $source->isClaimedIdentity;
        $sourceTimeMatchesQualification = $source instanceof RewardSourceFact
            && $source->occurredAt->equalTo($occurredAt);
        $sourceMeetsQualification = $source instanceof RewardSourceFact
            && $source->isValid
            && ! $source->isCancelled
            && $source->isClaimedIdentity
            && match ($source->outcome) {
                ShareOutcomeType::EventRegistration->value => $source->verification === RewardVerificationLevel::Accepted,
                ShareOutcomeType::EventCheckin->value => $source->verification === RewardVerificationLevel::StaffVerified,
                default => false,
            };
        $sourceIsCancelled = ! $source instanceof RewardSourceFact || $source->isCancelled;
        $sourceVerification = $source->verification ?? RewardVerificationLevel::Unverified;
        $sourceIsAmbiguousDevice = $source instanceof RewardSourceFact && $source->isAmbiguousDevice;
        $sourceIsBot = $source instanceof RewardSourceFact && $source->isBot;
        $sourceFraudStatus = $source->fraudStatus ?? RewardSourceFraudStatus::Clear;
        $sourceCorrectionStatus = $source->correctionStatus ?? RewardSourceCorrectionStatus::Current;
        $sourceCorrectionId = $source?->correctionId;
        $inviteStatusValid = in_array($invite->status, [ReferralInviteStatus::Qualified, ReferralInviteStatus::Rewarded], true);
        $rewardStatusValid = $reward->status !== ReferralRewardStatus::Reversed;
        $isValid = $inviteStatusValid
            && $rewardStatusValid
            && $beneficiaryId !== null
            && $expectedBeneficiaryId !== null
            && (string) $reward->beneficiary_id === $expectedBeneficiaryId
            && $acceptedByMatchesSource
            && $sourceTimeMatchesQualification
            && $sourceMeetsQualification
            && $correction === null;
        $isCancelled = ! $isValid || $sourceIsCancelled;
        $correctionStatus = $correction instanceof OutcomeCorrectionSnapshot || ! $isValid
            ? RewardSourceCorrectionStatus::Withdrawn
            : $sourceCorrectionStatus;
        $referrerId = $this->userId($invite->referrer_type, $invite->referrer_id);

        return new RewardSourceFact(
            sourceBusinessKey: $sourceBusinessKey,
            outcome: 'referral_qualified',
            category: is_string($program->slug) ? $program->slug : null,
            occurredAt: $occurredAt->setTimezone('UTC'),
            verification: $sourceVerification,
            isFirstTime: true,
            actorId: (string) $acceptedBy->getKey(),
            sharerId: $referrerId,
            actorRole: RewardBeneficiaryRole::Participant,
            isClaimedIdentity: $acceptedByMatchesSource,
            isAttributed: $inviteStatusValid && $referrerId !== null,
            isAmbiguousDevice: $sourceIsAmbiguousDevice,
            isBot: $sourceIsBot,
            isCancelled: $isCancelled,
            isValid: $isValid,
            fraudStatus: $sourceFraudStatus,
            correctionStatus: $correctionStatus,
            correctionId: $correction instanceof OutcomeCorrectionSnapshot ? $correction->id : $sourceCorrectionId,
        );
    }

    /**
     * @return array{string, ReferralRewardSide}|null
     */
    private function parse(string $businessKey): ?array
    {
        if (mb_strlen($businessKey) > 191 || str_contains($businessKey, "\0")) {
            return null;
        }

        if (preg_match('/^referrals:qualified:([0-9a-fA-F-]{36}):(referrer|referee)$/D', $businessKey, $matches) !== 1
            || ! Str::isUuid($matches[1])) {
            return null;
        }

        $side = ReferralRewardSide::tryFrom($matches[2]);

        return [$matches[1], $side];
    }

    private function readQualifyingSource(string $businessKey): ?RewardSourceFact
    {
        foreach ([ShareOutcomeType::EventRegistration, ShareOutcomeType::EventCheckin] as $outcome) {
            try {
                $parsed = ShareOutcomeBusinessKey::parse($businessKey, $outcome);
            } catch (\InvalidArgumentException) {
                continue;
            }

            $activityKey = ActivityRewardBusinessKey::for($outcome, $parsed['source_transition_id']);

            return $this->activityReader->read($activityKey);
        }

        return null;
    }

    private function userId(?string $type, ?string $id): ?string
    {
        if ($type === null || $id === null || $id === '') {
            return null;
        }

        $user = (new User)->getMorphClass();

        return $type === $user ? $id : null;
    }
}
