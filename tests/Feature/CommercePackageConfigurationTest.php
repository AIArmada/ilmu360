<?php

declare(strict_types=1);

use Illuminate\Support\Env;

it('does not retain removed Commerce configuration keys', function (): void {
    expect(config('referrals.fulfillment.drivers.manual'))->not->toHaveKey('reference_metadata_key')
        ->and(config('ticketing.transfers'))->not->toHaveKey('expiry_grace_period')
        ->and(config('ticketing.notifications.ticket'))->not->toHaveKeys(['from_address', 'from_name'])
        ->and(config('ticketing.events'))->toBeNull();
});

it('preserves current Commerce configuration options in host overrides', function (): void {
    $prefix = Env::get('REWARDS_TABLE_PREFIX', 'reward_');

    expect(config('rewards.database.tables.point_buckets'))->toBe(Env::get('REWARDS_TABLE_POINT_BUCKETS', $prefix.'point_buckets'))
        ->and(config('rewards.database.tables.budget_buckets'))->toBe(Env::get('REWARDS_TABLE_BUDGET_BUCKETS', $prefix.'budget_buckets'))
        ->and(config('rewards.database.tables.benefit_stock_buckets'))->toBe(Env::get('REWARDS_TABLE_BENEFIT_STOCK_BUCKETS', $prefix.'benefit_stock_buckets'))
        ->and(config('rewards.payouts.operation_lease_seconds'))->toBe(300)
        ->and(config('ticketing.notifications.transfer.enabled'))->toBeTrue()
        ->and(config('ticketing.features.auto_revoke_passes_on_order_terminal'))->toBe(Env::get('TICKETING_AUTO_REVOKE_PASSES_ON_ORDER_TERMINAL', true))
        ->and(config('affiliates.merchant.auto_register_middleware'))->toBe(Env::get('AFFILIATE_NETWORK_AUTO_REGISTER_MIDDLEWARE', false))
        ->and(config('affiliates.merchant.middleware_group'))->toBe(Env::get('AFFILIATE_NETWORK_MIDDLEWARE_GROUP', 'web'))
        ->and(config('filament-persons.resources.institution.label_column'))->toBe('name')
        ->and(config('filament-persons.resources.institution'))->toHaveKey('search_columns');
});
