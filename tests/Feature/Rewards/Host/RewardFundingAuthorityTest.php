<?php

declare(strict_types=1);

use AIArmada\Rewards\Contracts\RewardFinancialReadinessChecker;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Data\RewardVerificationLevel;
use AIArmada\Rewards\Enums\RewardAppealStatus;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardBudgetMovementKind;
use AIArmada\Rewards\Enums\RewardEvaluationOutcome;
use AIArmada\Rewards\Enums\RewardPayoutRequestStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Enums\RewardRecoveryStatus;
use AIArmada\Rewards\Features\Enrollment\Actions\EnrollRewardMemberAction;
use AIArmada\Rewards\Features\Entitlements\Actions\AdvanceRewardAppealAction;
use AIArmada\Rewards\Features\Entitlements\Actions\EvaluateRewardEntitlementAction;
use AIArmada\Rewards\Features\Entitlements\Actions\OpenRewardAppealAction;
use AIArmada\Rewards\Features\Entitlements\Actions\OpenRewardRecoveryAction;
use AIArmada\Rewards\Features\Entitlements\Actions\ReverseRewardFulfillmentAction;
use AIArmada\Rewards\Features\Entitlements\Actions\SettleRewardRecoveryAction;
use AIArmada\Rewards\Features\Entitlements\Actions\TransitionRewardAwardAction;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Models\RewardRecovery;
use AIArmada\Rewards\Features\Finance\Actions\ApproveRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\ConfirmRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\ReconcileRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\RecordRewardFundingAction;
use AIArmada\Rewards\Features\Finance\Actions\RecordRewardFundingSourceAction;
use AIArmada\Rewards\Features\Finance\Actions\RequestRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\SubmitRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\VerifyRewardPayeeAction;
use AIArmada\Rewards\Features\Finance\Models\RewardBudgetMovement;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingEntry;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingSource;
use AIArmada\Rewards\Features\Finance\Persistence\RewardBudgetLedger;
use AIArmada\Rewards\Features\Programs\Actions\TransitionRewardProgramStatusAction;
use App\Features\Rewards\Support\RewardMemberPresenter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Feature\Rewards\Host\Support\FakeRewardSourceFactReader;
use Tests\Feature\Rewards\Host\Support\RewardLedgerFixtures;

function faStaff(): array
{
    return [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
}

function faProgram(string $prefix, int $fundedMinor, string $currency = 'MYR', ?int $sourceTotal = null): array
{
    [$program, $version] = RewardLedgerFixtures::seedVersionedProgram($prefix, RewardProgramMode::Cash);
    [$funder] = faStaff();

    RecordRewardFundingSourceAction::run(
        'TREASURY-'.$prefix, $currency, $sourceTotal ?? $fundedMinor, 'user', $funder, 'staff',
        ['document' => 'treasury-'.$prefix], CarbonImmutable::parse('2026-06-02T00:00:00Z'),
    );

    RecordRewardFundingAction::run(
        (string) $program->getKey(), $currency, $fundedMinor, 'TREASURY-'.$prefix,
        'user', $funder, 'staff', ['document' => 'treasury-'.$prefix],
        CarbonImmutable::parse('2026-06-02T00:00:00Z'),
    );

    TransitionRewardProgramStatusAction::run((string) $program->getKey(), RewardProgramStatus::Ready);
    $program = TransitionRewardProgramStatusAction::run((string) $program->getKey(), RewardProgramStatus::Active);

    return [$program, $version];
}

function faHeld($program, $version, string $source, ?string $memberId = null): array
{
    $memberId ??= (string) Str::uuid();

    EnrollRewardMemberAction::run(
        (string) $program->getKey(), 'user', $memberId, (string) $version->getKey(), 'member-portal', CarbonImmutable::parse('2026-06-10T00:00:00Z'),
    );

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact($source, $memberId));

    $result = new EvaluateRewardEntitlementAction($reader)->handle(
        (string) $program->getKey(), RewardComponent::Cash, 'user', $memberId, RewardBeneficiaryRole::Recipient,
        $source, CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );

    expect($result->outcome)->toBe(RewardEvaluationOutcome::Held)
        ->and($result->award->status)->toBe(RewardAwardStatus::Held);

    return [$result->award, $memberId, $reader];
}

