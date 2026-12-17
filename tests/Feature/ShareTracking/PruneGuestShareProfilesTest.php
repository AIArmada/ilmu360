<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateCredential;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateOwnershipCapability;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\Links\Models\Link;
use App\Features\ShareTracking\Api\GuestProfilePruner;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * @return array{affiliate: Affiliate, link: AffiliateLink, tracked: Link|null}
 */
function pgspGuestShare(): array
{
    $response = test()->getJson(route('share.payload', [
        'url' => route('events.index'),
        'text' => 'Share this page',
    ]));

    $response->assertOk();

    $payload = $response->json();

    $link = AffiliateLink::query()->where('custom_slug', $payload['tracking_token'])->firstOrFail();
    $affiliate = Affiliate::query()
        ->withoutGlobalScope(OwnerScope::class)
        ->whereKey($link->affiliate_id)
        ->firstOrFail();

    return [
        'affiliate' => $affiliate,
        'link' => $link,
        'tracked' => $link->trackedLink()->first(),
    ];
}

function pgspBackdate(Affiliate $affiliate, int $days = 120): void
{
    $affiliate->forceFill(['created_at' => now()->subDays($days)])->save();
}

function pgspAttribution(Affiliate $affiliate, AffiliateLink $link): AffiliateAttribution
{
    return OwnerContext::withOwner(null, fn (): AffiliateAttribution => AffiliateAttribution::query()->create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_type' => 'event',
        'subject_key' => 'event:prune-guest',
        'subject_instance' => 'default',
        'cookie_value' => 'prune-guest-cookie',
        'landing_url' => 'https://ilmu360.test/events/prune-guest',
        'affiliate_link_id' => $link->id,
        'attribution_type' => 'landing',
        'visitor_key' => 'prune-guest-visitor',
        'first_seen_at' => now()->subDays(100),
        'last_seen_at' => now()->subDays(100),
        'expires_at' => now()->subDays(70),
    ]));
}

function pgspConversion(Affiliate $affiliate, AffiliateLink $link): AffiliateConversion
{
    return OwnerContext::withOwner(null, fn (): AffiliateConversion => AffiliateConversion::query()->create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'affiliate_link_id' => $link->id,
        'subject_type' => 'event',
        'subject_key' => 'event:prune-guest',
        'subject_instance' => 'default',
        'conversion_type' => 'event_save',
        'external_reference' => 'prune-guest-conversion',
        'value_minor' => 0,
        'subtotal_minor' => 0,
        'commission_minor' => 0,
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'occurred_at' => now()->subDays(100),
    ]));
}

function pgspMemberAffiliate(User $user): Affiliate
{
    $affiliate = new Affiliate([
        'code' => 'I360'.strtoupper(substr(hash('sha256', 'prune-guest-member'), 0, 12)),
        'name' => $user->name,
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 0,
        'currency' => 'MYR',
        'metadata' => ShareTrackingProfile::memberMetadata(),
        'purpose' => ShareTrackingProfile::PURPOSE_SHARE_MEMBER,
        'activated_at' => now(),
    ]);

    $affiliate->assignOwner($user);
    $affiliate->save();

    return $affiliate;
}

