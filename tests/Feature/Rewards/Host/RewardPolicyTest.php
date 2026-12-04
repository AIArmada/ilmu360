<?php

declare(strict_types=1);

use AIArmada\Authz\Facades\Authz;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitGrant;
use AIArmada\Rewards\Features\Enrollment\Actions\EnrollRewardMemberAction;
use AIArmada\Rewards\Features\Entitlements\Actions\OpenRewardAppealAction;
use AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs\EvaluateRewardEntitlementJob;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAppeal;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingEntry;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingSource;
use AIArmada\Rewards\Features\Programs\Actions\TransitionRewardProgramStatusAction;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use App\Features\Institutions\Models\Institution;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Rewards\Host\Support\RewardHostFixtures;
use Tests\Feature\Rewards\Host\Support\RewardLedgerFixtures;

beforeEach(function (): void {
    setPermissionsTeamId(null);
    $this->seed(RoleSeeder::class);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function policyAssignAdmin(User $user): void
{
    $previousTeam = getPermissionsTeamId();
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $user->assignRole('admin');
    setPermissionsTeamId($previousTeam);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

function policySeed(string $prefix): array
{
    $member = User::factory()->create();
    $other = User::factory()->create();
    $staff = User::factory()->create();
    policyAssignAdmin($staff);

    [$program] = (function () use ($prefix, $member): array {
        [$program, $version] = RewardLedgerFixtures::seedVersionedProgram($prefix, RewardProgramMode::Recognition);
        TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Ready);
        TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Active);
        EnrollRewardMemberAction::run((string) $program->getKey(), 'user', (string) $member->getKey(), (string) $version->getKey(), 'member-portal', CarbonImmutable::parse('2026-06-10T00:00:00Z'));

        return [$program->refresh(), $version];
    })();

    $actor = User::factory()->create();
    $key = ShareOutcomeBusinessKey::signup((string) $actor->getKey());
    RewardHostFixtures::receipt($key, 'user:'.$actor->getKey(), [
        'attribution_id' => (string) Str::uuid(),
        'outcome_type' => 'signup',
        'occurred_at' => CarbonImmutable::now('UTC')->subMinutes(5),
    ]);
    RewardHostFixtures::conversion($key, [
        'sharer_user_id' => (string) $member->getKey(),
        'actor_user_id' => (string) $actor->getKey(),
        'occurred_at' => CarbonImmutable::now('UTC')->subMinutes(5),
    ]);
    EvaluateRewardEntitlementJob::dispatchSync($key);

    $award = RewardAward::query()
        ->where('program_id', $program->getKey())
        ->where('component', RewardComponent::Recognition->value)
        ->firstOrFail();

    return [$program, $member, $other, $staff, $award];
}

it('authorizes program reads for members and management for staff', function (): void {
    [$program, $member, $other] = policySeed('policy-program');

    expect(Gate::forUser($member)->allows('viewAny', RewardProgram::class))->toBeTrue()
        ->and(Gate::forUser($member)->allows('view', $program))->toBeTrue()
        ->and(Gate::forUser($member)->allows('enroll', $program))->toBeTrue()
        ->and(Gate::forUser($member)->allows('leave', $program))->toBeTrue()
        ->and(Gate::forUser($member)->allows('create', RewardProgram::class))->toBeFalse()
        ->and(Gate::forUser($member)->allows('update', $program))->toBeFalse()
        ->and(Gate::forUser($member)->allows('previewQualification', $program))->toBeFalse()
        ->and(Gate::forUser($other)->allows('leave', $program))->toBeFalse();

    $staff = User::factory()->create();
    policyAssignAdmin($staff);
    expect(Gate::forUser($staff)->allows('create', RewardProgram::class))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('transitionStatus', $program))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('previewQualification', $program))->toBeTrue();

    [$draft] = RewardLedgerFixtures::seedVersionedProgram('policy-draft', RewardProgramMode::Recognition);
    expect(Gate::forUser($member)->allows('view', $draft->refresh()))->toBeFalse()
        ->and(Gate::forUser($member)->allows('enroll', $draft->refresh()))->toBeFalse();
});

it('denies guests every program surface', function (): void {
    [$program] = policySeed('policy-guest');

    expect(Gate::allows('viewAny', RewardProgram::class))->toBeFalse()
        ->and(Gate::allows('view', $program))->toBeFalse();
});

it('limits fraud stewardship to super administrators and moderators', function (): void {
    $moderator = User::factory()->create();
    $moderator->assignRole('moderator');

    $administrator = User::factory()->create();
    $administrator->assignRole('admin');

    expect(Gate::forUser($moderator)->allows('reward-fraud-steward'))->toBeTrue()
        ->and(Gate::forUser($administrator)->allows('reward-fraud-steward'))->toBeFalse();
});

it('scopes award reads to staff and the recipient', function (): void {
    [$program, $member, $other, $staff, $award] = policySeed('policy-award');

    expect(Gate::forUser($member)->allows('view', $award))->toBeTrue()
        ->and(Gate::forUser($member)->allows('openAppeal', $award))->toBeTrue()
        ->and(Gate::forUser($member)->allows('approve', $award))->toBeFalse()
        ->and(Gate::forUser($other)->allows('view', $award))->toBeFalse()
        ->and(Gate::forUser($other)->allows('openAppeal', $award))->toBeFalse()
        ->and(Gate::forUser($staff)->allows('view', $award))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('review', $award))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('approve', $award))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('reverse', $award))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('dismissFraud', $award))->toBeTrue();
});

