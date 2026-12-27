<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Ingestion\Api\EventCatalog;

it('inherits the canonical Signals catalog and keeps host collection consent-first', function (): void {
    expect(config('signals.integrations.browser.consent.enabled'))->toBeTrue()
        ->and(config('signals.features.auth_tracking.enabled'))->toBeFalse()
        ->and(config('signals.features.geolocation.enabled'))->toBeFalse()
        ->and(config('signals.features.monetary.enabled'))->toBeFalse()
        ->and(config('signals.features.privacy.properties.allowlist'))->toContain('result_count', 'depth_percent', 'screen_name')
        ->and(config('signals.ingestion.browser.event_allowlist'))->toContain('checkout_progressed', 'screen.*');

    $catalog = app(EventCatalog::class);
    expect(fn () => $catalog->assertPayload('custom.performance.metric', 'browser', []))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $catalog->assertPayload('reward.program.version.published', 'browser', []))
        ->toThrow(InvalidArgumentException::class);

    $catalog->assertPayload('custom.engagement.search', 'browser', ['result_count' => 0]);
});

it('publishes typed feature owned product events to the Commerce catalog', function (): void {
    $catalog = app(EventCatalog::class);

    expect($catalog->definitions())->toHaveKeys([
        'auth.login',
        'search.executed',
        'notification.read_all',
        'moderation.event.occurrence_approved',
        'moderation.event.remoderated',
        'admin.institution_facilities.updated',
        'rewards.program_enrolled',
        'referrals.invite_created',
        'contribution.hub_tab_changed',
        'report.submitted',
        'author.quick_created',
        'reference.quick_created',
        'app_feedback.submitted',
    ]);

    $catalog->assertPayload('notification.read_all', 'trusted', ['updated_count' => 2]);
    $catalog->assertPayload('search.executed', 'trusted', ['result_count' => 0, 'filter_keys' => ['language_codes']]);

    expect(fn () => $catalog->assertPayload('search.executed', 'trusted', ['filters' => ['lat' => 1.0]]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $catalog->assertPayload('search.executed', 'trusted', ['query' => 'private text']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $catalog->assertPayload('moderation.event.approved', 'trusted', ['moderator_id' => 'private-account']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $catalog->assertPayload('notification.read', 'trusted', ['action_url' => '/private']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $catalog->assertPayload('notification.read_all', 'trusted', ['updated_count' => '2']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $catalog->assertPayload('notification.read_all', 'trusted', ['updated_count' => 2, 'undeclared' => true]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $catalog->assertPayload('auth.login', 'browser', ['method' => 'password']))
        ->toThrow(InvalidArgumentException::class);
});
