<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;

it('requires an explicit native analytics consent choice', function (): void {
    $url = '/api/v1/mobile/telemetry/consent';

    $this->withHeader('X-Ilmu360-Client-Origin', 'iosapp');
    $this->postJson($url, [])->assertUnprocessable();
    $this->postJson($url, ['decision' => 'deny'])->assertOk()
        ->assertJsonPath('data.allowed', false)
        ->assertJsonPath('data.consent_token', null);

    $grant = $this->postJson($url, ['decision' => 'allow'])->assertOk()
        ->assertJsonPath('data.allowed', true);
    expect($grant->headers->get('Cache-Control'))->toContain('no-store')
        ->and($grant->json('data.consent_token'))->toMatch('/\\A[a-f0-9]{64}\\z/')
        ->and($grant->json('data.consent_handle'))->toBeString()->not->toBe($grant->json('data.consent_token'));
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

it('uses the issued native grant with the shared durable batch protocol and fences stale deliveries', function (): void {
    $url = '/api/v1/mobile/telemetry/consent';
    $this->withHeader('X-Ilmu360-Client-Origin', 'androidapp');
    $grant = $this->postJson($url, ['decision' => 'allow'])->assertOk();
    $token = $grant->json('data.consent_token');
    $revision = $grant->json('data.consent_revision');
    $writeKey = $grant->json('data.write_key');
    $endpoint = $grant->json('data.batch_endpoint');
    expect($token)->toMatch('/\\A[a-f0-9]{64}\\z/')
        ->and($revision)->toMatch('/\\A[a-f0-9]{64}\\z/')
        ->and($writeKey)->toBeString()->not->toBeEmpty()
        ->and($endpoint)->toBe(route('signals.collect.browser-batch', absolute: false));

    $event = [
        'event_name' => 'custom.mobile.screen',
        'event_category' => 'screen_view',
        'idempotency_key' => 'native-sdk-1',
        'anonymous_id' => 'native-sdk-installation',
        'session_identifier' => 'native-sdk-session',
        'consent_token' => $token,
        'consent_revision' => $revision,
        'properties' => ['client_origin' => 'mobile', 'client_platform' => 'android', 'app_version' => '1.0.0', 'app_build' => '42', 'screen' => 'catalog'],
    ];

    $payload = ['write_key' => $writeKey, 'events' => [$event]];
    $this->postJson($endpoint, $payload)->assertUnprocessable()->assertJsonValidationErrors('write_key');
    $this->withHeader('Origin', (string) config('app.url'));
    $this->postJson($endpoint, $payload)->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');
    $this->postJson($endpoint, $payload)->assertAccepted()->assertJsonPath('receipts.0.duplicate', true);
    $this->artisan('signals:process-inbox')->assertSuccessful();
    expect(SignalEvent::query()->where('event_name', 'custom.mobile.screen')->count())->toBe(1)
        ->and(SignalInbox::query()->where('idempotency_key', 'native-sdk-1')->sole()->payload)->not->toHaveKey('consent_token');

    $this->postJson($endpoint, ['write_key' => $writeKey, 'events' => [[...$event, 'idempotency_key' => 'native-sdk-queued']]])
        ->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');
    $this->withHeader('X-Signals-Consent-Handle', $grant->json('data.consent_handle'))
        ->postJson($url, ['decision' => 'deny'])->assertOk()
        ->assertJsonPath('data.consent_token', null)
        ->assertJsonPath('data.consent_revision', null)
        ->assertJsonPath('data.write_key', null)
        ->assertJsonPath('data.batch_endpoint', null);
    expect(SignalInbox::query()->where('idempotency_key', 'native-sdk-queued')->sole()->status)->toBe('discarded');

    $this->postJson($endpoint, ['write_key' => $writeKey, 'events' => [[...$event, 'idempotency_key' => 'native-sdk-stale']]])
        ->assertAccepted()->assertJsonPath('receipts.0.code', 'consent_denied');
    $renewed = $this->postJson($url, ['decision' => 'allow'])->assertOk();
    expect($renewed->json('data.consent_revision'))->not->toBe($revision);
    $this->postJson($endpoint, ['write_key' => $writeKey, 'events' => [[...$event, 'idempotency_key' => 'native-sdk-mismatch', 'consent_token' => $renewed->json('data.consent_token')]]])
        ->assertAccepted()->assertJsonPath('receipts.0.code', 'consent_denied');
});

it('binds native consent handles to the authorized bearer session and withdraws on logout', function (): void {
    $url = '/api/v1/mobile/telemetry/consent';
    $first = User::factory()->create()->createToken('First device');
    $second = User::factory()->create()->createToken('Second device');

    $this->withHeader('X-Ilmu360-Client-Origin', 'iosapp');
    $grant = $this->withToken($first->plainTextToken)
        ->postJson($url, ['decision' => 'allow'])->assertOk();
    $handle = $grant->json('data.consent_handle');
    $this->withHeader('X-Signals-Consent-Handle', $handle);

    Auth::forgetGuards();
    $this->withToken($second->plainTextToken)
        ->postJson($url, ['decision' => 'allow'])->assertUnprocessable()
        ->assertJsonValidationErrors('consent_handle');

    Auth::forgetGuards();
    $this->flushHeaders()->withToken($first->plainTextToken)->postJson(route('api.auth.logout'))->assertOk();

    Auth::forgetGuards();
    $this->withHeader('X-Ilmu360-Client-Origin', 'iosapp')
        ->postJson($url, ['decision' => 'allow'])->assertUnauthorized();

    Auth::forgetGuards();
    $this->flushHeaders()->withHeader('Origin', (string) config('app.url'))
        ->postJson($grant->json('data.batch_endpoint'), [
            'write_key' => $grant->json('data.write_key'),
            'events' => [[
                'event_name' => 'custom.mobile.screen',
                'event_category' => 'screen_view',
                'idempotency_key' => 'after-native-logout',
                'anonymous_id' => 'native-logout-installation',
                'session_identifier' => 'native-logout-session',
                'consent_token' => $grant->json('data.consent_token'),
                'consent_revision' => $grant->json('data.consent_revision'),
                'properties' => ['client_origin' => 'mobile', 'client_platform' => 'ios', 'app_version' => '1.0.0', 'app_build' => '42', 'screen' => 'catalog'],
            ]],
        ])->assertAccepted()->assertJsonPath('receipts.0.code', 'consent_denied');
});

it('isolates bearer account consent limits from guests sharing the same address', function (): void {
    $url = '/api/v1/mobile/telemetry/consent';
    $first = User::factory()->create()->createToken('First device');
    $second = User::factory()->create()->createToken('Second device');

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.31'])
        ->withHeader('X-Ilmu360-Client-Origin', 'iosapp');

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->postJson($url, ['decision' => 'deny'])->assertOk();
    }

    $this->postJson($url, ['decision' => 'deny'])->assertTooManyRequests();

    for ($attempt = 0; $attempt < 10; $attempt++) {
        Auth::forgetGuards();
        $this->withToken($first->plainTextToken)->postJson($url, ['decision' => 'deny'])->assertOk();
    }

    Auth::forgetGuards();
    $this->withToken($first->plainTextToken)->postJson($url, ['decision' => 'deny'])->assertTooManyRequests();

    Auth::forgetGuards();
    $this->withToken($second->plainTextToken)->postJson($url, ['decision' => 'deny'])->assertOk();
});
