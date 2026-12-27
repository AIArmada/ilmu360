<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\Series;
use App\Features\Membership\Models\MemberInvitation;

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
