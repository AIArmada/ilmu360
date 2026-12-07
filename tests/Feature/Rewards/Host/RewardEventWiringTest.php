<?php

declare(strict_types=1);

use AIArmada\Affiliates\Events\AffiliateConversionFraudConfirmed;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Fraud\Api\FraudReviewApi;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalReference;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalStatus;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Enrollment\Actions\EnrollRewardMemberAction;
use AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs\EvaluateRewardEntitlementJob;
use AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs\RecheckRewardAwardsJob;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Programs\Actions\TransitionRewardProgramStatusAction;
use App\Features\Rewards\EntryPoints\Listeners\QueueConfirmedShareFraudRecheck;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Models\ShareOutcomeCorrection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Rewards\Host\Support\RewardHostFixtures;
use Tests\Feature\Rewards\Host\Support\RewardLedgerFixtures;

/**
 * @return array{0: mixed, 1: mixed}
 */
function rewireEnrolledRecognition(string $prefix, User $member): array
{
    [$program, $version] = RewardLedgerFixtures::seedVersionedProgram($prefix, RewardProgramMode::Recognition);

    TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Ready);
    TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Active);

    EnrollRewardMemberAction::run(
        (string) $program->getKey(), 'user', (string) $member->getKey(), (string) $version->getKey(),
        'member-portal', CarbonImmutable::parse('2026-06-10T00:00:00Z'),
    );

    return [$program->refresh(), $version];
}

it('dispatches evaluation when a receipt commits', function (): void {
    Queue::fake();

    $sharer = User::factory()->create();
    $actor = User::factory()->create();
    rewireEnrolledRecognition('rewire-trigger', $sharer);

    $key = ShareOutcomeBusinessKey::signup((string) $actor->getKey());

    DB::transaction(function () use ($key, $actor, $sharer): void {
        RewardHostFixtures::receipt($key, 'user:'.$actor->getKey(), [
            'attribution_id' => (string) Str::uuid(),
            'outcome_type' => 'signup',
            'occurred_at' => CarbonImmutable::now('UTC')->subMinutes(5),
        ]);
        RewardHostFixtures::conversion($key, [
            'sharer_user_id' => (string) $sharer->getKey(),
            'actor_user_id' => (string) $actor->getKey(),
            'occurred_at' => CarbonImmutable::now('UTC')->subMinutes(5),
        ]);
    });

    Queue::assertPushed(EvaluateRewardEntitlementJob::class, fn (EvaluateRewardEntitlementJob $job): bool => $job->businessKey === $key);
});

it('awards an enrolled sharer from the committed fact', function (): void {
    $sharer = User::factory()->create();
    $actor = User::factory()->create();
    [$program] = rewireEnrolledRecognition('rewire-award', $sharer);

    $key = ShareOutcomeBusinessKey::signup((string) $actor->getKey());
    RewardHostFixtures::receipt($key, 'user:'.$actor->getKey(), [
        'attribution_id' => (string) Str::uuid(),
        'outcome_type' => 'signup',
        'occurred_at' => CarbonImmutable::now('UTC')->subMinutes(5),
    ]);
    RewardHostFixtures::conversion($key, [
        'sharer_user_id' => (string) $sharer->getKey(),
        'actor_user_id' => (string) $actor->getKey(),
        'occurred_at' => CarbonImmutable::now('UTC')->subMinutes(5),
    ]);

    EvaluateRewardEntitlementJob::dispatchSync($key);

    $award = RewardAward::query()
        ->where('program_id', $program->getKey())
        ->where('source_business_key', $key)
        ->where('component', RewardComponent::Recognition->value)
        ->firstOrFail();

    expect((string) $award->recipient_id)->toBe((string) $sharer->getKey())
        ->and($award->status)->toBe(RewardAwardStatus::Approved);
});

it('dispatches award recheck when a correction commits', function (): void {
    Queue::fake();

    $actor = User::factory()->create();
    $key = ShareOutcomeBusinessKey::signup((string) $actor->getKey());
    $conversion = RewardHostFixtures::conversion($key, ['actor_user_id' => (string) $actor->getKey()]);

    ShareOutcomeCorrection::query()->create([
        'conversion_id' => (string) $conversion->getKey(),
        'business_key' => $key,
        'reason' => 'cancelled',
        'actor_type' => 'user',
        'actor_id' => (string) $actor->getKey(),
        'occurred_at' => CarbonImmutable::now('UTC'),
    ]);

    Queue::assertPushed(RecheckRewardAwardsJob::class, fn (RecheckRewardAwardsJob $job): bool => $job->businessKey === $key);
});

