<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateCredential;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateOwnershipCapability;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Links\Models\Link;
use App\Features\ShareTracking\Api\GuestShareClaims;
use App\Features\ShareTracking\Api\ShareGuestClaimResult;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Models\User;
use App\Shared\ShareTracking\ShareRequestContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\ShareTracking\Wp1RealDriverHarness;
use Tests\Feature\ShareTracking\Wp2RealDriverHarness;
use Tests\Feature\ShareTracking\Wp3RealDriverHarness;
use Tests\Support\RealDriverFixture;
use Tests\TestCase;

/**
 * @return array{0: string, 1: string}
 */
function wp3RaceWorker(string $test): array
{
    [$database, $previous] = Wp2RealDriverHarness::createMigratedWorkerDatabase($test, namePrefix: 'wp3_');

    try {
        Wp3RealDriverHarness::assertWorkerSchema([
            'users',
            'affiliate_affiliates',
            'affiliate_links',
            'tracked_links',
            'contact_methods',
            'affiliate_credentials',
            'affiliate_ownership_capabilities',
            'affiliate_claims',
        ]);
    } catch (Throwable $exception) {
        RealDriverFixture::restoreDatabase($previous, Wp1RealDriverHarness::WORKER_CONNECTION);
        RealDriverFixture::dropDatabase($database);

        throw $exception;
    }

    return [$database, $previous];
}

function wp3RaceTeardown(string $database, string $previous): void
{
    RealDriverFixture::restoreDatabase($previous, Wp1RealDriverHarness::WORKER_CONNECTION);
    RealDriverFixture::dropDatabase($database);
}

function wp3ClaimRaceCase(TestCase $testCase): void
{
    [$database, $previous] = wp3RaceWorker('claim');

    try {
        $claimantA = User::factory()->create(['email' => 'wp3-race-a@example.test']);
        $claimantB = User::factory()->create(['email' => 'wp3-race-b@example.test']);

        $payload = app(AffiliatesShareTrackingService::class)->sharePayload(
            null,
            route('events.index'),
            'Majlis',
            'Majlis',
            'web',
            ShareRequestContext::fromRequest(Request::create(route('events.index'), 'GET')));

        $capability = (string) ($payload['guest_claim_capability'] ?? '');

        expect($capability)->toMatch('/^[0-9a-f]{64}$/');

        $guestAffiliateId = (string) AffiliateLink::query()
            ->where('custom_slug', (string) $payload['tracking_token'])
            ->value('affiliate_id');

        [$first, $second] = Wp3RealDriverHarness::runRace([
            'database' => $database,
            'app_url' => (string) config('app.url'),
            'mode' => 'claim',
            'payload' => [
                'capability' => $capability,
                'user_ids' => [(string) $claimantA->getKey(), (string) $claimantB->getKey()],
            ],
        ]);

        $results = [(string) $first['result'], (string) $second['result']];

        sort($results);

        expect($results)->toBe([
            ShareGuestClaimResult::Claimed->value,
            ShareGuestClaimResult::ClaimedByOther->value,
        ])
            ->and(AffiliateClaim::query()->where('affiliate_id', $guestAffiliateId)->count())->toBe(1);

        $claim = AffiliateClaim::query()->where('affiliate_id', $guestAffiliateId)->firstOrFail();
        $winnerId = (string) $first['result'] === ShareGuestClaimResult::Claimed->value
            ? (string) $claimantA->getKey()
            : (string) $claimantB->getKey();

        expect($claim->status)->toBe('active')
            ->and((string) $claim->claimant_id)->toBe($winnerId)
            ->and(AffiliateOwnershipCapability::query()->where('affiliate_id', $guestAffiliateId)->value('status'))
            ->toBe('consumed');

        $source = Affiliate::query()->whereKey($guestAffiliateId)->firstOrFail();
        $recipient = Affiliate::query()
            ->where('owner_type', $claimantA->getMorphClass())
            ->where('owner_id', $winnerId)
            ->firstOrFail();

        expect(ShareTrackingProfile::isMarkedGuest($source))->toBeTrue()
            ->and($source->owner)->toBeNull()
            ->and((string) $recipient->getKey())->not->toBe($guestAffiliateId);
    } finally {
        wp3RaceTeardown($database, $previous);
    }
}

