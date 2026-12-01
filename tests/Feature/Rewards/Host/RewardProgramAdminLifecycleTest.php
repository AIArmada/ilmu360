<?php

declare(strict_types=1);

use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Enrollment\Actions\EnrollRewardMemberAction;
use AIArmada\Rewards\Features\Entitlements\Actions\EvaluateRewardEntitlementAction;
use AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs\EvaluateRewardEntitlementJob;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Finance\Actions\RecordRewardFundingAction;
use AIArmada\Rewards\Features\Finance\Actions\RecordRewardFundingSourceAction;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingEntry;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingSource;
use AIArmada\Rewards\Features\Programs\Actions\CreateRewardProgramAction;
use AIArmada\Rewards\Features\Programs\Actions\PublishRewardProgramVersionAction;
use AIArmada\Rewards\Features\Programs\Actions\TransitionRewardProgramStatusAction;
use App\Features\Registration\Models\EventCheckin;
use App\Features\ShareTracking\Api\ActivityRewardBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Features\ShareTracking\Models\ShareSourceAttributionReceipt;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Rewards\Host\Support\RewardLedgerFixtures;

it('runs a staff-managed funded programme through explicit enrolment and a direct check-in award', function (): void {
    Queue::fake([EvaluateRewardEntitlementJob::class]);

    $staff = User::factory()->create();
    $member = User::factory()->create();
    $family = 'slice3-lifecycle-'.Str::lower(Str::random(8));
    $program = CreateRewardProgramAction::run(
        $family,
        'Test funded points programme',
        RewardProgramMode::Combined,
        null,
        null,
        'slice3-lifecycle-test',
    );

    $rules = RewardLedgerFixtures::rules(RewardProgramMode::Combined);
    $rules['components'] = [
        ['type' => 'points', 'points' => 17, 'unit' => 'pts'],
        ['type' => 'cash', 'minor_units' => 100, 'currency' => 'MYR'],
    ];
    $rules['eligibility']['outcomes'] = ['event_checkin'];
    $rules['eligibility']['min_verification'] = 'staff_verified';
    $rules['windows']['preclaim_lookback_days'] = 0;

    $publishedAt = CarbonImmutable::now('UTC')->subSecond();
    $version = app(PublishRewardProgramVersionAction::class)->handle(
        (string) $program->getKey(),
        $publishedAt,
        $rules,
        RewardLedgerFixtures::terms(RewardProgramMode::Combined),
        'Staff-created test economics',
        'user',
        (string) $staff->getKey(),
        $publishedAt,
    );

    $ready = TransitionRewardProgramStatusAction::run((string) $program->getKey(), RewardProgramStatus::Ready);
    expect($ready->status)->toBe(RewardProgramStatus::Ready)
        ->and(fn () => TransitionRewardProgramStatusAction::run((string) $program->getKey(), RewardProgramStatus::Active))->toThrow(InvalidArgumentException::class, 'no-confirmed-funding:MYR')
        ->and($program->refresh()->status)->toBe(RewardProgramStatus::Ready);

    $sourceRef = 'SLICE3-'.$family;
    RecordRewardFundingSourceAction::run(
        $sourceRef,
        'MYR',
        10000,
        'user',
        (string) $staff->getKey(),
        'staff',
        ['test_fixture' => true],
        $publishedAt,
    );
    RecordRewardFundingAction::run(
        (string) $program->getKey(),
        'MYR',
        10000,
        $sourceRef,
        'user',
        (string) $staff->getKey(),
        'staff',
        ['test_fixture' => true],
        $publishedAt,
    );

    $active = TransitionRewardProgramStatusAction::run((string) $program->getKey(), RewardProgramStatus::Active);
    EnrollRewardMemberAction::run(
        (string) $active->getKey(),
        'user',
        (string) $member->getKey(),
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::now('UTC'),
    );

    $checkin = EventCheckin::factory()->create([
        'attendee_type' => $member->getMorphClass(),
        'attendee_id' => $member->getKey(),
        'verified_by_user_id' => $staff->getKey(),
        'checked_in_at' => CarbonImmutable::now('UTC'),
        'attendance_type' => 'check_in',
    ]);
    $shareOutcomeKey = ShareOutcomeBusinessKey::eventCheckin((string) $checkin->getKey());
    $activityKey = ActivityRewardBusinessKey::for(
        ShareOutcomeType::EventCheckin,
        'checkin:'.$checkin->getKey(),
    );

    app(AffiliatesShareTrackingService::class)->recordOutcome(
        ShareOutcomeType::EventCheckin,
        $shareOutcomeKey,
        actor: $member,
        occurredAt: $checkin->checked_in_at,
    );

    $receipt = ShareSourceAttributionReceipt::query()->where('business_key', $shareOutcomeKey)->firstOrFail();
    expect($receipt->isAttributed())->toBeFalse();
    Queue::assertPushed(EvaluateRewardEntitlementJob::class, fn (EvaluateRewardEntitlementJob $job): bool => $job->businessKey === $activityKey);

    new EvaluateRewardEntitlementAction(app(RewardSourceFactReader::class))->handle(
        (string) $active->getKey(),
        RewardComponent::Points,
        'user',
        (string) $member->getKey(),
        RewardBeneficiaryRole::Participant,
        $activityKey,
        CarbonImmutable::now('UTC'),
    );

    $award = RewardAward::query()
        ->where('program_id', $active->getKey())
        ->where('source_business_key', $activityKey)
        ->where('recipient_id', (string) $member->getKey())
        ->where('component', RewardComponent::Points->value)
        ->firstOrFail();

    expect($active->status)->toBe(RewardProgramStatus::Active)
        ->and($version->rules['components'][0]['points'])->toBe(17)
        ->and(RewardFundingSource::query()->where('source_ref', $sourceRef)->count())->toBe(1)
        ->and(RewardFundingEntry::query()->where('program_id', $active->getKey())->count())->toBe(1)
        ->and(data_get($award->amount_snapshot, 'points'))->toBe(17);
});
