<?php

declare(strict_types=1);

use AIArmada\Affiliates\Data\AffiliateOutcomeDisposition;
use AIArmada\Affiliates\Features\Conversions\Actions\RecordAffiliateAward;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\States\Active;
use AIArmada\Rewards\Contracts\RewardFinancialReadinessChecker;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardBudgetMovementKind;
use AIArmada\Rewards\Enums\RewardPayoutRequestStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Enrollment\Actions\EnrollRewardMemberAction;
use AIArmada\Rewards\Features\Entitlements\Actions\EvaluateRewardEntitlementAction;
use AIArmada\Rewards\Features\Entitlements\Actions\TransitionRewardAwardAction;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAwardEntry;
use AIArmada\Rewards\Features\Finance\Actions\ApproveRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\ConfirmRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\ReconcileRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\RecordRewardFundingAction;
use AIArmada\Rewards\Features\Finance\Actions\RecordRewardFundingSourceAction;
use AIArmada\Rewards\Features\Finance\Actions\RegisterRewardPayeeAction;
use AIArmada\Rewards\Features\Finance\Actions\RequestRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\SubmitRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\VerifyRewardPayeeAction;
use AIArmada\Rewards\Features\Finance\Models\RewardBudgetMovement;
use AIArmada\Rewards\Features\Finance\Models\RewardPayoutRequest;
use AIArmada\Rewards\Features\Finance\Persistence\RewardBudgetLedger;
use AIArmada\Rewards\Features\Programs\Actions\TransitionRewardProgramStatusAction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Rewards\Host\Support\FakeRewardSourceFactReader;
use Tests\Feature\Rewards\Host\Support\RewardLedgerFixtures;

it('runs the manual bank payout from funding to confirmed fulfillment', function (): void {
    Http::preventStrayRequests();

    $staff = RewardLedgerFixtures::staffId();
    $requester = (string) Str::uuid();
    $approver = (string) Str::uuid();
    $confirmer = (string) Str::uuid();
    $memberId = (string) Str::uuid();

    [$program, $version] = RewardLedgerFixtures::seedVersionedProgram('payout-live', RewardProgramMode::Cash);

    RecordRewardFundingSourceAction::run('payout-live-source', 'MYR', 10000, 'user', $staff, 'staff');
    RecordRewardFundingAction::run((string) $program->getKey(), 'MYR', 10000, 'payout-live-source', 'user', $staff, 'staff');

    TransitionRewardProgramStatusAction::run((string) $program->getKey(), RewardProgramStatus::Ready);
    $program = TransitionRewardProgramStatusAction::run((string) $program->getKey(), RewardProgramStatus::Active);

    EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        $memberId,
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-10T00:00:00Z'),
    );

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('payout-live-attendance', $memberId));

    $result = new EvaluateRewardEntitlementAction($reader)->handle(
        (string) $program->getKey(),
        RewardComponent::Cash,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        'payout-live-attendance',
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );

    expect($result->award->status)->toBe(RewardAwardStatus::Held)
        ->and($result->award->source_business_key)->toBe('payout-live-attendance')
        ->and($reader->read('payout-live-attendance'))->not->toBeNull();

    RegisterRewardPayeeAction::run(
        'user',
        $memberId,
        'bank_transfer',
        'payout-live-account',
        'Bank ••1234',
        'user',
        $memberId,
        'member',
    );

    $payee = VerifyRewardPayeeAction::run(
        'user',
        $memberId,
        'bank_transfer',
        'payout-live-account',
        'Bank ••1234',
        'user',
        $staff,
        'staff',
    );

    $transition = new TransitionRewardAwardAction(
        app(RewardFinancialReadinessChecker::class),
        $reader,
    );

    $award = $transition->handle(
        (string) $result->award->getKey(),
        RewardAwardStatus::Approved,
        'user',
        $staff,
        'staff',
        'source-and-funding-verified',
    );

    $request = RequestRewardPayoutAction::run(
        (string) $award->getKey(),
        $payee,
        'bank_transfer',
        'program',
        'user',
        $requester,
        'staff',
    );

    $request = ApproveRewardPayoutAction::run(
        (string) $request->getKey(),
        'user',
        $approver,
        'staff',
        'independent-finance-approval',
    );

    $request = SubmitRewardPayoutAction::run((string) $request->getKey(), 'user', $staff, 'staff');

    expect($request->status)->toBe(RewardPayoutRequestStatus::Submitted)
        ->and($request->external_reference_id)->toBeNull()
        ->and($request->external_payout_id)->toBe('manual:reward-payout:'.$award->getKey());

    $request = ReconcileRewardPayoutAction::run((string) $request->getKey(), 'user', $staff, 'staff');

    expect($request->status)->toBe(RewardPayoutRequestStatus::Submitted)
        ->and($request->confirmed_at)->toBeNull();

    $request = ConfirmRewardPayoutAction::run(
        (string) $request->getKey(),
        [
            'bank_reference' => 'PAYOUT-LIVE-BANK-1',
            'transferred_at' => '2026-06-17T00:00:00Z',
        ],
        'user',
        $confirmer,
        'staff',
    );

    expect($request->status)->toBe(RewardPayoutRequestStatus::Confirmed)
        ->and($request->confirmed_at)->not->toBeNull()
        ->and($request->provider_reference)->toBe('PAYOUT-LIVE-BANK-1')
        ->and($request->external_reference_id)->toBeNull()
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))->toBe([
            'funded' => 10000,
            'reserved' => 0,
            'net_spent' => 500,
            'available' => 9500,
        ]);

    $fulfilled = $transition->handle(
        (string) $award->getKey(),
        RewardAwardStatus::Fulfilled,
        'user',
        $staff,
        'staff',
        'manual-transfer-confirmed',
        ['payout_request_id' => (string) $request->getKey()],
        'payout-live-fulfill',
    );

    expect($fulfilled->status)->toBe(RewardAwardStatus::Fulfilled)
        ->and(RewardBudgetMovement::query()
            ->where('award_id', $award->getKey())
            ->where('kind', RewardBudgetMovementKind::Spend->value)
            ->count())->toBe(1)
        ->and(RewardAwardEntry::query()
            ->where('award_id', $award->getKey())
            ->where('to_status', RewardAwardStatus::Fulfilled->value)
            ->count())->toBe(1)
        ->and(AffiliateConversion::query()->count())->toBe(0)
        ->and(AffiliatePayout::query()->count())->toBe(0)
        ->and(AffiliateBalance::query()->count())->toBe(0);

    Http::assertNothingSent();
});

it('rejects new affiliate awards without a host cash policy', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'HOST-AWARD-'.Str::upper(Str::random(6)),
        'name' => 'Host Award Policy Test',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);

    $result = app(RecordAffiliateAward::class)->post(
        (string) $affiliate->getKey(),
        'host:reward-award:test-1',
        500,
        'MYR',
    );

    expect($result->disposition)->toBe(AffiliateOutcomeDisposition::Rejected)
        ->and($result->conversion)->toBeNull()
        ->and($affiliate->canBeAttributed())->toBeTrue()
        ->and(AffiliateConversion::query()->count())->toBe(0)
        ->and(AffiliateBalance::query()->count())->toBe(0)
        ->and(AffiliatePayout::query()->count())->toBe(0)
        ->and(RewardBudgetMovement::query()->count())->toBe(0)
        ->and(RewardPayoutRequest::query()->count())->toBe(0);
});