function wp3SlugRaceCase(TestCase $testCase): void
{
    [$database, $previous] = wp3RaceWorker('slug');

    try {
        $sharer = User::factory()->create(['email' => 'wp3-race-sharer@example.test']);
        $pageUrl = route('events.index');

        [$first, $second] = Wp3RealDriverHarness::runRace([
            'database' => $database,
            'app_url' => (string) config('app.url'),
            'mode' => 'slug',
            'payload' => [
                'user_id' => (string) $sharer->getKey(),
                'url' => $pageUrl,
            ],
        ]);

        expect((string) $first['link_id'])->toBe((string) $second['link_id'])
            ->and((string) $first['token'])->toBe((string) $second['token'])
            ->and((string) $first['token'])->toMatch('/^[a-z0-9]{16}$/');

        $affiliate = Affiliate::query()
            ->where('owner_type', $sharer->getMorphClass())
            ->where('owner_id', $sharer->getKey())
            ->firstOrFail();

        $links = AffiliateLink::query()->where('affiliate_id', $affiliate->getKey())->get();

        expect($links)->toHaveCount(1)
            ->and(Link::query()->withoutOwnerScope()->count())->toBe(1)
            ->and(Link::query()->withoutOwnerScope()->value('slug'))->not->toBeNull();

        $other = app(AffiliatesShareTrackingService::class)->createOrReuseLink(
            $sharer,
            route('events.index', ['category' => 'fiqh']),
            'Majlis',
            'web'
        );

        $otherToken = AffiliateLink::query()->whereKey($other->id)->value('custom_slug');

        expect((string) $otherToken)->toMatch('/^[a-z0-9]{16}$/')
            ->and((string) $otherToken)->not->toBe((string) $first['token'])
            ->and(Link::query()->withoutOwnerScope()->count())->toBe(2)
            ->and(Link::query()->withoutOwnerScope()->distinct()->count('slug'))->toBe(2);
    } finally {
        wp3RaceTeardown($database, $previous);
    }
}

function wp3SlugForcedRaceCase(TestCase $testCase): void
{
    [$database, $previous] = wp3RaceWorker('slugforced');

    try {
        $sharer = User::factory()->create(['email' => 'wp3-forced-sharer@example.test']);
        $pageUrl = route('events.index');
        $raceUrl = route('events.index', ['category' => 'fiqh']);

        app(AffiliatesShareTrackingService::class)->createOrReuseLink($sharer, $pageUrl, 'Majlis', 'web');

        $affiliate = Affiliate::query()
            ->where('owner_type', $sharer->getMorphClass())
            ->where('owner_id', $sharer->getKey())
            ->firstOrFail();

        expect(AffiliateLink::query()->where('affiliate_id', $affiliate->getKey())->count())->toBe(1);

        DB::beginTransaction();

        try {
            OwnerContext::withOwner($sharer, static function () use ($affiliate, $sharer): void {
                User::query()->whereKey($sharer->getKey())->lockForUpdate()->firstOrFail();
                Affiliate::query()->whereKey($affiliate->getKey())->lockForUpdate()->firstOrFail();
            });

            [$commit, $worker] = Wp3RealDriverHarness::runForcedSolo([
                'database' => $database,
                'app_url' => (string) config('app.url'),
                'mode' => 'slug_solo',
                'payload' => [
                    'user_id' => (string) $sharer->getKey(),
                    'url' => $raceUrl,
                ],
            ], static function () use ($sharer, $raceUrl): array {
                $link = app(AffiliatesShareTrackingService::class)->createOrReuseLink($sharer, $raceUrl, 'Majlis', 'web');

                $commitStartedAt = microtime(true);

                DB::commit();

                return [
                    'link_id' => $link->id,
                    'commit_started_at' => $commitStartedAt,
                    'committed_at' => microtime(true),
                ];
            });
        } catch (Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            throw $exception;
        }

        expect((string) $worker['link_id'])->toBe((string) $commit['link_id'])
            ->and((string) $worker['token'])->toMatch('/^[a-z0-9]{16}$/');

        expect($worker['attempted_at'])->toBeLessThan($commit['committed_at'])
            ->and($worker['returned_at'])->toBeGreaterThan($commit['commit_started_at'])
            ->and($worker['returned_at'] - $worker['attempted_at'])->toBeGreaterThan(1.0);

        $converged = AffiliateLink::query()->whereKey($commit['link_id'])->firstOrFail();

        expect(AffiliateLink::query()
            ->where('affiliate_id', $affiliate->getKey())
            ->where('destination_url', $converged->destination_url)
            ->count())->toBe(1)
            ->and((string) $worker['token'])->toBe((string) $converged->custom_slug)
            ->and(Link::query()->withoutOwnerScope()->where('subject_id', $converged->getKey())->count())->toBe(1)
            ->and((string) $worker['url'])->toBe(app(AffiliatesShareTrackingService::class)->shortUrlForLink($converged))
            ->and((string) $worker['url'])->toContain('/k/');

        $managedBefore = Link::query()->withoutOwnerScope()->count();
        $converged->update(['deactivated_at' => now()]);

        expect(fn () => app(AffiliatesShareTrackingService::class)->createOrReuseLink($sharer, $raceUrl, 'Majlis', 'web'))
            ->toThrow(InvalidArgumentException::class)
            ->and(AffiliateLink::query()->where('affiliate_id', $affiliate->getKey())->count())->toBe(2)
            ->and(Link::query()->withoutOwnerScope()->count())->toBe($managedBefore);
    } finally {
        wp3RaceTeardown($database, $previous);
    }
}