it('reverses an approved award when its source is corrected', function (): void {
    $sharer = User::factory()->create();
    $actor = User::factory()->create();
    [$program] = rewireEnrolledRecognition('rewire-recheck', $sharer);

    $key = ShareOutcomeBusinessKey::signup((string) $actor->getKey());
    RewardHostFixtures::receipt($key, 'user:'.$actor->getKey(), [
        'attribution_id' => (string) Str::uuid(),
        'outcome_type' => 'signup',
        'occurred_at' => CarbonImmutable::now('UTC')->subMinutes(5),
    ]);
    $conversion = RewardHostFixtures::conversion($key, [
        'sharer_user_id' => (string) $sharer->getKey(),
        'actor_user_id' => (string) $actor->getKey(),
        'occurred_at' => CarbonImmutable::now('UTC')->subMinutes(5),
    ]);

    EvaluateRewardEntitlementJob::dispatchSync($key);

    $awardId = RewardAward::query()
        ->where('program_id', $program->getKey())
        ->where('source_business_key', $key)
        ->valueOrFail('id');

    ShareOutcomeCorrection::query()->create([
        'conversion_id' => (string) $conversion->getKey(),
        'business_key' => $key,
        'reason' => 'cancelled',
        'actor_type' => 'user',
        'actor_id' => (string) $actor->getKey(),
        'occurred_at' => CarbonImmutable::now('UTC'),
    ]);

    RecheckRewardAwardsJob::dispatchSync($key);

    expect(RewardAward::query()->whereKey($awardId)->value('status'))->toBe(RewardAwardStatus::Reversed);
});

it('dispatches claimed-history evaluation on claim', function (): void {
    Queue::fake();

    $claimant = User::factory()->create(['email' => 'rewire-claimant@example.test']);
    rewireEnrolledRecognition('rewire-claim', $claimant);

    $response = test()->getJson(route('share.payload', [
        'url' => route('events.index'),
        'text' => 'Share this page',
        'title' => 'Shared Page',
    ]));
    $response->assertOk();
    $payload = $response->json();
    $link = AffiliateLink::query()->where('custom_slug', $payload['tracking_token'])->firstOrFail();
    $guestAffiliateId = (string) $link->affiliate_id;

    $actor = User::factory()->create(['email' => 'rewire-actor@example.test']);
    $key = ShareOutcomeBusinessKey::signup((string) $actor->getKey());

    $attribution = AffiliateAttribution::query()->create([
        'affiliate_id' => $guestAffiliateId,
        'affiliate_code' => 'GUEST-'.Str::upper(Str::random(8)),
        'cookie_value' => 'rewire-'.(Str::uuid()),
    ]);

    RewardHostFixtures::receipt($key, 'user:'.$actor->getKey(), [
        'attribution_id' => (string) $attribution->getKey(),
        'outcome_type' => 'signup',
        'occurred_at' => CarbonImmutable::now('UTC')->subMinutes(5),
    ]);
    RewardHostFixtures::conversion($key, [
        'affiliate_id' => $guestAffiliateId,
        'sharer_user_id' => null,
        'actor_user_id' => (string) $actor->getKey(),
        'occurred_at' => CarbonImmutable::now('UTC')->subMinutes(5),
    ]);

    $claim = test()->actingAs($claimant)
        ->withCredentials()
        ->withCookie('i360_guest_claim', $payload['guest_claim_capability'])
        ->post(route('share.claim.store'), ['confirm' => true]);

    $claim->assertRedirect(route('share.claim.show'));
    $claim->assertSessionHas('share_claim_status', 'claimed');

    Queue::assertPushed(EvaluateRewardEntitlementJob::class, fn (EvaluateRewardEntitlementJob $job): bool => $job->businessKey === $key);
});

it('awards the claimant for proven guest sharer history', function (): void {
    $claimant = User::factory()->create();
    $actor = User::factory()->create();
    [$program] = rewireEnrolledRecognition('rewire-claimed', $claimant);

    $guestAffiliateId = (string) RewardHostFixtures::guestAffiliate()->getKey();
    $key = ShareOutcomeBusinessKey::signup((string) $actor->getKey());
    RewardHostFixtures::receipt($key, 'user:'.$actor->getKey(), [
        'attribution_id' => (string) Str::uuid(),
        'outcome_type' => 'signup',
        'occurred_at' => CarbonImmutable::now('UTC')->subMinutes(5),
    ]);
    RewardHostFixtures::conversion($key, [
        'affiliate_id' => $guestAffiliateId,
        'sharer_user_id' => null,
        'actor_user_id' => (string) $actor->getKey(),
        'occurred_at' => CarbonImmutable::now('UTC')->subMinutes(5),
    ]);
    AffiliateClaim::query()->create([
        'affiliate_id' => $guestAffiliateId,
        'claimant_type' => (new User)->getMorphClass(),
        'claimant_id' => (string) $claimant->getKey(),
        'capability_verifier_hash' => hash('sha256', 'rewire-claimed-test'),
        'status' => 'active',
        'claimed_at' => CarbonImmutable::now('UTC'),
    ]);

    EvaluateRewardEntitlementJob::dispatchSync($key);

    $award = RewardAward::query()
        ->where('program_id', $program->getKey())
        ->where('source_business_key', $key)
        ->where('component', RewardComponent::Recognition->value)
        ->firstOrFail();

    expect((string) $award->recipient_id)->toBe((string) $claimant->getKey());
});

