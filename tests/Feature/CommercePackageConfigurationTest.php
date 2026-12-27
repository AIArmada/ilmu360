<?php

declare(strict_types=1);

use Illuminate\Support\Env;

it('does not retain removed Commerce configuration keys', function (): void {
    expect(config('referrals.fulfillment.drivers.manual'))->not->toHaveKey('reference_metadata_key')
        ->and(config('ticketing.transfers'))->not->toHaveKey('expiry_grace_period')
        ->and(config('ticketing.notifications.ticket'))->not->toHaveKeys(['from_address', 'from_name'])
        ->and(config('ticketing.events'))->toBeNull()
        ->and(config('communications.features'))->not->toHaveKey('dispatch_through_package')
        ->and(config('filament-authz'))->not->toHaveKeys(['super_admin_role', 'wildcard_permissions', 'authz_scopes', 'permissions', 'custom_permissions', 'sync'])
        ->and(config('filament-authz.impersonate'))->not->toHaveKey('guard');

    foreach (['cart', 'events', 'persons', 'ticketing', 'signals'] as $package) {
        expect(config("{$package}.database"))->not->toHaveKey('json_column_type');
    }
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

it('retains canonical nested Commerce settings alongside application overrides', function (): void {
    expect(config('affiliates.accounting.single_payer_reference'))->toBe(Env::get('AFFILIATES_SINGLE_PAYER_REFERENCE'))
        ->and(config('affiliates.accounting.single_payer_reference'))->toBe('ilmu360-test-payer')
        ->and(Composer\InstalledVersions::isInstalled('aiarmada/affiliate-network'))->toBeFalse()
        ->and(config('affiliates.merchant.connect_timeout_seconds'))->toBe(Env::get('AFFILIATE_NETWORK_CONNECT_TIMEOUT', 3))
        ->and(config('affiliates.tax.pdf_driver'))->toBe(Env::get('AFFILIATES_TAX_PDF_DRIVER', 'browsershot'))
        ->and(config('authz.scopes'))->toMatchArray(['enabled' => true, 'auto_create' => true, 'enforce' => false])
        ->and(config('authz.impersonate.middleware'))->toContain(AIArmada\Authz\Features\Impersonation\EntryPoints\Http\Middleware\AuthenticateLeaveImpersonation::class)
        ->and(config('cart.database.tables.snapshots'))->toBe(Env::get('CART_SNAPSHOTS_TABLE', 'cart_snapshots'))
        ->and(config('filament-authz.impersonate.enabled'))->toBeTrue()
        ->and(config('filament-authz.impersonate.middleware'))->toContain(AIArmada\FilamentAuthz\Http\Middleware\AuthenticateImpersonation::class)
        ->and(config('filament-authz.role_resource.tabs.panels'))->toBeTrue()
        ->and(config('filament-authz.user_resource.form.role_scope_mode'))->toBe('global_only')
        ->and(config('signals.database.tables.interaction_rules'))->toBe('signal_interaction_rules')
        ->and(config('signals.database.tables.alert_deliveries'))->toBe('signal_alert_deliveries')
        ->and(config('signals.database.tables.report_export_artifacts'))->toBe('signal_report_export_artifacts')
        ->and(config('signals.reporting.statement_timeout_ms'))->toBe(15000)
        ->and(config('signals.integrations.orders.listen_for_refunded'))->toBeTrue()
        ->and(config('signals.ingestion.browser.max_bytes'))->toBe(32768)
        ->and(config('signals.ingestion.browser.max_string_bytes'))->toBe(2048)
        ->and(config('signals.ingestion.trusted.replay_window_seconds'))->toBe(300)
        ->and(config('signals.ingestion.trusted.secret'))->toBe(Env::get('SIGNALS_INGESTION_SECRET'))
        ->and(config('signals.integrations.links.clicked_event_name'))->toBe('link.clicked')
        ->and(config('signals.integrations.links.tracked_property.slug'))->toBe('commerce-links')
        ->and(config('communications.features.native_capture'))->toBe((bool) Env::get('COMMUNICATIONS_NATIVE_CAPTURE', true))
        ->and(config('communications.features'))->toHaveKeys(['auto_capture_allowlist', 'auto_capture_denylist', 'auto_capture_families', 'auto_capture_triggers', 'auto_capture_ignored_channels'])
        ->and(config('affiliates.commissions.line_pricing.enabled'))->toBe(Env::get('AFFILIATES_LINE_PRICING_ENABLED', true))
        ->and(config('affiliates.commissions.line_pricing.include_discount'))->toBeTrue()
        ->and(config('affiliates.commissions.line_pricing.include_tax'))->toBeFalse()
        ->and(config('affiliates.commissions.line_pricing.include_shipping'))->toBeFalse()
        ->and(config('affiliates.customer_attribution.require_consent'))->toBe(Env::get('AFFILIATES_CUSTOMER_ATTRIBUTION_REQUIRE_CONSENT', true))
        ->and(config('affiliates.database.tables.program_policy_versions'))->toBe(Env::get('AFFILIATES_TABLE_PREFIX', 'affiliate_').'program_policy_versions')
        ->and(config('affiliates.database.tables.policy_acceptances'))->toBe(Env::get('AFFILIATES_TABLE_PREFIX', 'affiliate_').'policy_acceptances')
        ->and(config('affiliates.database.tables.customer_assignments'))->toBe(Env::get('AFFILIATES_TABLE_PREFIX', 'affiliate_').'customer_assignments')
        ->and(config('affiliates.database.tables.conversion_lines'))->toBe(Env::get('AFFILIATES_TABLE_PREFIX', 'affiliate_').'conversion_lines')
        ->and(config('affiliates.database.tables.budget_commitments'))->toBe(Env::get('AFFILIATES_TABLE_PREFIX', 'affiliate_').'budget_commitments')
        ->and(config('affiliates.database.tables.conversion_decisions'))->toBe(Env::get('AFFILIATES_TABLE_PREFIX', 'affiliate_').'conversion_decisions')
        ->and(config('affiliates.database.tables.reconciliation_discrepancies'))->toBe(Env::get('AFFILIATES_TABLE_PREFIX', 'affiliate_').'reconciliation_discrepancies')
        ->and(config('filament-affiliates.features.admin.policy_versions'))->toBeFalse()
        ->and(config('filament-affiliates.features.admin.customer_assignments'))->toBeTrue()
        ->and(config('filament-affiliates.features.admin.reconciliation'))->toBeFalse()
        ->and(config('filament-affiliates.features.admin.budget_commitments'))->toBeFalse();
});

it('inherits the canonical event database configuration and preserves host integration overrides', function (): void {
    $prefix = Env::get('EVENTS_TABLE_PREFIX', '');

    expect(config('events.database.tables.events'))->toBe(Env::get('EVENTS_TABLE_EVENTS', $prefix.'events'))
        ->and(config('events.database.tables.event_organizers'))->toBe(Env::get('EVENTS_TABLE_EVENT_ORGANIZERS', $prefix.'event_organizers'))
        ->and(config('events.database.tables.event_registration_questions'))->toBe(Env::get('EVENTS_TABLE_REGISTRATION_QUESTIONS', $prefix.'event_registration_questions'))
        ->and(config('events.search.queue_indexing'))->toBe(Env::get('EVENTS_SEARCH_QUEUE_INDEXING', false))
        ->and(config('events.search.queue_connection'))->toBe(Env::get('EVENTS_SEARCH_QUEUE_CONNECTION'))
        ->and(config('events.search.queue_name'))->toBe(Env::get('EVENTS_SEARCH_QUEUE_NAME'))
        ->and(config('filament-persons.navigation.sort'))->toBe(30)
        ->and(config('filament-persons.resources.person_relation_managers'))->toBe([])
        ->and(config('inventory.models'))->toHaveKey('product');
});