function wp3GuestSlugForcedRaceCase(TestCase $testCase): void
{
    [$database, $previous] = wp3RaceWorker('guestforced');

    try {
        $pageUrl = route('events.index');
        $raceUrl = route('events.index', ['category' => 'fiqh']);

        $issued = app(AffiliatesShareTrackingService::class)->sharePayload(
            null,
            $pageUrl,
            'Majlis',
            'Majlis',
            'web',
            ShareRequestContext::fromRequest(Request::create($pageUrl, 'GET')));

        $credential = (string) $issued['guest_credential'];
        $affiliateId = (string) AffiliateLink::query()->where('custom_slug', (string) $issued['tracking_token'])->value('affiliate_id');

        expect($credential)->toMatch('/^[0-9a-f]{64}$/');

        $requestForRace = static function () use ($raceUrl, $credential): Request {
            $request = Request::create($raceUrl, 'GET');
            $request->headers->set('X-Guest-Credential', $credential);

            return $request;
        };

        DB::beginTransaction();

        try {
            OwnerContext::withOwner(null, static function () use ($affiliateId): void {
                Affiliate::query()->whereKey($affiliateId)->lockForUpdate()->firstOrFail();
            });

            [$commit, $worker] = Wp3RealDriverHarness::runForcedSolo([
                'database' => $database,
                'app_url' => (string) config('app.url'),
                'mode' => 'guest_slug_solo',
                'payload' => [
                    'credential' => $credential,
                    'url' => $raceUrl,
                ],
            ], static function () use ($raceUrl, $requestForRace): array {
                $result = app(AffiliatesShareTrackingService::class)->sharePayload(
                    null,
                    $raceUrl,
                    'Majlis',
                    'Majlis',
                    'web',
                    ShareRequestContext::fromRequest($requestForRace()));

                $commitStartedAt = microtime(true);

                DB::commit();

                return [
                    'token' => (string) $result['tracking_token'],
                    'url' => (string) $result['url'],
                    'reissued' => ($result['guest_credential'] ?? null) !== null,
                    'commit_started_at' => $commitStartedAt,
                    'committed_at' => microtime(true),
                ];
            });
        } catch (Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            throw $exception;
        }

        expect((string) $worker['token'])->toBe((string) $commit['token'])
            ->and((string) $worker['token'])->toMatch('/^[a-z0-9]{16}$/')
            ->and((string) $worker['url'])->toBe((string) $commit['url'])
            ->and($worker['reissued_credential'])->toBeNull()
            ->and($worker['reissued_capability'])->toBeNull()
            ->and($commit['reissued'])->toBeFalse()
            ->and($worker['attempted_at'])->toBeLessThan($commit['committed_at'])
            ->and($worker['returned_at'])->toBeGreaterThan($commit['commit_started_at'])
            ->and($worker['returned_at'] - $worker['attempted_at'])->toBeGreaterThan(1.0);

        $converged = AffiliateLink::query()->where('custom_slug', $commit['token'])->firstOrFail();

        expect((string) $converged->affiliate_id)->toBe($affiliateId)
            ->and(AffiliateLink::query()
                ->where('affiliate_id', $affiliateId)
                ->where('destination_url', $converged->destination_url)
                ->count())->toBe(1)
            ->and(Link::query()->withoutOwnerScope()->where('subject_id', $converged->getKey())->count())->toBe(1);

        $managedBefore = Link::query()->withoutOwnerScope()->count();
        $converged->update(['deactivated_at' => now()]);

        expect(fn () => app(AffiliatesShareTrackingService::class)->sharePayload(
            null,
            $raceUrl,
            'Majlis',
            'Majlis',
            'web',
            ShareRequestContext::fromRequest($requestForRace())))->toThrow(InvalidArgumentException::class)
            ->and(AffiliateLink::query()->where('affiliate_id', $affiliateId)->count())->toBe(2)
            ->and(Link::query()->withoutOwnerScope()->count())->toBe($managedBefore);
    } finally {
        wp3RaceTeardown($database, $previous);
    }
}

