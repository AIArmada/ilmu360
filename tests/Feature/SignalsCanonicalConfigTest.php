<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Ingestion\Api\EventCatalog;

it('inherits the canonical Signals catalog and keeps host collection consent-first', function (): void {
    expect(config('signals.integrations.browser.consent.enabled'))->toBeTrue()
        ->and(config('signals.features.auth_tracking.enabled'))->toBeFalse()
        ->and(config('signals.features.geolocation.enabled'))->toBeFalse()
        ->and(config('signals.features.monetary.enabled'))->toBeFalse()
        ->and(config('signals.features.privacy.property_allowlist'))->toContain('result_count', 'depth_percent', 'screen_name')
        ->and(config('signals.ingestion.browser.event_allowlist'))->toContain('checkout_progressed', 'screen.*');

    $catalog = app(EventCatalog::class);
    expect(fn () => $catalog->assertPayload('custom.performance.metric', 'browser', []))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $catalog->assertPayload('reward.program.version.published', 'browser', []))
        ->toThrow(InvalidArgumentException::class);

    $catalog->assertPayload('custom.engagement.search', 'browser', ['result_count' => 0]);
});