function faApprove(RewardAward $award, $reader, string $staff, string $at): RewardAward
{
    return new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader)->handle(
        (string) $award->getKey(), RewardAwardStatus::Approved, 'user', $staff, 'staff', 'policy-ok', null, null, CarbonImmutable::parse($at),
    );
}

it('allocates one deposit across two programs and refuses overallocation per currency', function () {
    [$programA] = faProgram('fa-split-a', 7000, 'MYR', 10000);
    [$programB] = RewardLedgerFixtures::seedVersionedProgram('fa-split-b', RewardProgramMode::Cash);
    [$funder] = faStaff();

    // The SAME confirmed 10000 deposit feeds both programs: 7000 + 4000
    // would overallocate, so the second allocation refuses.
    expect(fn () => RecordRewardFundingAction::run(
        (string) $programB->getKey(), 'MYR', 4000, 'TREASURY-fa-split-a',
        'user', $funder, 'staff', null, CarbonImmutable::parse('2026-06-03T00:00:00Z'),
    ))->toThrow(InvalidArgumentException::class, 'refusing overallocation');

    RecordRewardFundingAction::run(
        (string) $programB->getKey(), 'MYR', 3000, 'TREASURY-fa-split-a',
        'user', $funder, 'staff', null, CarbonImmutable::parse('2026-06-03T00:00:00Z'),
    );

    TransitionRewardProgramStatusAction::run((string) $programB->getKey(), RewardProgramStatus::Ready);
    $programB = TransitionRewardProgramStatusAction::run((string) $programB->getKey(), RewardProgramStatus::Active);

    expect(RewardBudgetLedger::balances((string) $programA->getKey(), 'MYR'))
        ->toBe(['funded' => 7000, 'reserved' => 0, 'net_spent' => 0, 'available' => 7000])
        ->and(RewardBudgetLedger::balances((string) $programB->getKey(), 'MYR'))
        ->toBe(['funded' => 3000, 'reserved' => 0, 'net_spent' => 0, 'available' => 3000]);

    // The source row is the immutable ceiling: still exactly 10000, and
    // no currency is ever summed with another (a USD source is separate).
    expect(RewardFundingSource::query()->where('source_ref', 'TREASURY-fa-split-a')->value('amount_minor'))
        ->toBe(10000);

    RecordRewardFundingSourceAction::run(
        'TREASURY-fa-split-usd', 'USD', 5000, 'user', $funder, 'staff',
        null, CarbonImmutable::parse('2026-06-03T00:00:00Z'),
    );
    RecordRewardFundingAction::run(
        (string) $programB->getKey(), 'USD', 5000, 'TREASURY-fa-split-usd',
        'user', $funder, 'staff', null, CarbonImmutable::parse('2026-06-03T00:00:00Z'),
    );

    expect(RewardBudgetLedger::balances((string) $programB->getKey(), 'USD'))
        ->toBe(['funded' => 5000, 'reserved' => 0, 'net_spent' => 0, 'available' => 5000])
        ->and(RewardBudgetLedger::balances((string) $programB->getKey(), 'MYR')['funded'])->toBe(3000);
});

