<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Models\User;

function wp1MarkedShareAffiliate(User $user, string $code): Affiliate
{
    $affiliate = new Affiliate([
        'code' => $code,
        'name' => 'Scoped Share Profile',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage->value,
        'commission_rate' => 0,
        'currency' => 'MYR',
        'metadata' => [
            'share_tracking_profile' => true,
            'profile_kind' => 'member',
        ],
        'activated_at' => now(),
    ]);

    $affiliate->assignOwner($user);
    $affiliate->save();

    return $affiliate;
}

function wp1CommercialAffiliate(User $user, string $code): Affiliate
{
    $affiliate = new Affiliate([
        'code' => $code,
        'name' => 'Commercial Account',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage->value,
        'commission_rate' => 1500,
        'currency' => 'MYR',
        'metadata' => [
            'commercial_account' => true,
        ],
        'activated_at' => now(),
    ]);

    $affiliate->assignOwner($user);
    $affiliate->save();

    return $affiliate;
}

function wp1ShareFactRows(Affiliate $affiliate, string $keyPrefix): array
{
    $link = AffiliateLink::query()->create([
        'affiliate_id' => $affiliate->id,
        'destination_url' => 'https://ilmu360.test/events/'.$keyPrefix,
        'tracking_url' => 'https://ilmu360.test/r/'.$keyPrefix,
        'custom_slug' => substr($keyPrefix.'abcdefghijklmnop', 0, 16),
        'subject_type' => 'event',
        'subject_key' => 'event:'.$keyPrefix,
        'subject_instance' => 'default',
    ]);

    $attribution = AffiliateAttribution::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_type' => 'event',
        'subject_key' => 'event:'.$keyPrefix,
        'subject_instance' => 'default',
        'cookie_value' => 'cookie-'.$keyPrefix,
        'landing_url' => 'https://ilmu360.test/events/'.$keyPrefix,
        'affiliate_link_id' => $link->id,
        'attribution_type' => 'landing',
        'visitor_key' => 'visitor-'.$keyPrefix,
        'first_seen_at' => now()->subHour(),
        'last_seen_at' => now()->subHour(),
        'expires_at' => now()->addDays(30),
    ]);

    $touchpoint = AffiliateTouchpoint::query()->forceCreate([
        'affiliate_attribution_id' => $attribution->id,
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_type' => 'event',
        'subject_key' => 'event:'.$keyPrefix,
        'subject_instance' => 'default',
        'affiliate_link_id' => $link->id,
        'touchpoint_type' => 'visit',
        'visitor_key' => 'visitor-'.$keyPrefix,
        'url' => 'https://ilmu360.test/events/'.$keyPrefix,
        'touched_at' => now()->subMinutes(30),
    ]);

    $conversion = AffiliateConversion::query()->forceCreate([
        'owner_type' => $affiliate->owner_type,
        'owner_id' => $affiliate->owner_id,
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'affiliate_attribution_id' => $attribution->id,
        'subject_type' => 'event',
        'subject_key' => 'event:'.$keyPrefix,
        'subject_instance' => 'default',
        'conversion_type' => 'event_save',
        'external_reference' => 'event_save:'.$keyPrefix,
        'value_minor' => 0,
        'subtotal_minor' => 0,
        'commission_minor' => 0,
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'affiliate_link_id' => $link->id,
        'occurred_at' => now()->subMinutes(10),
    ]);

    return [$link, $attribution, $touchpoint, $conversion];
}

it('removes only the marked share profile and its scoped facts on tracking cleanup', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $affiliate = wp1MarkedShareAffiliate($user, 'scoped-share-001');
    [$link, $attribution, $touchpoint, $conversion] = wp1ShareFactRows($affiliate, 'scoped-share');

    $otherAffiliate = wp1MarkedShareAffiliate($otherUser, 'scoped-share-002');
    [$otherLink] = wp1ShareFactRows($otherAffiliate, 'scoped-other');

    app(AffiliatesShareTrackingService::class)->deleteUserTracking($user);

    expect(Affiliate::query()->whereKey($affiliate->id)->exists())->toBeFalse()
        ->and(AffiliateLink::query()->whereKey($link->id)->exists())->toBeFalse()
        ->and(AffiliateAttribution::query()->whereKey($attribution->id)->exists())->toBeFalse()
        ->and(AffiliateTouchpoint::query()->whereKey($touchpoint->id)->exists())->toBeFalse()
        ->and(AffiliateConversion::query()->whereKey($conversion->id)->exists())->toBeFalse()
        ->and(Affiliate::query()->whereKey($otherAffiliate->id)->exists())->toBeTrue()
        ->and(AffiliateLink::query()->whereKey($otherLink->id)->exists())->toBeTrue();
});

it('never deletes an unmarked commercial profile through tracking cleanup', function (): void {
    $user = User::factory()->create();

    $commercial = wp1CommercialAffiliate($user, 'commercial-keep-001');
    [$commercialLink] = wp1ShareFactRows($commercial, 'commercial-keep');

    app(AffiliatesShareTrackingService::class)->deleteUserTracking($user);

    expect(Affiliate::query()->whereKey($commercial->id)->exists())->toBeTrue()
        ->and(AffiliateLink::query()->whereKey($commercialLink->id)->exists())->toBeTrue()
        ->and(AffiliateAttribution::query()->where('affiliate_id', $commercial->id)->exists())->toBeTrue()
        ->and(AffiliateTouchpoint::query()->where('affiliate_id', $commercial->id)->exists())->toBeTrue()
        ->and(AffiliateConversion::query()->where('affiliate_id', $commercial->id)->exists())->toBeTrue();
});