/**
 * @return array{0: string, 1: string}
 */
function wp3DeleteRaceWorker(string $test): array
{
    [$database, $previous] = wp3RaceWorker($test);

    Wp3RealDriverHarness::assertWorkerSchema([
        'affiliate_payouts',
        'affiliate_daily_stats',
        'affiliate_payout_methods',
        'affiliate_payout_holds',
        'social_profiles',
        'audits',
        'deleted_models',
        'socialite',
        'personal_access_tokens',
        'sessions',
        'oauth_auth_codes',
        'oauth_access_tokens',
        'oauth_refresh_tokens',
        'oauth_device_codes',
        'institution_members',
        'person_members',
        'reference_members',
        'event_members',
        'institutions',
        'persons',
        'references',
        'contribution_requests',
        'reports',
        'saved_searches',
        'ai_usage_logs',
        'donation_channels',
        'venues',
        'events',
        'event_registrations',
        'event_attendances',
        'event_submissions',
        'membership_applications',
        'moderation_actions',
        'affiliations',
    ]);

    return [$database, $previous];
}

function wp3DeleteBeforeClaimRaceCase(TestCase $testCase): void
{
    [$database, $previous] = wp3DeleteRaceWorker('deleteseal');

    try {
        $claimant = User::factory()->create(['email' => 'wp3-victim@example.test']);

        $payload = app(AffiliatesShareTrackingService::class)->sharePayload(
            null,
            route('events.index'),
            'Majlis',
            'Majlis',
            'web',
            ShareRequestContext::fromRequest(Request::create(route('events.index'), 'GET')));

        $capability = (string) $payload['guest_claim_capability'];
        $guestAffiliateId = (string) AffiliateLink::query()
            ->where('custom_slug', (string) $payload['tracking_token'])
            ->value('affiliate_id');

        DB::beginTransaction();

        try {
            User::query()->whereKey($claimant->getKey())->firstOrFail()->delete();

            [$commit, $worker] = Wp3RealDriverHarness::runForcedSolo([
                'database' => $database,
                'app_url' => (string) config('app.url'),
                'mode' => 'claim_solo',
                'payload' => [
                    'capability' => $capability,
                    'user_id' => (string) $claimant->getKey(),
                ],
            ], static function (): array {
                $commitStartedAt = microtime(true);

                DB::commit();

                return ['commit_started_at' => $commitStartedAt, 'committed_at' => microtime(true)];
            });
        } catch (Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            throw $exception;
        }

        expect($worker['attempted_at'])->toBeLessThan($commit['committed_at'])
            ->and($worker['returned_at'])->toBeGreaterThan($commit['commit_started_at'])
            ->and($worker['returned_at'] - $worker['attempted_at'])->toBeGreaterThan(1.0);

        expect((string) $worker['result'])->toBe(ShareGuestClaimResult::ExpiredOrInvalid->value)
            ->and(User::query()->whereKey($claimant->getKey())->exists())->toBeFalse()
            ->and(AffiliateClaim::query()->where('affiliate_id', $guestAffiliateId)->exists())->toBeFalse()
            ->and(AffiliateOwnershipCapability::query()->where('affiliate_id', $guestAffiliateId)->value('status'))
            ->toBe('active');

        $source = Affiliate::query()->whereKey($guestAffiliateId)->firstOrFail();

        expect(ShareTrackingProfile::isMarkedGuest($source))->toBeTrue()
            ->and($source->owner)->toBeNull();
    } finally {
        wp3RaceTeardown($database, $previous);
    }
}