it('refuses allocation without a recorded source and replays retries on same terms', function () {
    [$program] = faProgram('fa-nosrc', 1000);
    [$funder] = faStaff();

    expect(fn () => RecordRewardFundingAction::run(
        (string) $program->getKey(), 'MYR', 500, 'TREASURY-ghost',
        'user', $funder, 'staff', null, CarbonImmutable::parse('2026-06-03T00:00:00Z'),
    ))->toThrow(InvalidArgumentException::class, 'Unknown confirmed funding source');

    // Ambiguous operator retry: identical terms replay the same row
    // instead of double-counting; conflicting terms refuse.
    $replayed = RecordRewardFundingAction::run(
        (string) $program->getKey(), 'MYR', 1000, 'TREASURY-fa-nosrc',
        'user', $funder, 'staff', ['document' => 'treasury-fa-nosrc'],
        CarbonImmutable::parse('2026-06-02T00:00:00Z'),
    );

    $entries = RewardFundingEntry::query()
        ->where('program_id', (string) $program->getKey())
        ->where('source_ref', 'TREASURY-fa-nosrc')
        ->get();

    expect($entries)->toHaveCount(1)
        ->and((string) $replayed->getKey())->toBe((string) $entries->first()->getKey())
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['funded'])->toBe(1000)
        ->and(fn () => RecordRewardFundingAction::run(
            (string) $program->getKey(), 'MYR', 600, 'TREASURY-fa-nosrc',
            'user', $funder, 'staff', null, CarbonImmutable::parse('2026-06-03T00:00:00Z'),
        ))->toThrow(InvalidArgumentException::class, 'already bound to different terms');
});

it('reserves earned held awards at the evaluation boundary', function () {
    [$program, $version] = faProgram('fa-held', 10000);

    [$awardOne] = faHeld($program, $version, 'src-fa-held-1');

    expect(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))
        ->toBe(['funded' => 10000, 'reserved' => 500, 'net_spent' => 0, 'available' => 9500])
        ->and($awardOne->refresh()->obligation_epoch)->toBe(0)
        ->and($awardOne->obligated_minor)->toBe(500);

    [$awardTwo] = faHeld($program, $version, 'src-fa-held-2');

    // Two earned obligations both reserve; nothing waits for request.
    expect(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))
        ->toBe(['funded' => 10000, 'reserved' => 1000, 'net_spent' => 0, 'available' => 9000])
        ->and($awardTwo->refresh()->obligated_minor)->toBe(500);
});

it('holds earning harmless for shortfall while the approval gate waits for funding', function () {
    // Source 10000, program allocated only 400: the 500 award still earns.
    [$program, $version] = faProgram('fa-short', 400, 'MYR', 10000);

    [$award, , $reader] = faHeld($program, $version, 'src-fa-short-1');
    [$staff] = faStaff();

    expect(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))
        ->toBe(['funded' => 400, 'reserved' => 500, 'net_spent' => 0, 'available' => -100]);

    // Approval refuses while the program cannot cover the debt...
    $payee = VerifyRewardPayeeAction::run(
        'user', (string) $award->recipient_id, 'bank_transfer', 'ACCT-SHORT', 'Bank ••SH',
        'user', (string) Str::uuid(), 'staff', null, CarbonImmutable::parse('2026-06-16T00:00:00Z'),
    );

    expect(fn () => faApprove($award, $reader, $staff, '2026-06-17T00:00:00Z'))
        ->toThrow(InvalidArgumentException::class, 'insufficient-confirmed-funding');

    // ...and passes once the treasury tops the allocation up. The new
    // ref needs its own confirmed source first.
    expect(fn () => RecordRewardFundingAction::run(
        (string) $program->getKey(), 'MYR', 9600, 'TREASURY-fa-short-topup', 'user', $staff, 'staff',
        null, CarbonImmutable::parse('2026-06-17T00:00:00Z'),
    ))->toThrow(InvalidArgumentException::class, 'Unknown confirmed funding source');

    RecordRewardFundingSourceAction::run(
        'TREASURY-fa-short-topup', 'MYR', 9600, 'user', $staff, 'staff',
        null, CarbonImmutable::parse('2026-06-17T00:00:00Z'),
    );

    RecordRewardFundingAction::run(
        (string) $program->getKey(), 'MYR', 9600, 'TREASURY-fa-short-topup', 'user', $staff, 'staff',
        null, CarbonImmutable::parse('2026-06-17T00:00:00Z'),
    );

    $approved = faApprove($award, $reader, $staff, '2026-06-17T02:00:00Z');

    expect($approved->status)->toBe(RewardAwardStatus::Approved);
});

