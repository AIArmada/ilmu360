<?php

use AIArmada\Signals\Features\Ingestion\Api\SignalIngestion;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Mockery\MockInterface;
use Tests\Support\SignalsConsentFixture;

it('records batched native mobile telemetry events through the dedicated api', function () {
    $this->withHeader('X-Signals-Consent-Token', SignalsConsentFixture::grant());

    $response = $this->withHeaders([
        'X-Ilmu360-Client-Origin' => 'iosapp',
        'X-Ilmu360-Client-Name' => 'ilmu360 iOS',
        'X-Ilmu360-Client-Version' => '1.2.3',
        'X-Ilmu360-Client-Build' => '456',
    ])->postJson('/api/v1/mobile/telemetry/events', [
        'anonymous_id' => 'ios-installation-123',
        'session_identifier' => 'ios-session-123',
        'session_started_at' => '2026-04-22T10:00:00Z',
        'events' => [
            [
                'event_name' => 'screen.viewed',
                'event_category' => 'navigation',
                'occurred_at' => '2026-04-22T10:00:05Z',
                'path' => '/home',
                'screen_name' => 'home',
                'properties' => [
                    'entrypoint' => 'push_notification',
                ],
            ],
            [
                'event_name' => 'ui.clicked',
                'event_category' => 'engagement',
                'occurred_at' => '2026-04-22T10:00:18Z',
                'path' => '/events/weekly-kuliah',
                'screen_name' => 'event_detail',
                'component' => 'register_button',
                'action' => 'tap',
            ],
        ],
    ]);

    $response->assertAccepted()
        ->assertJsonPath('message', 'Mobile telemetry accepted.')
        ->assertJsonPath('data.received_events', 2)
        ->assertJsonPath('data.recorded_events', 2)
        ->assertJsonPath('data.dropped_events', 0)
        ->assertJsonPath('data.authenticated', false)
        ->assertJsonPath('data.client.client_origin', 'ios')
        ->assertJsonPath('data.client.client_family', 'mobile')
        ->assertJsonPath('data.client.client_transport', 'api')
        ->assertJsonPath('data.client.client_name', 'ilmu360 iOS')
        ->assertJsonPath('data.client.client_version', '1.2.3')
        ->assertJsonPath('data.client.client_build', '456');

    $screenEvent = SignalEvent::query()->where('event_name', 'screen.viewed')->first();
    $clickEvent = SignalEvent::query()->where('event_name', 'ui.clicked')->first();

    expect($screenEvent)->not->toBeNull()
        ->and($clickEvent)->not->toBeNull()
        ->and($screenEvent?->identity?->anonymous_id)->toBe('ios-installation-123')
        ->and($screenEvent?->session?->session_identifier)->toBe('ios-session-123')
        ->and(data_get($screenEvent?->properties, 'screen_name'))->toBe('home')
        ->and(data_get($screenEvent?->properties, 'entrypoint'))->toBe('push_notification')
        ->and(data_get($screenEvent?->properties, 'client_origin'))->toBe('ios')
        ->and(data_get($screenEvent?->properties, 'client_name'))->toBe('ilmu360 iOS')
        ->and(data_get($clickEvent?->properties, 'component'))->toBe('register_button')
        ->and(data_get($clickEvent?->properties, 'action'))->toBe('tap')
        ->and(data_get($clickEvent?->properties, 'telemetry_channel'))->toBe('native_mobile_api');
});

it('keeps server-owned client context and batch metadata over colliding event properties', function () {
    $this->withHeader('X-Signals-Consent-Token', SignalsConsentFixture::grant());

    $this->withHeaders([
        'X-Ilmu360-Client-Origin' => 'iosapp',
        'X-Ilmu360-Client-Name' => 'ilmu360 iOS',
    ])->postJson('/api/v1/mobile/telemetry/events', [
        'anonymous_id' => 'ios-installation-123',
        'events' => [[
            'event_name' => 'screen.viewed',
            'properties' => [
                'client_origin' => 'web',
                'client_name' => 'spoofed client',
                'client_transport' => 'web',
                'telemetry_channel' => 'spoofed channel',
                'batch_index' => 99,
                'route_name' => 'spoofed.route',
                'request_method' => 'SPOOFED',
                'entrypoint' => 'push_notification',
            ],
        ]],
    ])->assertAccepted();

    $event = SignalEvent::query()->where('event_name', 'screen.viewed')->first();

    expect($event)->not->toBeNull()
        ->and(data_get($event?->properties, 'client_origin'))->toBe('ios')
        ->and(data_get($event?->properties, 'client_name'))->toBe('ilmu360 iOS')
        ->and(data_get($event?->properties, 'client_transport'))->toBe('api')
        ->and(data_get($event?->properties, 'telemetry_channel'))->toBe('native_mobile_api')
        ->and(data_get($event?->properties, 'batch_index'))->toBe(1)
        ->and(data_get($event?->properties, 'route_name'))->toBe('api.client.mobile-telemetry.store')
        ->and(data_get($event?->properties, 'request_method'))->toBe('POST')
        ->and(data_get($event?->properties, 'entrypoint'))->toBe('push_notification');
});

