<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\Series;
use App\Features\Membership\Models\MemberInvitation;
use Illuminate\Support\Env;

it('inherits the global owner configuration unless a package explicitly overrides it', function (string $package, string $autoAssignEnv): void {
    $prefix = strtoupper($package).'_OWNER_';

    expect(config($package.'.owner.enabled'))->toBe(Env::get($prefix.'ENABLED'))
        ->and(config($package.'.owner.include_global'))->toBe(Env::get($prefix.'INCLUDE_GLOBAL'))
        ->and(config($package.'.owner.auto_assign_on_create'))->toBe(Env::get($autoAssignEnv));

    config()->set([
        'commerce-support.owner.enabled' => true,
        'commerce-support.owner.include_global' => true,
        'commerce-support.owner.auto_assign_on_create' => false,
        $package.'.owner.enabled' => null,
        $package.'.owner.include_global' => null,
        $package.'.owner.auto_assign_on_create' => null,
    ]);

    $owner = OwnerScopeConfigFactory::fromConfig($package.'.owner');

    expect($owner->enabled)->toBeTrue()
        ->and($owner->includeGlobal)->toBeTrue()
        ->and($owner->autoAssignOnCreate)->toBeFalse();

    config()->set($package.'.owner.enabled', false);

    expect(OwnerScopeConfigFactory::fromConfig($package.'.owner')->enabled)->toBeFalse();
})->with([
    'affiliates' => ['affiliates', 'AFFILIATES_OWNER_AUTO_ASSIGN'],
    'cart' => ['cart', 'CART_OWNER_AUTO_ASSIGN_ON_CREATE'],
    'checkout' => ['checkout', 'CHECKOUT_OWNER_AUTO_ASSIGN_ON_CREATE'],
    'events' => ['events', 'EVENTS_OWNER_AUTO_ASSIGN'],
    'referrals' => ['referrals', 'REFERRALS_OWNER_AUTO_ASSIGN_ON_CREATE'],
    'rewards' => ['rewards', 'REWARDS_OWNER_AUTO_ASSIGN_ON_CREATE'],
    'signals' => ['signals', 'SIGNALS_OWNER_AUTO_ASSIGN_ON_CREATE'],
]);

it('uses only the canonical owner configuration location for events and signals', function (): void {
    expect(config('events.features'))->not->toHaveKey('owner')
        ->and(config('signals.features'))->not->toHaveKey('owner');
});

it('keeps subject-scoped membership invitations independent of global owner scoping', function (): void {
    config()->set([
        'commerce-support.owner.enabled' => true,
        'membership.owner.enabled' => true,
    ]);

    expect(MemberInvitation::ownerScopeConfig()->enabled)->toBeFalse();
});

it('resolves the configured event model through the package owner hierarchy', function (): void {
    config()->set([
        'commerce-support.owner.enabled' => false,
        'events.owner.enabled' => true,
        'events.owner.include_global' => false,
        'events.owner.auto_assign_on_create' => true,
        'events.owner.owner_type_column' => 'tenant_type',
        'events.owner.owner_id_column' => 'tenant_id',
    ]);

    $owner = OwnerScopeConfigFactory::forModelClass(Event::class);

    expect($owner->enabled)->toBeTrue()
        ->and($owner->includeGlobal)->toBeFalse()
        ->and($owner->autoAssignOnCreate)->toBeTrue()
        ->and($owner->ownerTypeColumn)->toBe('tenant_type')
        ->and($owner->ownerIdColumn)->toBe('tenant_id');

    config()->set([
        'commerce-support.owner.enabled' => true,
        'events.owner.enabled' => false,
    ]);

    expect(OwnerScopeConfigFactory::forModelClass(Event::class)->enabled)->toBeFalse();
});

it('keeps series independent of global owner scoping', function (): void {
    $series = Series::factory()->create(['slug' => 'ownerless-series']);

    config()->set([
        'commerce-support.owner.enabled' => true,
        'events.owner.enabled' => true,
    ]);

    expect(Series::ownerScopeConfig()->enabled)->toBeFalse()
        ->and(fn (): int => Series::query()->count())->not->toThrow(NoCurrentOwnerException::class)
        ->and((new Series)->resolveRouteBinding($series->slug, 'slug'))->toBeInstanceOf(Series::class);
});