it('releases the held obligation on rejection with replay-safe double release', function () {
    [$program, $version] = faProgram('fa-rej', 10000);
    [$award, , $reader] = faHeld($program, $version, 'src-fa-rej-1');
    [$staff] = faStaff();

    expect(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe(500);

    $rejected = new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader)->handle(
        (string) $award->getKey(), RewardAwardStatus::Rejected, 'user', $staff, 'staff', 'not-qualified',
        null, null, CarbonImmutable::parse('2026-06-16T00:00:00Z'),
    );

    expect($rejected->status)->toBe(RewardAwardStatus::Rejected)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))
        ->toBe(['funded' => 10000, 'reserved' => 0, 'net_spent' => 0, 'available' => 10000]);

    // A second rejection is a replay no-op, never a double credit.
    $again = new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader)->handle(
        (string) $rejected->getKey(), RewardAwardStatus::Rejected, 'user', $staff, 'staff', 'not-qualified',
        null, null, CarbonImmutable::parse('2026-06-16T01:00:00Z'),
    );

    expect($again->status)->toBe(RewardAwardStatus::Rejected)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))
        ->toBe(['funded' => 10000, 'reserved' => 0, 'net_spent' => 0, 'available' => 10000]);
});

it('re-obligates an overturned rejection under a fresh epoch', function () {
    [$program, $version] = faProgram('fa-over', 10000);
    [$staff, $reviewer] = faStaff();

    $memberId = (string) Str::uuid();

    EnrollRewardMemberAction::run(
        (string) $program->getKey(), 'user', $memberId, (string) $version->getKey(), 'member-portal', CarbonImmutable::parse('2026-06-10T00:00:00Z'),
    );

    // Unverified at earning time: the award rejects at evaluation with
    // no obligation and no claim.
    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact(
        'src-fa-over-1', $memberId, '2026-06-12T00:00:00Z',
        'event_checkin', ['verification' => RewardVerificationLevel::Unverified],
    ));

    $result = new EvaluateRewardEntitlementAction($reader)->handle(
        (string) $program->getKey(), RewardComponent::Cash, 'user', $memberId, RewardBeneficiaryRole::Recipient,
        'src-fa-over-1', CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );

    expect($result->outcome)->toBe(RewardEvaluationOutcome::Rejected)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe(0);

    $award = $result->award->refresh();

    VerifyRewardPayeeAction::run(
        'user', $memberId, 'bank_transfer', 'ACCT-OVER', 'Bank ••OV',
        'user', (string) Str::uuid(), 'staff', null, CarbonImmutable::parse('2026-06-16T00:00:00Z'),
    );

    // The source verifies later; merit review overturns against
    // now-qualified evidence and the revived debt reserves under epoch 1.
    $reader->seed(RewardLedgerFixtures::fact('src-fa-over-1', $memberId));

    $opened = OpenRewardAppealAction::run(
        (string) $award->getKey(), 'user', $memberId, 'member', 'verification-completed', null, CarbonImmutable::parse('2026-06-18T00:00:00Z'),
    );
    AdvanceRewardAppealAction::run(
        (string) $opened->getKey(), RewardAppealStatus::InReview, 'user', $reviewer, 'admin', 'taking-case',
        null, CarbonImmutable::parse('2026-06-18T01:00:00Z'),
    );
    new AdvanceRewardAppealAction($reader)->handle(
        (string) $opened->getKey(), RewardAppealStatus::Overturned, 'user', $reviewer, 'admin', 'evidence-now-qualified',
        ['review' => 'verified'], CarbonImmutable::parse('2026-06-18T02:00:00Z'),
    );

    $award = $award->refresh();

    expect($award->status)->toBe(RewardAwardStatus::Approved)
        ->and($award->obligation_epoch)->toBe(1)
        ->and($award->obligated_minor)->toBe(500)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))
        ->toBe(['funded' => 10000, 'reserved' => 500, 'net_spent' => 0, 'available' => 9500]);
});