it('preserves the marked share profile while a live customer assignment exists', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $customer = User::factory()->create();

    $affiliate = wp1MarkedShareAffiliate($user, 'scoped-share-003');
    $assignment = AffiliateCustomerAssignment::query()->forceCreate([
        'affiliate_id' => $affiliate->id,
        'owner_type' => $user->getMorphClass(),
        'owner_id' => $user->getKey(),
        'customer_type' => User::class,
        'customer_id' => (string) $customer->getKey(),
        'status' => 'active',
        'assigned_at' => now()->subDay(),
        'conversions_used' => 0,
        'consent' => [
            'given_at' => now()->subDay()->toIso8601String(),
            'source' => 'host-checkout',
        ],
    ]);

    $otherAffiliate = wp1MarkedShareAffiliate($otherUser, 'scoped-share-004');

    $service = app(AffiliatesShareTrackingService::class);
    $service->deleteUserTracking($user);
    $service->deleteUserTracking($otherUser);

    expect(Affiliate::query()->whereKey($affiliate->id)->exists())->toBeTrue()
        ->and($assignment->fresh()->status)->toBe('active')
        ->and($assignment->fresh()->terminated_at)->toBeNull()
        ->and(Affiliate::query()->whereKey($otherAffiliate->id)->exists())->toBeFalse();
});

it('deletes the marked share profile with only terminated assignment evidence', function (): void {
    $user = User::factory()->create();
    $customer = User::factory()->create();

    $affiliate = wp1MarkedShareAffiliate($user, 'scoped-share-005');
    $terminatedAt = now()->subDay()->startOfSecond();
    $assignment = AffiliateCustomerAssignment::query()->forceCreate([
        'affiliate_id' => $affiliate->id,
        'owner_type' => $user->getMorphClass(),
        'owner_id' => $user->getKey(),
        'customer_type' => User::class,
        'customer_id' => (string) $customer->getKey(),
        'status' => 'terminated',
        'assigned_at' => now()->subDays(2),
        'terminated_at' => $terminatedAt,
        'termination_reason' => 'merchant ended assignment',
        'conversions_used' => 0,
        'consent' => [
            'given_at' => now()->subDays(2)->toIso8601String(),
            'source' => 'host-checkout',
        ],
    ]);

    app(AffiliatesShareTrackingService::class)->deleteUserTracking($user);

    expect(Affiliate::query()->whereKey($affiliate->id)->exists())->toBeFalse()
        ->and($assignment->fresh()->status)->toBe('terminated')
        ->and($assignment->fresh()->terminated_at?->equalTo($terminatedAt))->toBeTrue()
        ->and($assignment->fresh()->termination_reason)->toBe('merchant ended assignment');
});

it('deletes the marked share profile with only expired assignment evidence', function (): void {
    $user = User::factory()->create();
    $customer = User::factory()->create();

    $affiliate = wp1MarkedShareAffiliate($user, 'scoped-share-006');
    $assignment = AffiliateCustomerAssignment::query()->forceCreate([
        'affiliate_id' => $affiliate->id,
        'owner_type' => $user->getMorphClass(),
        'owner_id' => $user->getKey(),
        'customer_type' => User::class,
        'customer_id' => (string) $customer->getKey(),
        'status' => 'expired',
        'assigned_at' => now()->subDays(2),
        'expires_at' => now()->subDay(),
        'conversions_used' => 0,
        'consent' => [
            'given_at' => now()->subDays(2)->toIso8601String(),
            'source' => 'host-checkout',
        ],
    ]);

    app(AffiliatesShareTrackingService::class)->deleteUserTracking($user);

    expect(Affiliate::query()->whereKey($affiliate->id)->exists())->toBeFalse()
        ->and($assignment->fresh()->status)->toBe('expired');
});

it('preserves the marked share profile for a foreign-owner live assignment', function (): void {
    $user = User::factory()->create();
    $foreignOwner = User::factory()->create();
    $customer = User::factory()->create();

    $affiliate = wp1MarkedShareAffiliate($user, 'scoped-share-007');
    $assignment = AffiliateCustomerAssignment::query()->forceCreate([
        'affiliate_id' => $affiliate->id,
        'owner_type' => $foreignOwner->getMorphClass(),
        'owner_id' => $foreignOwner->getKey(),
        'customer_type' => User::class,
        'customer_id' => (string) $customer->getKey(),
        'status' => 'active',
        'assigned_at' => now()->subDay(),
        'conversions_used' => 0,
        'consent' => [
            'given_at' => now()->subDay()->toIso8601String(),
            'source' => 'host-checkout',
        ],
    ]);

    app(AffiliatesShareTrackingService::class)->deleteUserTracking($user);

    expect(Affiliate::query()->whereKey($affiliate->id)->exists())->toBeTrue()
        ->and($assignment->fresh()->status)->toBe('active')
        ->and($assignment->fresh()->terminated_at)->toBeNull();
});

it('exposes no global affiliate runtime purge path', function (): void {
    expect(class_exists('App\Services\ShareTracking\AffiliateRuntimeDataPurger'))->toBeFalse()
        ->and(config('share-tracking.runtime_data_purge'))->toBeNull();
});