it('prunes a stale unclaimed guest profile and keeps its published short link resolvable', function (): void {
    ['affiliate' => $affiliate, 'link' => $link, 'tracked' => $tracked] = pgspGuestShare();

    $attribution = pgspAttribution($affiliate, $link);

    $touchpoint = AffiliateTouchpoint::query()->create([
        'affiliate_attribution_id' => $attribution->id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_type' => 'event',
        'subject_key' => 'event:prune-guest',
        'subject_instance' => 'default',
        'affiliate_link_id' => $link->id,
        'touchpoint_type' => 'visit',
        'visitor_key' => 'prune-guest-visitor',
        'url' => 'https://ilmu360.test/events/prune-guest',
        'touched_at' => now()->subDays(100),
    ]);

    pgspBackdate($affiliate);

    $this->artisan('share:prune-guest-profiles')->assertSuccessful();

    expect(Affiliate::query()->withoutGlobalScope(OwnerScope::class)->whereKey($affiliate->id)->exists())->toBeFalse()
        ->and(AffiliateLink::query()->whereKey($link->id)->exists())->toBeFalse()
        ->and(AffiliateAttribution::query()->whereKey($attribution->id)->exists())->toBeFalse()
        ->and(AffiliateTouchpoint::query()->whereKey($touchpoint->id)->exists())->toBeFalse()
        ->and(AffiliateCredential::query()->where('affiliate_id', $affiliate->id)->exists())->toBeFalse()
        ->and(AffiliateOwnershipCapability::query()->where('affiliate_id', $affiliate->id)->exists())->toBeFalse()
        ->and($tracked instanceof Link ? Link::query()->whereKey($tracked->id)->exists() : true)->toBeTrue()
        ->and($tracked instanceof Link ? Link::query()->whereKey($tracked->id)->value('subject_id') : null)->toBeNull();
});

it('keeps guest profiles inside retention and dry runs delete nothing', function (): void {
    ['affiliate' => $recent] = pgspGuestShare();

    ['affiliate' => $stale] = pgspGuestShare();
    pgspBackdate($stale);

    $this->artisan('share:prune-guest-profiles', ['--dry-run' => true])->assertSuccessful();

    expect(Affiliate::query()->withoutGlobalScope(OwnerScope::class)->whereKey($stale->id)->exists())->toBeTrue();

    $this->artisan('share:prune-guest-profiles')->assertSuccessful();

    expect(Affiliate::query()->withoutGlobalScope(OwnerScope::class)->whereKey($recent->id)->exists())->toBeTrue()
        ->and(Affiliate::query()->withoutGlobalScope(OwnerScope::class)->whereKey($stale->id)->exists())->toBeFalse();
});

it('keeps claimed guest profiles even when the claim was revoked', function (): void {
    ['affiliate' => $affiliate] = pgspGuestShare();
    pgspBackdate($affiliate);

    AffiliateClaim::query()->create([
        'affiliate_id' => $affiliate->getKey(),
        'claimant_type' => (new User)->getMorphClass(),
        'claimant_id' => (string) User::factory()->create()->getKey(),
        'capability_verifier_hash' => hash('sha256', Str::random(64)),
        'status' => 'revoked',
        'claimed_at' => now()->subDays(100),
        'revoked_at' => now()->subDays(90),
    ]);

    $this->artisan('share:prune-guest-profiles')->assertSuccessful();

    expect(Affiliate::query()->withoutGlobalScope(OwnerScope::class)->whereKey($affiliate->id)->exists())->toBeTrue();
});

it('keeps guest profiles with conversions and marked member profiles', function (): void {
    ['affiliate' => $guest, 'link' => $link] = pgspGuestShare();
    pgspAttribution($guest, $link);
    pgspConversion($guest, $link);
    pgspBackdate($guest);

    $member = pgspMemberAffiliate(User::factory()->create());
    pgspBackdate($member);

    $this->artisan('share:prune-guest-profiles')->assertSuccessful();

    expect(Affiliate::query()->withoutGlobalScope(OwnerScope::class)->whereKey($guest->id)->exists())->toBeTrue()
        ->and(Affiliate::query()->withoutGlobalScope(OwnerScope::class)->whereKey($member->id)->exists())->toBeTrue();
});

