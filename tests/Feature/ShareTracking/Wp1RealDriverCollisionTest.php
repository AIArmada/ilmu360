<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\ShareTracking\Wp1RealDriverHarness;
use Tests\Support\RealDriverFixture;
use Tests\TestCase;

function wp1RealCollisionCase(TestCase $testCase): void
{
    $database = RealDriverFixture::createWorkerDatabase('collision');
    $previous = RealDriverFixture::useWorkerDatabase($database, Wp1RealDriverHarness::WORKER_CONNECTION);

    try {
        Wp1RealDriverHarness::migrateWorkerDatabase();

        $service = app(AffiliatesShareTrackingService::class);
        $pageUrl = route('events.index');

        $victim = User::factory()->create(['email' => 'wp1-race-victim@example.test']);
        $squatterOwner = User::factory()->create(['email' => 'wp1-race-squatter@example.test']);
        $cleanUser = User::factory()->create(['email' => 'wp1-race-clean@example.test']);

        $service->createOrReuseLink($victim, $pageUrl, 'Majlis', 'web');

        $temporary = app(AffiliatesShareTrackingService::class)->findAffiliateForUser($victim);

        expect($temporary)->not->toBeNull();

        $canonicalCode = (string) $temporary->code;

        AffiliateLink::query()->where('affiliate_id', $temporary->id)->delete();
        Affiliate::query()->whereKey($temporary->id)->delete();

        expect(app(AffiliatesShareTrackingService::class)->findAffiliateForUser($victim))->toBeNull();

        $squatter = new Affiliate([
            'code' => $canonicalCode,
            'name' => 'Squatter Commercial Account',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage->value,
            'commission_rate' => 1500,
            'currency' => 'MYR',
            'metadata' => ['commercial_account' => true],
            'activated_at' => now(),
        ]);
        $squatter->assignOwner($squatterOwner);
        $squatter->save();

        $squatterBefore = $squatter->fresh()->getAttributes();
        $failure = null;

        DB::transaction(function () use ($service, $victim, $cleanUser, $pageUrl, $canonicalCode, &$failure): void {
            try {
                $service->createOrReuseLink($victim, $pageUrl, 'Majlis', 'web');
            } catch (InvalidArgumentException $exception) {
                $failure = $exception->getMessage();
            }

            expect(Affiliate::query()->where('code', $canonicalCode)->exists())->toBeTrue();

            $cleanLink = $service->createOrReuseLink($cleanUser, $pageUrl, 'Majlis', 'web');

            expect($cleanLink->id)->not->toBeEmpty();
        });

        expect($failure)->toBe('The requested affiliate identity collides with an unrelated profile.')
            ->and(app(AffiliatesShareTrackingService::class)->findAffiliateForUser($victim))->toBeNull();

        expect(Affiliate::query()
            ->where('owner_type', $victim->getMorphClass())
            ->where('owner_id', $victim->getKey())
            ->count())->toBe(0);

        $squatter->refresh();

        expect($squatter->getAttributes())->toBe($squatterBefore);

        $cleanProfile = app(AffiliatesShareTrackingService::class)->findAffiliateForUser($cleanUser);

        expect($cleanProfile)->not->toBeNull()
            ->and(ShareTrackingProfile::isMarkedMemberForOwner(
                $cleanProfile,
                $cleanUser->getMorphClass(),
                (string) $cleanUser->getKey(),
            ))->toBeTrue();
    } finally {
        RealDriverFixture::restoreDatabase($previous, Wp1RealDriverHarness::WORKER_CONNECTION);
        RealDriverFixture::dropDatabase($database);
    }
}

function wp1RealRaceCase(TestCase $testCase): void
{
    $database = RealDriverFixture::createWorkerDatabase('race');
    $previous = RealDriverFixture::useWorkerDatabase($database, Wp1RealDriverHarness::WORKER_CONNECTION);

    try {
        Wp1RealDriverHarness::migrateWorkerDatabase();

        $user = User::factory()->create(['email' => 'wp1-race-contended@example.test']);
        $pageUrl = route('events.index');

        [$first, $second] = Wp1RealDriverHarness::runLinkCreationRace([
            'database' => $database,
            'user_id' => (string) $user->getKey(),
            'url' => $pageUrl,
            'title' => 'Majlis',
            'app_url' => (string) config('app.url'),
        ]);

        expect((string) $first['link_id'])->toBe((string) $second['link_id']);

        $profiles = Affiliate::query()
            ->where('owner_type', $user->getMorphClass())
            ->where('owner_id', $user->getKey())
            ->get();

        expect($profiles)->toHaveCount(1);

        $winner = $profiles->first();

        expect(ShareTrackingProfile::isMarkedMemberForOwner(
            $winner,
            $user->getMorphClass(),
            (string) $user->getKey(),
        ))->toBeTrue()
            ->and(AffiliateLink::query()->where('affiliate_id', $winner->id)->count())->toBe(1)
            ->and((string) AffiliateLink::query()->where('affiliate_id', $winner->id)->value('id'))
            ->toBe((string) $first['link_id']);
    } finally {
        RealDriverFixture::restoreDatabase($previous, Wp1RealDriverHarness::WORKER_CONNECTION);
        RealDriverFixture::dropDatabase($database);
    }
}

it('survives a commercial code collision inside a caller transaction on isolated PostgreSQL', function (): void {
    wp1RealCollisionCase($this);
});

it('elects one canonical profile for concurrent creators on isolated PostgreSQL', function (): void {
    wp1RealRaceCase($this);
});