it('dispatches a committed confirmed fraud recheck only for the exact frozen share receipt', function (): void {
    Queue::fake();

    $actor = User::factory()->create();
    $claimant = User::factory()->create();
    [$program] = rewireEnrolledRecognition('rewire-fraud', $claimant);
    $affiliate = RewardHostFixtures::guestAffiliate();
    AffiliateClaim::query()->create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'claimant_type' => $claimant->getMorphClass(),
        'claimant_id' => (string) $claimant->getKey(),
        'capability_verifier_hash' => hash('sha256', 'rewire-fraud-claim'),
        'status' => 'active',
        'claimed_at' => CarbonImmutable::now('UTC'),
    ]);
    $key = ShareOutcomeBusinessKey::signup((string) $actor->getKey());
    $attribution = AffiliateAttribution::query()->create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'cookie_value' => 'rewire-fraud-'.Str::uuid(),
    ]);
    $attributionId = (string) $attribution->getKey();

    RewardHostFixtures::receipt($key, 'user:'.$actor->getKey(), [
        'attribution_id' => $attributionId,
        'outcome_type' => 'signup',
    ]);
    $conversion = RewardHostFixtures::conversion($key, [
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'affiliate_attribution_id' => $attributionId,
        'external_reference' => $key,
        'actor_user_id' => (string) $actor->getKey(),
    ]);
    OwnerContext::withOwner(null, function () use ($key): void {
        app()->call([new EvaluateRewardEntitlementJob($key, systemEnumeration: true), 'handle']);
    });

    $award = RewardAward::query()->where('program_id', $program->getKey())->where('source_business_key', $key)->sole();
    expect($award->status)->toBe(RewardAwardStatus::Approved)
        ->and((string) $award->recipient_id)->toBe((string) $claimant->getKey());

    $signal = AffiliateFraudSignal::query()->create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'conversion_id' => (string) $conversion->getKey(),
        'rule_code' => 'REWARD-BRIDGE',
        'risk_points' => 80,
        'severity' => 'high',
        'description' => 'Review fixture',
        'status' => FraudSignalStatus::Detected,
        'detected_at' => now(),
    ]);

    $listener = app(QueueConfirmedShareFraudRecheck::class);
    $listener->handle(new AffiliateConversionFraudConfirmed(
        new FraudSignalReference((string) $signal->getKey(), (string) $affiliate->getKey(), (string) $conversion->getKey(), null),
        $affiliate->lifecycleReference(),
        (string) Str::uuid(),
        hash('sha256', $key),
        $key,
    ));

    Queue::assertNotPushed(RecheckRewardAwardsJob::class);

    app(FraudReviewApi::class)->execute((string) $signal->getKey(), FraudSignalStatus::Dismissed, (string) $actor->getKey());
    Queue::assertNotPushed(RecheckRewardAwardsJob::class);

    expect(fn () => DB::transaction(function () use ($signal, $actor): void {
        app(FraudReviewApi::class)->execute((string) $signal->getKey(), FraudSignalStatus::Confirmed, (string) $actor->getKey());

        throw new RuntimeException('Roll back fraud review.');
    }))->toThrow(RuntimeException::class, 'Roll back fraud review.')
        ->and($signal->refresh()->status)->toBe(FraudSignalStatus::Dismissed);
    Queue::assertNotPushed(RecheckRewardAwardsJob::class);

    app(FraudReviewApi::class)->execute((string) $signal->getKey(), FraudSignalStatus::Confirmed, (string) $actor->getKey());

    Queue::assertPushed(RecheckRewardAwardsJob::class, fn (RecheckRewardAwardsJob $job): bool => $job->businessKey === $key && $job->systemEnumeration);

    OwnerContext::withOwner(null, function () use ($key, $award): void {
        $recheck = new RecheckRewardAwardsJob($key, systemEnumeration: true);
        app()->call($recheck->handle(...));
        expect($award->refresh()->status)->toBe(RewardAwardStatus::Reversed);

        $entries = $award->entries()->count();
        app()->call($recheck->handle(...));
        expect($award->entries()->count())->toBe($entries);
    });

    expect(RewardAward::query()->where('program_id', $program->getKey())->where('source_business_key', $key)->count())->toBe(1);
});