it('keeps stale guest profiles with nonzero financial balances', function (): void {
    ['affiliate' => $affiliate] = pgspGuestShare();
    pgspBackdate($affiliate);

    OwnerContext::withOwner(null, fn (): AffiliateBalance => AffiliateBalance::query()->create([
        'affiliate_id' => $affiliate->getKey(),
        'currency' => 'MYR',
        'holding_minor' => 0,
        'available_minor' => 2500,
        'lifetime_earnings_minor' => 2500,
        'minimum_payout_minor' => 0,
        'payout_sequence' => 1,
    ]));

    $this->artisan('share:prune-guest-profiles')->assertSuccessful();

    expect(Affiliate::query()->withoutGlobalScope(OwnerScope::class)->whereKey($affiliate->getKey())->exists())->toBeTrue()
        ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->exists())->toBeTrue();
});

it('does not let older converted profiles exhaust the pruning candidate limit', function (): void {
    ['affiliate' => $protected, 'link' => $link] = pgspGuestShare();
    pgspAttribution($protected, $link);
    pgspConversion($protected, $link);
    pgspBackdate($protected, 150);

    ['affiliate' => $abandoned] = pgspGuestShare();
    pgspBackdate($abandoned, 120);

    $result = app(GuestProfilePruner::class)->prune(retentionDays: 90, limit: 1);

    expect($result)->toBe(['scanned' => 1, 'pruned' => 1, 'skipped' => 0])
        ->and(Affiliate::query()->withoutOwnerScope()->whereKey($protected->id)->exists())->toBeTrue()
        ->and(Affiliate::query()->withoutOwnerScope()->whereKey($abandoned->id)->exists())->toBeFalse();
});

it('does not let older financial obligations exhaust the pruning candidate limit', function (): void {
    ['affiliate' => $protected] = pgspGuestShare();
    pgspBackdate($protected, 150);

    OwnerContext::withOwner(null, fn (): AffiliateBalance => AffiliateBalance::query()->create([
        'affiliate_id' => $protected->getKey(),
        'currency' => 'MYR',
        'holding_minor' => 100,
        'available_minor' => 0,
        'lifetime_earnings_minor' => 100,
        'minimum_payout_minor' => 0,
        'payout_sequence' => 1,
    ]));

    ['affiliate' => $abandoned] = pgspGuestShare();
    pgspBackdate($abandoned, 120);

    $result = app(GuestProfilePruner::class)->prune(retentionDays: 90, limit: 1);

    expect($result)->toBe(['scanned' => 1, 'pruned' => 1, 'skipped' => 0])
        ->and(Affiliate::query()->withoutOwnerScope()->whereKey($protected->id)->exists())->toBeTrue()
        ->and(AffiliateBalance::query()->where('affiliate_id', $protected->id)->exists())->toBeTrue()
        ->and(Affiliate::query()->withoutOwnerScope()->whereKey($abandoned->id)->exists())->toBeFalse();
});