it('denies staff self-decisions on recipient-owned awards', function (): void {
    [$program, $member] = policySeed('policy-self');

    policyAssignAdmin($member);

    $award = RewardAward::query()->where('program_id', $program->getKey())->firstOrFail();

    expect($award->status)->toBe(RewardAwardStatus::Approved)
        ->and(Gate::forUser($member)->allows('approve', $award))->toBeFalse()
        ->and(Gate::forUser($member)->allows('reverse', $award))->toBeFalse()
        ->and(Gate::forUser($member)->allows('dismissFraud', $award))->toBeFalse()
        ->and(Gate::forUser($member)->allows('view', $award))->toBeTrue();
});

it('authorizes appeals for involved members and deciding staff', function (): void {
    [$program, $member, $other, $staff, $award] = policySeed('policy-appeal');

    $appeal = OpenRewardAppealAction::run(
        $award, 'user', (string) $member->getKey(), 'member',
        'The contribution evidence looks wrong.',
    );

    expect($appeal)->toBeInstanceOf(RewardAppeal::class)
        ->and(Gate::forUser($member)->allows('view', $appeal))->toBeTrue()
        ->and(Gate::forUser($other)->allows('view', $appeal))->toBeFalse()
        ->and(Gate::forUser($other)->allows('create', [RewardAppeal::class, $award]))->toBeFalse()
        ->and(Gate::forUser($member)->allows('create', [RewardAppeal::class, $award]))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('decide', $appeal))->toBeTrue();

    $staffAwardRecipient = User::factory()->create();
    policyAssignAdmin($staffAwardRecipient);
    expect(Gate::forUser($staffAwardRecipient)->allows('decide', $appeal))->toBeTrue();
});

it('authorizes canonical funding and platform program operations only for finance staff', function (): void {
    $member = User::factory()->create();
    $staff = User::factory()->create();
    policyAssignAdmin($staff);
    [$program] = RewardLedgerFixtures::seedVersionedProgram('policy-funding', RewardProgramMode::Recognition);
    $programId = (string) $program->getKey();

    expect(Gate::forUser($staff)->allows('record', RewardFundingSource::class))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('record', [RewardFundingEntry::class, $programId]))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('record', [RewardFundingEntry::class, (string) Str::uuid()]))->toBeFalse()
        ->and(Gate::forUser($staff)->allows('reward-platform'))->toBeTrue()
        ->and(Gate::forUser($member)->allows('record', RewardFundingSource::class))->toBeFalse()
        ->and(Gate::forUser($member)->allows('record', [RewardFundingEntry::class, $programId]))->toBeFalse()
        ->and(Gate::forUser($member)->allows('reward-platform'))->toBeFalse();
});

it('authorizes benefit recall and expiry only for staff', function (): void {
    $member = User::factory()->create();
    $other = User::factory()->create();
    $staff = User::factory()->create();
    policyAssignAdmin($staff);

    $grant = new RewardBenefitGrant;
    $grant->forceFill([
        'recipient_type' => 'user',
        'recipient_id' => (string) $member->getKey(),
    ]);

    foreach (['recordRecall', 'expire'] as $ability) {
        expect(Gate::forUser($staff)->allows($ability, $grant))->toBeTrue()
            ->and(Gate::forUser($member)->allows($ability, $grant))->toBeFalse()
            ->and(Gate::forUser($other)->allows($ability, $grant))->toBeFalse();
    }
});

it('isolates global rewards finance privileges from scoped institution administrators', function (): void {
    [$program, , $actor, $staff, $award] = policySeed('policy-scope-isolation');
    $institution = Institution::factory()->create();
    addTestMember($institution, $actor, 'admin');

    Authz::withScope($institution, function () use ($actor, $program, $award): void {
        expect($actor->hasRole('admin'))->toBeTrue()
            ->and($actor->hasAnyGlobalRole(['super_admin', 'admin']))->toBeFalse()
            ->and(Gate::forUser($actor)->allows('create', RewardProgram::class))->toBeFalse()
            ->and(Gate::forUser($actor)->allows('update', $program))->toBeFalse()
            ->and(Gate::forUser($actor)->allows('view', $award))->toBeFalse()
            ->and(Gate::forUser($actor)->allows('approve', $award))->toBeFalse()
            ->and(Gate::forUser($actor)->allows('viewAny', RewardFundingEntry::class))->toBeFalse()
            ->and(Gate::forUser($actor)->allows('record', RewardFundingSource::class))->toBeFalse();
    }, $actor);

    Authz::withScope($institution, function () use ($staff, $program, $award): void {
        expect($staff->hasAnyGlobalRole(['admin']))->toBeTrue()
            ->and(Gate::forUser($staff)->allows('update', $program))->toBeTrue()
            ->and(Gate::forUser($staff)->allows('approve', $award))->toBeTrue()
            ->and(Gate::forUser($staff)->allows('viewAny', RewardFundingEntry::class))->toBeTrue();
    }, $staff);
});