function wp3ClaimBeforeDeleteRaceCase(TestCase $testCase): void
{
    [$database, $previous] = wp3DeleteRaceWorker('claimsealdel');

    try {
        $claimant = User::factory()->create(['email' => 'wp3-victim-claimer@example.test']);

        $payload = app(AffiliatesShareTrackingService::class)->sharePayload(
            null,
            route('events.index'),
            'Majlis',
            'Majlis',
            'web',
            ShareRequestContext::fromRequest(Request::create(route('events.index'), 'GET')));

        $capability = (string) $payload['guest_claim_capability'];
        $guestAffiliateId = (string) AffiliateLink::query()
            ->where('custom_slug', (string) $payload['tracking_token'])
            ->value('affiliate_id');

        DB::beginTransaction();

        try {
            User::query()->whereKey($claimant->getKey())->lockForUpdate()->firstOrFail();

            [$commit, $worker] = Wp3RealDriverHarness::runForcedSolo([
                'database' => $database,
                'app_url' => (string) config('app.url'),
                'mode' => 'delete_solo',
                'payload' => [
                    'user_id' => (string) $claimant->getKey(),
                ],
            ], static function () use ($claimant, $capability): array {
                $result = app(GuestShareClaims::class)->claim((string) $claimant->getKey(), $claimant->getMorphClass(), $capability, true);

                $commitStartedAt = microtime(true);

                DB::commit();

                return [
                    'result' => $result->value,
                    'commit_started_at' => $commitStartedAt,
                    'committed_at' => microtime(true),
                ];
            });
        } catch (Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            throw $exception;
        }

        expect($commit['result'])->toBe(ShareGuestClaimResult::Claimed->value);

        expect($worker['attempted_at'])->toBeLessThan($commit['committed_at'])
            ->and($worker['returned_at'])->toBeGreaterThan($commit['commit_started_at'])
            ->and($worker['returned_at'] - $worker['attempted_at'])->toBeGreaterThan(1.0);

        expect($worker['deleted'])->toBeTrue()
            ->and(User::query()->whereKey($claimant->getKey())->exists())->toBeFalse();

        $claim = AffiliateClaim::query()->where('affiliate_id', $guestAffiliateId)->firstOrFail();

        expect($claim->status)->toBe('revoked')
            ->and($claim->revoked_at)->not->toBeNull()
            ->and((string) $claim->claimant_id)->toBe((string) $claimant->getKey())
            ->and(AffiliateOwnershipCapability::query()->where('affiliate_id', $guestAffiliateId)->value('status'))
            ->toBe('consumed')
            ->and(AffiliateCredential::query()->where('affiliate_id', $guestAffiliateId)->value('status'))
            ->toBe('revoked');

        $guestLinks = AffiliateLink::query()->where('affiliate_id', $guestAffiliateId)->get();

        expect($guestLinks->count())->toBeGreaterThanOrEqual(1);

        foreach ($guestLinks as $guestLink) {
            expect($guestLink->deactivated_at)->not->toBeNull();
        }

        $source = Affiliate::query()->whereKey($guestAffiliateId)->firstOrFail();

        expect(ShareTrackingProfile::isMarkedGuest($source))->toBeTrue()
            ->and($source->owner)->toBeNull();
    } finally {
        wp3RaceTeardown($database, $previous);
    }
}