it('prunes all attribution rows across keyset deletion batches', function (): void {
    ['affiliate' => $affiliate, 'link' => $link] = pgspGuestShare();
    pgspBackdate($affiliate);

    $attribution = pgspAttribution($affiliate, $link);

    OwnerContext::withOwner(null, function () use ($attribution): void {
        $rows = [];
        $timestamp = $attribution->freshTimestampString();

        for ($index = 0; $index < 1000; $index++) {
            $rows[] = array_replace($attribution->getAttributes(), [
                'id' => $attribution->newUniqueId(),
                'cookie_value' => 'batch-cookie-'.$index,
                'visitor_key' => 'batch-visitor-'.$index,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
        }

        $attribution->getConnection()->table($attribution->getTable())->insert($rows);
    });

    expect(app(GuestProfilePruner::class)->prune(retentionDays: 90)['pruned'])->toBe(1)
        ->and(AffiliateAttribution::query()->where('affiliate_id', $affiliate->getKey())->exists())->toBeFalse();
});

it('keeps a stale guest profile while a live customer assignment exists', function (): void {
    ['affiliate' => $affiliate] = pgspGuestShare();
    $customer = User::factory()->create();

    $assignment = AffiliateCustomerAssignment::query()->withoutGlobalScope(OwnerScope::class)->forceCreate([
        'affiliate_id' => $affiliate->id,
        'customer_type' => User::class,
        'customer_id' => (string) $customer->getKey(),
        'status' => 'active',
        'assigned_at' => now()->subDays(100),
        'conversions_used' => 0,
        'consent' => [
            'given_at' => now()->subDays(100)->toIso8601String(),
            'source' => 'host-checkout',
        ],
    ]);

    pgspBackdate($affiliate);

    $result = app(GuestProfilePruner::class)->prune(retentionDays: 90);

    expect($result)->toBe(['scanned' => 0, 'pruned' => 0, 'skipped' => 0])
        ->and(Affiliate::query()->withoutGlobalScope(OwnerScope::class)->whereKey($affiliate->id)->exists())->toBeTrue()
        ->and($assignment->fresh()->status)->toBe('active')
        ->and($assignment->fresh()->terminated_at)->toBeNull();
});

it('does not let an older live-protected guest starve an eligible newer guest at limit 1', function (): void {
    ['affiliate' => $protected] = pgspGuestShare();
    $customer = User::factory()->create();

    AffiliateCustomerAssignment::query()->withoutGlobalScope(OwnerScope::class)->forceCreate([
        'affiliate_id' => $protected->id,
        'customer_type' => User::class,
        'customer_id' => (string) $customer->getKey(),
        'status' => 'active',
        'assigned_at' => now()->subDays(100),
        'conversions_used' => 0,
        'consent' => [
            'given_at' => now()->subDays(100)->toIso8601String(),
            'source' => 'host-checkout',
        ],
    ]);

    ['affiliate' => $eligible] = pgspGuestShare();

    pgspBackdate($protected, 120);
    pgspBackdate($eligible, 100);

    $result = app(GuestProfilePruner::class)->prune(retentionDays: 90, limit: 1);

    expect($eligible->getKey())->not->toBe($protected->getKey())
        ->and($result)->toBe(['scanned' => 1, 'pruned' => 1, 'skipped' => 0])
        ->and(Affiliate::query()->withoutGlobalScope(OwnerScope::class)->whereKey($protected->id)->exists())->toBeTrue()
        ->and(Affiliate::query()->withoutGlobalScope(OwnerScope::class)->whereKey($eligible->id)->exists())->toBeFalse();
});

it('prunes a stale guest profile with only expired assignment evidence', function (): void {
    ['affiliate' => $affiliate] = pgspGuestShare();
    $customer = User::factory()->create();

    $assignment = AffiliateCustomerAssignment::query()->withoutGlobalScope(OwnerScope::class)->forceCreate([
        'affiliate_id' => $affiliate->id,
        'customer_type' => User::class,
        'customer_id' => (string) $customer->getKey(),
        'status' => 'expired',
        'assigned_at' => now()->subDays(100),
        'expires_at' => now()->subDays(90),
        'conversions_used' => 0,
        'consent' => [
            'given_at' => now()->subDays(100)->toIso8601String(),
            'source' => 'host-checkout',
        ],
    ]);

    pgspBackdate($affiliate);

    expect(app(GuestProfilePruner::class)->prune(retentionDays: 90)['pruned'])->toBe(1)
        ->and(Affiliate::query()->withoutGlobalScope(OwnerScope::class)->whereKey($affiliate->id)->exists())->toBeFalse()
        ->and($assignment->fresh()->status)->toBe('expired');
});

it('rejects nonpositive pruning limits rather than deleting one guest profile', function (int $limit): void {
    ['affiliate' => $affiliate] = pgspGuestShare();
    pgspBackdate($affiliate);

    expect(fn () => app(GuestProfilePruner::class)->prune(retentionDays: 90, limit: $limit))
        ->toThrow(InvalidArgumentException::class)
        ->and(Affiliate::query()->withoutOwnerScope()->whereKey($affiliate->getKey())->exists())->toBeTrue();
})->with([0, -1]);