it('accepts native mobile telemetry urls up to the documented length', function () {
    $this->withHeader('X-Signals-Consent-Token', SignalsConsentFixture::grant());

    $url = 'https://example.test/'.str_repeat('a', 1500);

    $this->withHeaders([
        'X-Ilmu360-Client-Origin' => 'iosapp',
    ])->postJson('/api/v1/mobile/telemetry/events', [
        'anonymous_id' => 'ios-installation-123',
        'events' => [[
            'event_name' => 'screen.viewed',
            'url' => $url,
        ]],
    ])
        ->assertAccepted()
        ->assertJsonPath('data.recorded_events', 1);

    $event = SignalEvent::query()->where('event_name', 'screen.viewed')->first();

    expect($event)->not->toBeNull()
        ->and($event?->url)->toBe($url);
});

it('attaches the authenticated user to native mobile telemetry events when a bearer token is present', function () {
    $this->withHeader('X-Signals-Consent-Token', SignalsConsentFixture::grant(['analytics', 'identity_linkage']));

    $user = User::factory()->create();
    $token = $user->createToken('ios-device')->plainTextToken;

    $this->withToken($token)
        ->withHeaders([
            'X-Ilmu360-Client-Origin' => 'androidapp',
            'X-Ilmu360-Client-Name' => 'ilmu360 Android',
        ])
        ->postJson('/api/v1/mobile/telemetry/events', [
            'anonymous_id' => 'android-installation-123',
            'events' => [
                [
                    'event_name' => 'screen.viewed',
                    'screen_name' => 'discover',
                ],
            ],
        ])
        ->assertAccepted()
        ->assertJsonPath('data.authenticated', true)
        ->assertJsonPath('data.client.client_origin', 'android');

    $event = SignalEvent::query()->where('event_name', 'screen.viewed')->first();

    expect($event)->not->toBeNull()
        ->and($event?->identity?->external_id)->toBe($user->id)
        ->and($event?->identity?->anonymous_id)->toBe('android-installation-123')
        ->and(data_get($event?->properties, 'client_origin'))->toBe('android');
});