function wp3DeletePreservesObligationsCase(TestCase $testCase): void
{
    [$database, $previous] = wp3DeleteRaceWorker('deleteowes');

    try {
        $claimant = User::factory()->create(['email' => 'wp3-victim-owes@example.test']);

        $payload = app(AffiliatesShareTrackingService::class)->sharePayload(
            null,
            route('events.index'),
            'Majlis',
            'Majlis',
            'web',
            ShareRequestContext::fromRequest(Request::create(route('events.index'), 'GET')));

        $guestAffiliateId = (string) AffiliateLink::query()
            ->where('custom_slug', (string) $payload['tracking_token'])
            ->value('affiliate_id');

        expect(app(GuestShareClaims::class)->claim((string) $claimant->getKey(), $claimant->getMorphClass(), (string) $payload['guest_claim_capability'],
            true
        ))->toBe(ShareGuestClaimResult::Claimed);

        $recipient = Affiliate::query()
            ->where('owner_type', $claimant->getMorphClass())
            ->where('owner_id', $claimant->getKey())
            ->firstOrFail();

        expect((string) $recipient->getKey())->not->toBe($guestAffiliateId);

        AffiliateBalance::query()->create([
            'affiliate_id' => $recipient->getKey(),
            'currency' => 'MYR',
            'holding_minor' => 150,
            'minimum_payout_minor' => 0,
        ]);

        $guestLink = AffiliateLink::query()->where('custom_slug', (string) $payload['tracking_token'])->firstOrFail();
        $guestSlug = (string) $guestLink->trackedLink()->firstOrFail()->slug;

        User::query()->whereKey($claimant->getKey())->firstOrFail()->delete();

        expect(User::query()->whereKey($claimant->getKey())->exists())->toBeFalse()
            ->and(AffiliateClaim::query()->where('affiliate_id', $guestAffiliateId)->value('status'))
            ->toBe('revoked')
            ->and($guestLink->fresh()->deactivated_at)->not->toBeNull()
            ->and(Link::query()->withoutOwnerScope()->where('slug', $guestSlug)->exists())->toBeTrue()
            ->and(AffiliateLink::query()->whereKey($guestLink->getKey())->exists())->toBeTrue();

        $retained = Affiliate::query()->whereKey($recipient->getKey())->firstOrFail();
        $balance = AffiliateBalance::query()
            ->where('affiliate_id', $recipient->getKey())
            ->where('currency', 'MYR')
            ->firstOrFail();

        expect((int) $balance->holding_minor)->toBe(150)
            ->and(AffiliateClaim::query()->where('affiliate_id', $guestAffiliateId)->count())->toBe(1)
            ->and((string) $retained->owner_id)->toBe((string) $claimant->getKey());

        $source = Affiliate::query()->whereKey($guestAffiliateId)->firstOrFail();

        expect(ShareTrackingProfile::isMarkedGuest($source))->toBeTrue()
            ->and($source->owner)->toBeNull();
    } finally {
        wp3RaceTeardown($database, $previous);
    }
}