it('converts the held obligation into the payout reserve without double counting', function () {
    [$program, $version] = faProgram('fa-conv', 10000);
    [$award, $memberId, $reader] = faHeld($program, $version, 'src-fa-conv-1');
    [$staff, $verifier, $requester, $approver] = faStaff();
    $confirmer = (string) Str::uuid();

    $payee = VerifyRewardPayeeAction::run(
        'user', $memberId, 'bank_transfer', 'ACCT-CONV', 'Bank ••CV',
        'user', $verifier, 'staff', null, CarbonImmutable::parse('2026-06-16T00:00:00Z'),
    );

    $approved = faApprove($award, $reader, $staff, '2026-06-17T00:00:00Z');

    // Held: 500 obligated. Request: 500 retired, 500 reserved — the
    // ledger prices only the incremental reserve, never 500 + 500.
    $request = RequestRewardPayoutAction::run(
        (string) $approved->getKey(), $payee, 'bank_transfer', 'program', 'user', $requester, 'staff',
        null, CarbonImmutable::parse('2026-06-17T00:00:00Z'),
    );

    expect(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))
        ->toBe(['funded' => 10000, 'reserved' => 500, 'net_spent' => 0, 'available' => 9500]);

    $request = ApproveRewardPayoutAction::run(
        (string) $request->getKey(), 'user', $approver, 'staff', 'finance-ok', CarbonImmutable::parse('2026-06-17T01:00:00Z'),
    );
    $request = SubmitRewardPayoutAction::run(
        (string) $request->getKey(), 'user', $staff, 'staff', CarbonImmutable::parse('2026-06-18T00:00:00Z'),
    );
    $request = ConfirmRewardPayoutAction::run(
        (string) $request->getKey(),
        ['bank_reference' => 'BANK-FA-CONV', 'transferred_at' => '2026-06-18T01:00:00Z'],
        'user', $confirmer, 'staff', CarbonImmutable::parse('2026-06-18T01:00:00Z'),
    );

    expect($request->status)->toBe(RewardPayoutRequestStatus::Confirmed)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))
        ->toBe(['funded' => 10000, 'reserved' => 0, 'net_spent' => 500, 'available' => 9500]);
});

it('keeps manual payouts reserved until independent confirmation', function () {
    [$program, $version] = faProgram('fa-unk', 10000);
    [$award, $memberId, $reader] = faHeld($program, $version, 'src-fa-unk-1');
    [$staff, $verifier, $requester, $approver] = faStaff();

    $payee = VerifyRewardPayeeAction::run(
        'user', $memberId, 'bank_transfer', 'ACCT-UNK', 'Bank ••UN',
        'user', $verifier, 'staff', null, CarbonImmutable::parse('2026-06-16T00:00:00Z'),
    );

    $approved = faApprove($award, $reader, $staff, '2026-06-17T00:00:00Z');
    $request = RequestRewardPayoutAction::run(
        (string) $approved->getKey(), $payee, 'bank_transfer', 'program', 'user', $requester, 'staff',
        null, CarbonImmutable::parse('2026-06-17T00:00:00Z'),
    );
    $request = ApproveRewardPayoutAction::run(
        (string) $request->getKey(), 'user', $approver, 'staff', 'finance-ok', CarbonImmutable::parse('2026-06-17T01:00:00Z'),
    );
    $request = SubmitRewardPayoutAction::run(
        (string) $request->getKey(), 'user', $staff, 'staff', CarbonImmutable::parse('2026-06-18T00:00:00Z'),
    );

    expect($request->status)->toBe(RewardPayoutRequestStatus::Submitted)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))
        ->toBe(['funded' => 10000, 'reserved' => 500, 'net_spent' => 0, 'available' => 9500]);

    // A manual payout already submitted cannot be resubmitted; the single
    // attempt-1 reserve stands and only independent confirmation spends it.
    expect(fn () => SubmitRewardPayoutAction::run(
        (string) $request->getKey(), 'user', $staff, 'staff', CarbonImmutable::parse('2026-06-18T01:00:00Z'),
    ))->toThrow(InvalidArgumentException::class, 'Only approved or unknown payouts can be submitted.');

    expect(RewardBudgetMovement::query()
        ->where('program_id', (string) $program->getKey())
        ->where('currency', 'MYR')
        ->where('kind', RewardBudgetMovementKind::Reserve->value)
        ->where('movement_key', 'like', 'reserve:%')
        ->count())->toBe(1)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe(500);

    // Reconciliation never attests receipt for a manual rail.
    $request = ReconcileRewardPayoutAction::run(
        (string) $request->getKey(), 'user', $staff, 'staff', CarbonImmutable::parse('2026-06-18T02:00:00Z'),
    );

    expect($request->status)->toBe(RewardPayoutRequestStatus::Submitted)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe(500);
});