it('requires an anonymous or session identifier when native mobile telemetry is anonymous', function () {
    $this->withHeaders([
        'X-Ilmu360-Client-Origin' => 'iosapp',
    ])->postJson('/api/v1/mobile/telemetry/events', [
        'events' => [
            [
                'event_name' => 'screen.viewed',
                'screen_name' => 'home',
            ],
        ],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['anonymous_id']);
});

it('rejects non-native origins on the dedicated mobile telemetry endpoint', function () {
    $this->withHeaders([
        'X-Ilmu360-Client-Origin' => 'web',
    ])->postJson('/api/v1/mobile/telemetry/events', [
        'anonymous_id' => 'browser-installation-123',
        'events' => [
            [
                'event_name' => 'screen.viewed',
                'screen_name' => 'home',
            ],
        ],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['client_origin']);
});

it('does not allow query origins to replace the required native mobile origin header', function () {
    $this->postJson('/api/v1/mobile/telemetry/events?origin=android', [
        'anonymous_id' => 'android-installation-123',
        'events' => [
            [
                'event_name' => 'screen.viewed',
                'screen_name' => 'home',
            ],
        ],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['client_origin']);
});

it('prefers the explicit native header origin over conflicting query metadata', function () {
    $this->withHeader('X-Signals-Consent-Token', SignalsConsentFixture::grant());

    $this->withHeaders([
        'X-Ilmu360-Client-Origin' => 'iosapp',
    ])->postJson('/api/v1/mobile/telemetry/events?origin=web', [
        'anonymous_id' => 'ios-installation-123',
        'events' => [
            [
                'event_name' => 'screen.viewed',
                'screen_name' => 'discover',
            ],
        ],
    ])
        ->assertAccepted()
        ->assertJsonPath('data.client.client_origin', 'ios');

    $event = SignalEvent::query()->where('event_name', 'screen.viewed')->first();

    expect($event)->not->toBeNull()
        ->and(data_get($event?->properties, 'client_origin'))->toBe('ios')
        ->and(data_get($event?->properties, 'client_origin_source'))->toBe('header:X-Ilmu360-Client-Origin');
});

it('accepts native mobile telemetry even when ingestion fails and reports dropped events', function () {
    $this->mock(SignalIngestion::class, function (MockInterface $mock): void {
        $mock->shouldReceive('handle')->once()->andThrow(new RuntimeException('Signals ingestion failed.'));
    });

    $this->withHeaders([
        'X-Ilmu360-Client-Origin' => 'iosapp',
        'X-Signals-Consent-Token' => str_repeat('a', 64),
    ])->postJson('/api/v1/mobile/telemetry/events', [
        'anonymous_id' => 'ios-installation-123',
        'events' => [
            [
                'event_name' => 'screen.viewed',
                'screen_name' => 'home',
            ],
        ],
    ])
        ->assertAccepted()
        ->assertJsonPath('data.received_events', 1)
        ->assertJsonPath('data.recorded_events', 0)
        ->assertJsonPath('data.dropped_events', 1);

    expect(SignalEvent::query()->where('event_name', 'screen.viewed')->exists())->toBeFalse();
});

it('rejects disallowed or trusted mobile telemetry fields', function () {
    $headers = ['X-Ilmu360-Client-Origin' => 'iosapp'];

    $this->withHeaders($headers)
        ->postJson('/api/v1/mobile/telemetry/events', [
            'anonymous_id' => 'ios-installation-123',
            'events' => [['event_name' => 'order.paid']],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('event_name');

    $this->withHeaders($headers)
        ->postJson('/api/v1/mobile/telemetry/events', [
            'anonymous_id' => 'ios-installation-123',
            'events' => [[
                'event_name' => 'screen.viewed',
                'properties' => ['transaction_id' => 'txn-forbidden'],
            ]],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transaction_id');
});

it('keys anonymous telemetry limits by trusted network identity instead of submitted identifiers', function (): void {
    $limiter = RateLimiter::limiter('mobile-telemetry');

    $first = Request::create('/api/v1/mobile/telemetry/events', 'POST', [
        'anonymous_id' => 'first-installation',
    ], server: ['REMOTE_ADDR' => '203.0.113.1']);
    $rotated = Request::create('/api/v1/mobile/telemetry/events', 'POST', [
        'anonymous_id' => ['malformed'],
        'session_identifier' => 'rotated-session',
    ], server: ['REMOTE_ADDR' => '203.0.113.1']);
    $other = Request::create('/api/v1/mobile/telemetry/events', 'POST', [
        'anonymous_id' => 'first-installation',
    ], server: ['REMOTE_ADDR' => '203.0.113.2']);

    foreach ([$first, $rotated, $other] as $request) {
        $request->setUserResolver(static fn () => null);
    }

    expect($limiter($first)->key)->toBe($limiter($rotated)->key)
        ->and($limiter($first)->key)->not->toBe($limiter($other)->key);

    $user = User::factory()->create();
    $first->setUserResolver(static fn () => $user);
    $other->setUserResolver(static fn () => $user);

    expect($limiter($first)->key)->toBe($limiter($other)->key)
        ->and($limiter($first)->key)->not->toBe($limiter($rotated)->key);
});

it('rejects oversized event property objects and non-list event batches', function (): void {
    $headers = ['X-Ilmu360-Client-Origin' => 'iosapp'];

    $this->withHeaders($headers)->postJson('/api/v1/mobile/telemetry/events', [
        'anonymous_id' => 'audit-installation',
        'events' => [['event_name' => 'audit.oversize', 'properties' => ['large' => str_repeat('x', 16384)]]],
    ])->assertUnprocessable();

    $this->withHeaders($headers)->postJson('/api/v1/mobile/telemetry/events', [
        'anonymous_id' => 'audit-installation',
        'events' => ['arbitrary-key' => ['event_name' => 'audit.non_list']],
    ])->assertUnprocessable();

    expect(SignalEvent::query()->whereIn('event_name', ['audit.oversize', 'audit.non_list'])->exists())->toBeFalse();
});

it('does not retain native telemetry when analytics consent is absent', function (): void {
    $this->withHeaders(['X-Ilmu360-Client-Origin' => 'iosapp'])
        ->postJson('/api/v1/mobile/telemetry/events', [
            'anonymous_id' => 'no-consent-installation',
            'events' => [['event_name' => 'screen.viewed']],
        ])
        ->assertAccepted()
        ->assertJsonPath('data.recorded_events', 0)
        ->assertJsonPath('data.dropped_events', 1);

    expect(SignalEvent::query()->where('event_name', 'screen.viewed')->exists())->toBeFalse();
});