function wp3ClaimSealsRacingCreationCase(TestCase $testCase): void
{
    [$database, $previous] = wp3RaceWorker('claimseal');

    try {
        $claimant = User::factory()->create(['email' => 'wp3-seal-claimant@example.test']);
        $pageUrl = route('events.index');
        $raceUrl = route('events.index', ['category' => 'fiqh']);

        $issued = app(AffiliatesShareTrackingService::class)->sharePayload(
            null,
            $pageUrl,
            'Majlis',
            'Majlis',
            'web',
            ShareRequestContext::fromRequest(Request::create($pageUrl, 'GET')));

        $credential = (string) $issued['guest_credential'];
        $capability = (string) $issued['guest_claim_capability'];
        $originalToken = (string) $issued['tracking_token'];
        $guestAffiliateId = (string) AffiliateLink::query()
            ->where('custom_slug', $originalToken)
            ->value('affiliate_id');

        expect($credential)->toMatch('/^[0-9a-f]{64}$/')
            ->and($capability)->toMatch('/^[0-9a-f]{64}$/')
            ->and(AffiliateLink::query()->where('affiliate_id', $guestAffiliateId)->count())->toBe(1);

        DB::beginTransaction();

        try {
            OwnerContext::withOwner(null, static function () use ($guestAffiliateId): void {
                Affiliate::query()->whereKey($guestAffiliateId)->lockForUpdate()->firstOrFail();
            });

            [$commit, $worker] = Wp3RealDriverHarness::runForcedSolo([
                'database' => $database,
                'app_url' => (string) config('app.url'),
                'mode' => 'guest_slug_solo',
                'payload' => [
                    'credential' => $credential,
                    'url' => $raceUrl,
                ],
            ], static function () use ($claimant, $capability): array {
                $result = app(GuestShareClaims::class)->claim((string) $claimant->getKey(), $claimant->getMorphClass(), $capability, true);

                $commitStartedAt = microtime(true);

                DB::commit();

                return [
                    'result' => $result->value,
                    'commit_started_at' => $commitStartedAt,
                    'committed_at' => microtime(true),
                ];
            });
        } catch (Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            throw $exception;
        }

        expect($commit['result'])->toBe(ShareGuestClaimResult::Claimed->value);

        expect($worker['attempted_at'])->toBeLessThan($commit['committed_at'])
            ->and($worker['returned_at'])->toBeGreaterThan($commit['commit_started_at'])
            ->and($worker['returned_at'] - $worker['attempted_at'])->toBeGreaterThan(1.0);

        expect($worker['reissued_credential'])->toMatch('/^[0-9a-f]{64}$/')
            ->and($worker['reissued_capability'])->toMatch('/^[0-9a-f]{64}$/')
            ->and((string) $worker['reissued_credential'])->not->toBe($credential)
            ->and((string) $worker['reissued_capability'])->not->toBe($capability)
            ->and((string) $worker['token'])->toMatch('/^[a-z0-9]{16}$/');

        $workerAffiliateId = (string) AffiliateLink::query()
            ->where('custom_slug', (string) $worker['token'])
            ->value('affiliate_id');

        expect($workerAffiliateId)->not->toBe($guestAffiliateId)
            ->and(AffiliateLink::query()->where('affiliate_id', $guestAffiliateId)->count())->toBe(1)
            ->and(AffiliateLink::query()->where('affiliate_id', $workerAffiliateId)->count())->toBe(1);

        expect(AffiliateOwnershipCapability::query()->where('affiliate_id', $guestAffiliateId)->count())->toBe(1)
            ->and(AffiliateOwnershipCapability::query()->where('affiliate_id', $guestAffiliateId)->value('status'))
            ->toBe('consumed')
            ->and(AffiliateCredential::query()->where('affiliate_id', $guestAffiliateId)->value('status'))
            ->toBe('revoked')
            ->and(AffiliateClaim::query()->where('affiliate_id', $guestAffiliateId)->value('status'))
            ->toBe('active');

        expect(AffiliateOwnershipCapability::query()->where('affiliate_id', $workerAffiliateId)->count())->toBe(1)
            ->and(AffiliateOwnershipCapability::query()->where('affiliate_id', $workerAffiliateId)->value('status'))
            ->toBe('active')
            ->and(AffiliateClaim::query()->where('affiliate_id', $workerAffiliateId)->exists())->toBeFalse();

        $cookie = app(AffiliatesShareTrackingService::class)->captureRequest(
            ShareRequestContext::fromRequest(Wp2RealDriverHarness::landingRequest($pageUrl.'?share='.$originalToken)));

        expect($cookie)->toBeString()
            ->and($cookie)->not->toBe('')
            ->and(AffiliateAttribution::query()->where('affiliate_id', $guestAffiliateId)->count())->toBe(1);
    } finally {
        wp3RaceTeardown($database, $previous);
    }
}