it('bounds confirmed recoveries to actual spend and refuses to mint budget', function () {
    [$program, $version] = faProgram('fa-rec', 10000);
    [$award, $memberId, $reader] = faHeld($program, $version, 'src-fa-rec-1');
    [$staff, $verifier, $requester, $approver] = faStaff();
    $confirmer = (string) Str::uuid();

    $payee = VerifyRewardPayeeAction::run(
        'user', $memberId, 'bank_transfer', 'ACCT-REC', 'Bank ••RC',
        'user', $verifier, 'staff', null, CarbonImmutable::parse('2026-06-16T00:00:00Z'),
    );

    $approved = faApprove($award, $reader, $staff, '2026-06-17T00:00:00Z');
    $request = RequestRewardPayoutAction::run(
        (string) $approved->getKey(), $payee, 'bank_transfer', 'program', 'user', $requester, 'staff',
        null, CarbonImmutable::parse('2026-06-17T00:00:00Z'),
    );
    $request = ApproveRewardPayoutAction::run(
        (string) $request->getKey(), 'user', $approver, 'staff', 'finance-ok', CarbonImmutable::parse('2026-06-17T01:00:00Z'),
    );
    $request = SubmitRewardPayoutAction::run(
        (string) $request->getKey(), 'user', $staff, 'staff', CarbonImmutable::parse('2026-06-18T00:00:00Z'),
    );
    $request = ConfirmRewardPayoutAction::run(
        (string) $request->getKey(), ['bank_reference' => 'BANK-FA-REC'], 'user', $confirmer, 'staff',
        CarbonImmutable::parse('2026-06-19T00:00:00Z'),
    );

    $fulfilled = new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader)->handle(
        (string) $approved->getKey(), RewardAwardStatus::Fulfilled, 'user', $staff, 'staff', 'paid',
        null, null, CarbonImmutable::parse('2026-06-19T01:00:00Z'),
    );

    expect(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))
        ->toBe(['funded' => 10000, 'reserved' => 0, 'net_spent' => 500, 'available' => 9500]);

    $outcome = ReverseRewardFulfillmentAction::run(
        (string) $fulfilled->getKey(), 'user', $staff, 'staff', 'source-invalid', null, CarbonImmutable::parse('2026-06-20T00:00:00Z'),
    );

    $recovery = RewardRecovery::query()->whereKey($outcome['recovery_ids'][0])->firstOrFail();

    $settled = SettleRewardRecoveryAction::run(
        (string) $recovery->getKey(), ['recovery_proof' => 'bank-credit-FA-REC'], 'user', $staff, 'staff',
        CarbonImmutable::parse('2026-06-21T00:00:00Z'),
    );

    expect($settled->status)->toBe(RewardRecoveryStatus::Settled)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))
        ->toBe(['funded' => 10000, 'reserved' => 0, 'net_spent' => 0, 'available' => 10000]);

    // Nothing remains spent: a second recovery against the same spend
    // would mint budget, so it refuses.
    $second = OpenRewardRecoveryAction::run(
        (string) $fulfilled->getKey(), 'dispute', null, null, 500, 'MYR', null, null,
        'user', $staff, 'staff', 'double-claim', null, CarbonImmutable::parse('2026-06-22T00:00:00Z'),
    );

    expect(fn () => SettleRewardRecoveryAction::run(
        (string) $second->getKey(), ['recovery_proof' => 'bank-credit-FAKE'], 'user', $staff, 'staff',
        CarbonImmutable::parse('2026-06-23T00:00:00Z'),
    ))->toThrow(InvalidArgumentException::class, 'mint budget');
});

