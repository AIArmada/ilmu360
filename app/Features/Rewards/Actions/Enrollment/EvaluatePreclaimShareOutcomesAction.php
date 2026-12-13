<?php

declare(strict_types=1);

namespace App\Features\Rewards\Actions\Enrollment;

use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardSourceFact;
use AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs\EvaluateRewardEntitlementJob;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use AIArmada\Rewards\Features\Programs\Models\RewardProgramVersion;
use App\Features\ShareTracking\Api\ActivityRewardBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Features\ShareTracking\Api\SourceReceiptReader;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class EvaluatePreclaimShareOutcomesAction
{
    public function __construct(
        private RewardSourceFactReader $sourceFactReader,
        private SourceReceiptReader $receiptReader,
    ) {}

    public function preclaim(
        string $programId,
        string $memberId,
        string $recipientType,
        string $versionId,
    ): void {
        if (! Str::isUuid($programId)) {
            throw (new ModelNotFoundException)->setModel(RewardProgram::class, [$programId]);
        }

        if (! Str::isUuid($versionId)) {
            throw (new ModelNotFoundException)->setModel(RewardProgramVersion::class, [$versionId]);
        }

        if (! Str::isUuid($memberId)) {
            throw new InvalidArgumentException('Invalid reward member identifier.');
        }

        $program = RewardProgram::query()->findOrFail($programId);
        $version = RewardProgramVersion::query()
            ->where('program_id', $program->getKey())
            ->findOrFail($versionId);

        $rules = $version->getAttribute('rules');
        $windows = is_array($rules) && is_array($rules['windows'] ?? null)
            ? $rules['windows']
            : [];
        $lookbackDays = $windows['preclaim_lookback_days'] ?? null;
        $familyKey = $program->getAttribute('family_key');

        if (! is_int($lookbackDays) || $lookbackDays < 1 || ! is_string($familyKey) || $familyKey === '') {
            return;
        }

        $decisionTime = CarbonImmutable::now('UTC');
        $lookbackStart = $decisionTime->subDays($lookbackDays);

        foreach ($this->receiptReader->keysBetween($lookbackStart, $decisionTime) as $businessKey) {
            $fact = $this->sourceFactReader->read($businessKey);

            if (! $fact instanceof RewardSourceFact
                || ! $fact->isValid
                || $fact->occurredAt->lessThan($lookbackStart)
                || $fact->occurredAt->greaterThan($decisionTime)
            ) {
                $fact = null;
            }

            $roles = [];

            if ($fact instanceof RewardSourceFact && $fact->isAttributed && $fact->sharerId === $memberId) {
                $roles[RewardBeneficiaryRole::Sharer->value] = RewardBeneficiaryRole::Sharer;
            }

            if ($fact instanceof RewardSourceFact && $fact->actorId === $memberId) {
                $beneficiaryRole = RewardBeneficiaryRole::actorSide($fact->actorRole);
                $roles[$beneficiaryRole->value] = $beneficiaryRole;
            }

            foreach ($roles as $role) {
                EvaluateRewardEntitlementJob::dispatch(
                    $businessKey,
                    $memberId,
                    $role,
                    $recipientType,
                    $familyKey,
                )->afterCommit();
            }

            $activityBusinessKey = $this->activityBusinessKeyFor($businessKey);

            if ($activityBusinessKey === null) {
                continue;
            }

            $activityFact = $this->sourceFactReader->read($activityBusinessKey);

            if (! $activityFact instanceof RewardSourceFact
                || ! $activityFact->isValid
                || $activityFact->actorId !== $memberId
                || $activityFact->occurredAt->lessThan($lookbackStart)
                || $activityFact->occurredAt->greaterThan($decisionTime)
            ) {
                continue;
            }

            $activityRole = RewardBeneficiaryRole::actorSide($activityFact->actorRole);

            EvaluateRewardEntitlementJob::dispatch(
                $activityBusinessKey,
                $memberId,
                $activityRole,
                $recipientType,
                $familyKey,
            )->afterCommit();
        }
    }

    private function activityBusinessKeyFor(string $businessKey): ?string
    {
        $parts = explode(':', trim($businessKey), 3);
        $outcome = ShareOutcomeType::tryFrom($parts[1] ?? '');

        if ($outcome === null) {
            return null;
        }

        try {
            $parsed = ShareOutcomeBusinessKey::parse($businessKey, $outcome);
        } catch (InvalidArgumentException) {
            return null;
        }

        return ActivityRewardBusinessKey::for($outcome, $parsed['source_transition_id']);
    }
}