function wp3CreationBeforeClaimRaceCase(TestCase $testCase): void
{
    [$database, $previous] = wp3RaceWorker('createseal');

    try {
        $claimant = User::factory()->create(['email' => 'wp3-seal-creator@example.test']);
        $pageUrl = route('events.index');
        $raceUrl = route('events.index', ['category' => 'fiqh']);

        $issued = app(AffiliatesShareTrackingService::class)->sharePayload(
            null,
            $pageUrl,
            'Majlis',
            'Majlis',
            'web',
            ShareRequestContext::fromRequest(Request::create($pageUrl, 'GET')));

        $credential = (string) $issued['guest_credential'];
        $capability = (string) $issued['guest_claim_capability'];
        $guestAffiliateId = (string) AffiliateLink::query()
            ->where('custom_slug', (string) $issued['tracking_token'])
            ->value('affiliate_id');

        expect(AffiliateLink::query()->where('affiliate_id', $guestAffiliateId)->count())->toBe(1);

        DB::beginTransaction();

        try {
            User::query()->whereKey($claimant->getKey())->lockForUpdate()->firstOrFail();

            [$commit, $worker] = Wp3RealDriverHarness::runForcedSolo([
                'database' => $database,
                'app_url' => (string) config('app.url'),
                'mode' => 'claim_solo',
                'payload' => [
                    'capability' => $capability,
                    'user_id' => (string) $claimant->getKey(),
                ],
            ], static function () use ($raceUrl, $credential): array {
                $request = Request::create($raceUrl, 'GET');
                $request->headers->set('X-Guest-Credential', $credential);

                $result = app(AffiliatesShareTrackingService::class)->sharePayload(
                    null,
                    $raceUrl,
                    'Majlis',
                    'Majlis',
                    'web',
                    ShareRequestContext::fromRequest($request));

                $commitStartedAt = microtime(true);

                DB::commit();

                return [
                    'token' => (string) $result['tracking_token'],
                    'reissued' => ($result['guest_credential'] ?? null) !== null,
                    'commit_started_at' => $commitStartedAt,
                    'committed_at' => microtime(true),
                ];
            });
        } catch (Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            throw $exception;
        }

        expect($worker['attempted_at'])->toBeLessThan($commit['committed_at'])
            ->and($worker['returned_at'])->toBeGreaterThan($commit['commit_started_at'])
            ->and($worker['returned_at'] - $worker['attempted_at'])->toBeGreaterThan(1.0);

        expect($commit['reissued'])->toBeFalse()
            ->and($commit['token'])->toMatch('/^[a-z0-9]{16}$/');

        expect((string) $worker['result'])->toBe(ShareGuestClaimResult::Claimed->value)
            ->and(AffiliateLink::query()->where('affiliate_id', $guestAffiliateId)->count())->toBe(2)
            ->and((string) AffiliateLink::query()->where('custom_slug', $commit['token'])->value('affiliate_id'))
            ->toBe($guestAffiliateId)
            ->and(AffiliateCredential::query()->where('affiliate_id', $guestAffiliateId)->value('status'))
            ->toBe('revoked')
            ->and(AffiliateOwnershipCapability::query()->where('affiliate_id', $guestAffiliateId)->value('status'))
            ->toBe('consumed');

        $claim = AffiliateClaim::query()->where('affiliate_id', $guestAffiliateId)->firstOrFail();

        expect($claim->status)->toBe('active')
            ->and((string) $claim->claimant_id)->toBe((string) $claimant->getKey());
    } finally {
        wp3RaceTeardown($database, $previous);
    }
}

$label = 'PostgreSQL 19';
it("claims exactly one winner for a competing-claimant race on {$label}", function (): void {
    wp3ClaimRaceCase($this);
});

it("converges concurrent share creation on one short URL on {$label}", function (): void {
    wp3SlugRaceCase($this);
});

it("serializes a forced empty-lookup overlap for member creation on {$label}", function (): void {
    wp3SlugForcedRaceCase($this);
});

it("serializes a forced empty-lookup overlap for guest creation on {$label}", function (): void {
    wp3GuestSlugForcedRaceCase($this);
});

it("refuses a claim that raced a real deletion on {$label}", function (): void {
    wp3DeleteBeforeClaimRaceCase($this);
});

it("revokes a claim that beat a real deletion on {$label}", function (): void {
    wp3ClaimBeforeDeleteRaceCase($this);
});

it("preserves owed obligations through a real deletion on {$label}", function (): void {
    wp3DeletePreservesObligationsCase($this);
});

it("seals a creation that raced a claim into a fresh identity on {$label}", function (): void {
    wp3ClaimSealsRacingCreationCase($this);
});

it("keeps a creation that beat a claim inside the sealed history on {$label}", function (): void {
    wp3CreationBeforeClaimRaceCase($this);
});
