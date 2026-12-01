<?php

declare(strict_types=1);

use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Points\Actions\CreditRewardPointsAction;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use AIArmada\Rewards\Features\Points\Queries\RewardPointLedger;
use AIArmada\Rewards\Features\Programs\Actions\TransitionRewardProgramStatusAction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Rewards\Host\Support\RewardLedgerFixtures;

it('expires due point lots through the operator command, idempotently', function (): void {
    [$program] = RewardLedgerFixtures::seedVersionedProgram('expiry-proof', RewardProgramMode::Points);
    TransitionRewardProgramStatusAction::run((string) $program->getKey(), RewardProgramStatus::Ready);
    $program = TransitionRewardProgramStatusAction::run((string) $program->getKey(), RewardProgramStatus::Active);

    $member = User::factory()->create();
    $memberId = (string) $member->getKey();

    CreditRewardPointsAction::run(
        'user', $memberId, $program->family_key, 'pts', 100,
        CarbonImmutable::parse('2026-06-01T00:00:00Z'),
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        null, (string) $program->getKey(), 'seed:expiry-'.$memberId,
        'system', null, 'test-seed', CarbonImmutable::parse('2026-06-01T00:00:00Z'),
    );

    $exit = Artisan::call('rewards:expire-point-lots', ['--as-of' => '2026-06-16T00:00:00Z']);

    expect($exit)->toBe(0)
        ->and(RewardPointLot::query()->where('recipient_id', $memberId)->whereNotNull('expired_at')->count())->toBe(1);

    $buckets = RewardPointLedger::balancesFor('user', $memberId, (string) $program->family_key, 'pts', CarbonImmutable::parse('2026-06-16T00:00:00Z'));
    expect($buckets->available)->toBe(0);

    // Reruns converge: nothing left due.
    $again = Artisan::call('rewards:expire-point-lots', ['--as-of' => '2026-06-16T00:00:00Z']);

    expect($again)->toBe(0)
        ->and(Artisan::output())->toContain('0 lot movements');

    // Unexpired lots are untouched.
    CreditRewardPointsAction::run(
        'user', $memberId, $program->family_key, 'pts', 50,
        CarbonImmutable::parse('2026-06-10T00:00:00Z'),
        CarbonImmutable::parse('2026-12-01T00:00:00Z'),
        null, (string) $program->getKey(), 'seed:expiry-fresh-'.$memberId,
        'system', null, 'test-seed', CarbonImmutable::parse('2026-06-10T00:00:00Z'),
    );

    Artisan::call('rewards:expire-point-lots', ['--as-of' => '2026-06-16T00:00:00Z']);

    $kept = RewardPointLedger::balancesFor('user', $memberId, (string) $program->family_key, 'pts', CarbonImmutable::parse('2026-06-16T00:00:00Z'));
    expect($kept->available)->toBe(50);
});

it('refuses an unparseable expiry timestamp', function (): void {
    expect(Artisan::call('rewards:expire-point-lots', ['--as-of' => 'not-a-date']))->toBe(2);
});
