<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Ingestion\Api\EventCatalog;

it('inherits the canonical Signals catalog and keeps host collection consent-first', function (): void {
    expect(config('signals.features.privacy.purposes'))->toBe([
        'analytics' => 'required',
        'marketing' => 'required',
        'identity_linkage' => 'required',
        'precise_location' => 'required',
        'experience_recording' => 'required',
    ])
        ->and(config('signals.integrations.browser.consent.enabled'))->toBeTrue()
        ->and(config('signals.features.auth_tracking.enabled'))->toBeFalse()
        ->and(config('signals.features.geolocation.enabled'))->toBeFalse()
        ->and(config('signals.features.monetary.enabled'))->toBeFalse()
        ->and(config('signals.reporting.custom_dimensions'))->toBe(['surface', 'filter_keys'])
        ->and(config('signals.features.privacy.properties.allowlist'))->toContain('result_count', 'depth_percent', 'screen_name', 'action', 'client_origin_source', 'component', 'entity_id', 'entity_type', 'surface')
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

it('allowlists every inline browser signal event and property emitted by views', function (): void {
    $eventPatterns = config('signals.ingestion.browser.event_allowlist');
    $propertyAllowlist = config('signals.features.privacy.properties.allowlist');
    $policy = app(AIArmada\Signals\Features\Ingestion\Support\BrowserPayloadPolicy::class);

    $events = [];
    $properties = [];

    foreach ([resource_path('views'), app_path()] as $root) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

        foreach ($iterator as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            $contents = (string) file_get_contents($file->getPathname());

            preg_match_all('/data-signal-(?:submit-|change-)?event="([^"]+)"/', $contents, $eventMatches);
            foreach ($eventMatches[1] as $match) {
                if (str_contains($match, '{{')) {
                    preg_match_all("/'([a-z0-9_.]+)'/", $match, $dynamicMatches);
                    foreach ($dynamicMatches[1] as $eventName) {
                        $events[] = $eventName;
                    }
                } else {
                    $events[] = $match;
                }
            }

            preg_match_all("/data-signal-props='@json\((.*?)\)'/s", $contents, $propMatches);
            foreach ($propMatches[1] as $block) {
                preg_match_all("/'([a-zA-Z0-9_]+)'\s*=>/", $block, $keyMatches);
                foreach ($keyMatches[1] as $key) {
                    $properties[] = $key;
                }
            }

            preg_match_all('/data-signal-props="JSON\.stringify\((.*?)\)"/s', $contents, $jsMatches);
            foreach ($jsMatches[1] as $block) {
                preg_match_all('/([a-zA-Z0-9_]+)\s*:/', $block, $keyMatches);
                foreach ($keyMatches[1] as $key) {
                    $properties[] = $key;
                }
            }
        }
    }

    $events = array_values(array_unique($events));
    $properties = array_values(array_unique($properties));

    expect($events)->not->toBeEmpty()
        ->and($properties)->not->toBeEmpty();

    foreach ($events as $eventName) {
        expect(Illuminate\Support\Str::is($eventPatterns, $eventName))
            ->toBeTrue("Inline browser signal event [{$eventName}] is missing from signals.ingestion.browser.event_allowlist.");

        $policy->assertEvent($eventName, []);
    }

    foreach ($properties as $propertyKey) {
        expect($propertyAllowlist)->toContain($propertyKey);
    }
});