it('labels member payout funds truthfully across every status', function () {
    $confirmedAt = '2026-06-19T00:00:00+00:00';

    expect(RewardMemberPresenter::payoutFundsState('confirmed', $confirmedAt))
        ->toBe(['state' => 'paid', 'label' => 'Paid', 'paid_at' => $confirmedAt])
        ->and(RewardMemberPresenter::payoutFundsState('submitted', null)['state'])->toBe('processing')
        ->and(RewardMemberPresenter::payoutFundsState('submitted', null)['paid_at'])->toBeNull()
        ->and(RewardMemberPresenter::payoutFundsState('requested', null)['state'])->toBe('processing')
        ->and(RewardMemberPresenter::payoutFundsState('approved', null)['state'])->toBe('processing')
        ->and(RewardMemberPresenter::payoutFundsState('unknown', null)['state'])->toBe('unknown')
        ->and(RewardMemberPresenter::payoutFundsState('failed', null)['state'])->toBe('failed')
        ->and(RewardMemberPresenter::payoutFundsState('cancelled', null)['state'])->toBe('cancelled');

    // The member endpoint carries the same block: submitted renders
    // processing, never paid.
    [$program, $version] = faProgram('fa-words', 10000);
    $member = User::factory()->create();
    $memberId = (string) $member->getKey();
    [$award] = faHeld($program, $version, 'src-fa-words-1', $memberId);
    [$staff, $verifier, $requester, $approver] = faStaff();

    $payee = VerifyRewardPayeeAction::run(
        'user', $memberId, 'bank_transfer', 'ACCT-WORDS', 'Bank ••WD',
        'user', $verifier, 'staff', null, CarbonImmutable::parse('2026-06-16T00:00:00Z'),
    );

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-fa-words-1', $memberId));

    $approved = faApprove($award->refresh(), $reader, $staff, '2026-06-17T00:00:00Z');
    $request = RequestRewardPayoutAction::run(
        (string) $approved->getKey(), $payee, 'bank_transfer', 'program', 'user', $requester, 'staff',
        null, CarbonImmutable::parse('2026-06-17T00:00:00Z'),
    );
    $request = ApproveRewardPayoutAction::run(
        (string) $request->getKey(), 'user', $approver, 'staff', 'finance-ok', CarbonImmutable::parse('2026-06-17T01:00:00Z'),
    );
    $request = SubmitRewardPayoutAction::run(
        (string) $request->getKey(), 'user', $staff, 'staff', CarbonImmutable::parse('2026-06-18T00:00:00Z'),
    );

    expect($request->status)->toBe(RewardPayoutRequestStatus::Submitted);

    $this->actingAs($member);
    $response = $this->getJson(route('api.rewards.payout.show', ['award' => (string) $award->getKey()]));

    $response->assertOk();
    $funds = $response->json('data.funds');

    expect($response->json('data.status'))->toBe('submitted')
        ->and($funds['state'])->toBe('processing')
        ->and($funds['paid_at'])->toBeNull();
});
