<?php

declare(strict_types=1);

use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Features\Entitlements\Actions\EvaluateRewardEntitlementAction;
use AIArmada\Rewards\Features\Entitlements\Actions\TransitionRewardAwardAction;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use App\Features\Rewards\Models\RewardDigestSlot;
use Carbon\CarbonImmutable;
use Tests\Feature\Rewards\Host\Support\FakeRewardSourceFactReader;
use Tests\Feature\Rewards\Host\Support\RewardCharacterizationFixtures;
use Tests\Feature\Rewards\Host\Support\RewardLedgerFixtures;

function rw0PlannerThrowing(Throwable $planFailure, ?Throwable $cancelFailure = null): RewardGratitudePlanner
{
    return new readonly class($planFailure, $cancelFailure) implements RewardGratitudePlanner
    {
        public function __construct(
            private Throwable $planFailure,
            private ?Throwable $cancelFailure,
        ) {}

        public function planFor(string $recipientType, string $recipientId, array $channels, CarbonImmutable $at): void
        {
            throw $this->planFailure;
        }

        public function cancelPendingFor(string $recipientType, string $recipientId, string $reason, CarbonImmutable $at): void
        {
            throw $this->cancelFailure ?? $this->planFailure;
        }
    };
}

it('awards when the planner refuses with the contract exception', function (): void {
    $user = RewardCharacterizationFixtures::digestUser();
    [$program] = RewardCharacterizationFixtures::digestProgram('rw0-h1-refusal', $user);

    $this->app->instance(RewardGratitudePlanner::class, rw0PlannerThrowing(
        new InvalidArgumentException('Gratitude digests require the recipient to keep the trigger enabled.'),
    ));

    [$award] = RewardCharacterizationFixtures::evaluateAward(
        $program, $user, 'rw0-h1-refusal-source', '2026-06-15T10:00:00Z',
    );

    expect($award->status)->toBe(RewardAwardStatus::Approved)
        ->and(RewardDigestSlot::query()->count())->toBe(0);
});

it('aborts the evaluation when the planner fails outside the refusal contract', function (): void {
    $user = RewardCharacterizationFixtures::digestUser();
    [$program] = RewardCharacterizationFixtures::digestProgram('rw0-h1-abort', $user);

    $memberId = (string) $user->getKey();
    $source = 'rw0-h1-abort-source';
    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact($source, $memberId));

    $this->app->instance(RewardGratitudePlanner::class, rw0PlannerThrowing(
        new RuntimeException('digest infrastructure unavailable'),
    ));

    expect(fn () => new EvaluateRewardEntitlementAction($reader)->handle(
        (string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient,
        $source, CarbonImmutable::parse('2026-06-15T10:00:00Z'),
    ))->toThrow(RuntimeException::class, 'digest infrastructure unavailable')
        ->and(RewardAward::query()->where('source_business_key', $source)->count())->toBe(0)
        ->and(RewardDigestSlot::query()->count())->toBe(0);
});

it('aborts the reversal when cancelPendingFor fails because there is no try/catch', function (): void {
    $user = RewardCharacterizationFixtures::digestUser();
    [$program] = RewardCharacterizationFixtures::digestProgram('rw0-h1-reverse', $user);

    [$award, $reader] = RewardCharacterizationFixtures::approveAward(
        $program, $user, 'rw0-h1-reverse-source', '2026-06-15T10:00:00Z',
    );

    $slot = RewardCharacterizationFixtures::slotFor($user);

    expect($award->status)->toBe(RewardAwardStatus::Approved)
        ->and($slot->status)->toBe(RewardDigestSlot::STATUS_PLANNED);

    $this->app->instance(RewardGratitudePlanner::class, rw0PlannerThrowing(
        new RuntimeException('digest infrastructure unavailable'),
        new RuntimeException('digest cancellation unavailable'),
    ));

    expect(fn () => new TransitionRewardAwardAction(null, $reader)->handle(
        (string) $award->getKey(), RewardAwardStatus::Reversed, 'user', RewardLedgerFixtures::staffId(), 'staff',
        'source-invalid', null, null, CarbonImmutable::parse('2026-06-15T12:00:00Z'),
    ))->toThrow(RuntimeException::class, 'digest cancellation unavailable');

    $award->refresh();

    expect($award->status)->toBe(RewardAwardStatus::Approved)
        ->and($award->reversed_at)->toBeNull()
        ->and($slot->refresh()->status)->toBe(RewardDigestSlot::STATUS_PLANNED);
});
