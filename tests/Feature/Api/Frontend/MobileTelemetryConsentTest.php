<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use Illuminate\Support\Facades\Crypt;

it('issues and withdraws explicit native analytics consent through the real HTTP endpoints', function (): void {
    $consentUrl = '/api/v1/mobile/telemetry/consent';
    $eventsUrl = '/api/v1/mobile/telemetry/events';
    $payload = [
        'anonymous_id' => 'native-consent-proof',
        'events' => [['event_name' => 'screen.viewed']],
    ];

    $this->withHeader('X-Ilmu360-Client-Origin', 'iosapp');
    $this->postJson($eventsUrl, $payload)->assertAccepted()->assertJsonPath('data.recorded_events', 0);
    $this->postJson($consentUrl, [])->assertUnprocessable();
    $this->postJson($consentUrl, ['decision' => 'deny'])
        ->assertOk()
        ->assertJsonPath('data.allowed', false)
        ->assertJsonPath('data.consent_token', null);

    $grant = $this->postJson($consentUrl, ['decision' => 'allow'])
        ->assertOk()
        ->assertJsonPath('data.allowed', true);
    expect($grant->headers->get('Cache-Control'))->toContain('no-store');

    $token = $grant->json('data.consent_token');
    $handle = $grant->json('data.consent_handle');
    expect($token)->toMatch('/\A[a-f0-9]{64}\z/')
        ->and($handle)->toBeString()->not->toBe($token);

    $this->withHeader('X-Signals-Consent-Token', $token)
        ->postJson($eventsUrl, $payload)->assertAccepted()->assertJsonPath('data.recorded_events', 1);
    expect(SignalEvent::query()->where('event_name', 'screen.viewed')->count())->toBe(1);

    $this->withHeader('X-Signals-Consent-Handle', $handle)
        ->postJson($consentUrl, ['decision' => 'deny'])
        ->assertOk()
        ->assertJsonPath('data.allowed', false)
        ->assertJsonPath('data.consent_token', null);

    $this->postJson($eventsUrl, $payload)->assertAccepted()->assertJsonPath('data.recorded_events', 0);
    expect(SignalEvent::query()->where('event_name', 'screen.viewed')->count())->toBe(1);

    $renewed = $this->postJson($consentUrl, ['decision' => 'allow'])->assertOk();
    expect($renewed->json('data.consent_handle'))->toBe($handle)
        ->and($renewed->json('data.consent_token'))->not->toBe($token);
    $this->postJson($eventsUrl, $payload)->assertAccepted()->assertJsonPath('data.recorded_events', 0);
    $this->withHeader('X-Signals-Consent-Token', $renewed->json('data.consent_token'))
        ->postJson($eventsUrl, $payload)->assertAccepted()->assertJsonPath('data.recorded_events', 1);
});

it('rejects non-native origin and forged or cross-property consent handles', function (): void {
    $url = '/api/v1/mobile/telemetry/consent';

    $this->postJson($url, ['decision' => 'allow'])->assertUnprocessable()->assertJsonValidationErrors('client_origin');
    $this->withHeader('X-Ilmu360-Client-Origin', 'androidapp')
        ->withHeader('X-Signals-Consent-Handle', 'forged')
        ->postJson($url, ['decision' => 'allow'])->assertUnprocessable()->assertJsonValidationErrors('consent_handle');

    $this->withHeader('X-Signals-Consent-Handle', Crypt::encryptString('mobile-signals-consent:other-property:'.str_repeat('a', 64)))
        ->postJson($url, ['decision' => 'deny'])->assertUnprocessable()->assertJsonValidationErrors('consent_handle');
});
