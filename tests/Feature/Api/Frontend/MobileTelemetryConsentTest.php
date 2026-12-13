<?php

declare(strict_types=1);

use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Api\IdentityLinkAdministration;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use App\Features\Identity\Api\AccountAccess;
use App\Features\Identity\Api\AccountSettingsStore;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;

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

it('does not create a consent record when an unconsented bearer logs out', function (): void {
    $token = User::factory()->create()->createToken('Unconsented device');
    $before = SignalConsent::query()->count();

    $this->withToken($token->plainTextToken)->postJson(route('api.auth.logout'))->assertOk();

    expect(SignalConsent::query()->count())->toBe($before);
});

it('withdraws only the revoked bearer grant and all remaining grants on bulk revocation', function (): void {
    $user = User::factory()->create();
    $first = $user->createToken('First device');
    $second = $user->createToken('Second device');
    $url = '/api/v1/mobile/telemetry/consent';

    $this->withHeader('X-Ilmu360-Client-Origin', 'iosapp')->withToken($first->plainTextToken)
        ->postJson($url, ['decision' => 'allow'])->assertOk();
    Auth::forgetGuards();
    $this->withToken($second->plainTextToken)->postJson($url, ['decision' => 'allow'])->assertOk();

    $store = app(AccountSettingsStore::class);
    expect($store->revokeToken((string) $user->getKey(), $first->accessToken->getKey()))->toBeTrue()
        ->and(SignalConsent::query()->where('status', 'withdrawn')->count())->toBe(1)
        ->and(SignalConsent::query()->where('status', 'granted')->count())->toBe(1);

    $store->revokeAllTokens((string) $user->getKey());
    expect(SignalConsent::query()->where('status', 'granted')->count())->toBe(0)
        ->and(SignalConsent::query()->where('status', 'withdrawn')->count())->toBe(2);
});

it('requires separate authenticated identity consent and associates two devices without merging grants', function (): void {
    $url = '/api/v1/mobile/telemetry/consent';
    $choice = ['decision' => 'allow', 'identity_linkage' => true, 'anonymous_id' => 'first-installation'];
    $this->withHeader('X-Ilmu360-Client-Origin', 'iosapp')
        ->postJson($url, $choice)->assertUnprocessable()->assertJsonValidationErrors('identity_linkage');

    $user = User::factory()->create();
    $first = $user->createToken('First device');
    $second = $user->createToken('Second device');
    $this->withToken($first->plainTextToken)
        ->postJson($url, ['decision' => 'allow'])->assertOk()->assertJsonPath('data.identity_linkage', false);
    expect(SignalIdentity::query()->count())->toBe(0);

    $this->postJson($url, $choice)->assertOk()->assertJsonPath('data.identity_linkage', true);
    Auth::forgetGuards();
    $this->withToken($second->plainTextToken)
        ->postJson($url, [...$choice, 'anonymous_id' => 'second-installation', 'external_id' => 'client-forgery'])
        ->assertOk()->assertJsonPath('data.identity_linkage', true);

    $identities = SignalIdentity::query()->orderBy('anonymous_id')->get();
    expect($identities)->toHaveCount(2)
        ->and($identities[0]->consent_id)->not->toBe($identities[1]->consent_id)
        ->and($identities[0]->external_id)->toBe($identities[1]->external_id)
        ->and($identities[0]->external_id)->toBe((string) $user->getKey());

    app(AccountSettingsStore::class)->revokeToken((string) $user->getKey(), $first->accessToken->getKey());
    expect($identities[0]->fresh()->external_id)->toBeNull()
        ->and($identities[1]->fresh()->external_id)->not->toBeNull();
});

it('limits native consent expiry to both the bearer expiry and Sanctum maximum age', function (): void {
    config()->set('sanctum.expiration', 5);
    $user = User::factory()->create();
    $url = '/api/v1/mobile/telemetry/consent';
    $first = $user->createToken('Short lived device', ['*'], now()->addMinutes(2));

    $grant = $this->withHeader('X-Ilmu360-Client-Origin', 'iosapp')->withToken($first->plainTextToken)
        ->postJson($url, ['decision' => 'allow'])->assertOk();

    expect(CarbonImmutable::parse($grant->json('data.expires_at'))->timestamp)
        ->toBe($first->accessToken->expires_at->timestamp);

    Auth::forgetGuards();
    $second = $user->createToken('Maximum age device', ['*'], now()->addDay());
    $renewed = $this->withToken($second->plainTextToken)
        ->postJson($url, ['decision' => 'allow'])->assertOk();

    expect(CarbonImmutable::parse($renewed->json('data.expires_at'))->timestamp)
        ->toBe($second->accessToken->created_at->copy()->addMinutes(5)->timestamp);
});

it('withdraws revoked bearer consent even while its tracked property is disabled', function (): void {
    $user = User::factory()->create();
    $token = $user->createToken('Disabled property device');
    $grant = $this->withHeader('X-Ilmu360-Client-Origin', 'iosapp')->withToken($token->plainTextToken)
        ->postJson('/api/v1/mobile/telemetry/consent', ['decision' => 'allow'])->assertOk();

    $property = TrackedProperty::query()->where('write_key', $grant->json('data.write_key'))->sole();
    $consent = SignalConsent::query()->where('tracked_property_id', $property->id)->where('status', 'granted')->sole();
    $property->update(['is_active' => false]);

    expect(app(AccountSettingsStore::class)->revokeToken((string) $user->getKey(), $token->accessToken->getKey()))->toBeTrue()
        ->and($consent->fresh()->status)->toBe('withdrawn')
        ->and($consent->fresh()->token_hash)->toBeNull();

    $property->update(['is_active' => true]);
    Auth::forgetGuards();
    $this->flushHeaders()->withHeader('Origin', (string) config('app.url'))
        ->postJson($grant->json('data.batch_endpoint'), [
            'write_key' => $grant->json('data.write_key'),
            'events' => [[
                'event_name' => 'custom.mobile.screen',
                'event_category' => 'screen_view',
                'idempotency_key' => 'reactivated-property-after-logout',
                'anonymous_id' => 'disabled-property-visitor',
                'session_identifier' => 'disabled-property-session',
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

it('honors explicit guest denial while the original tracked property is disabled', function (): void {
    $url = '/api/v1/mobile/telemetry/consent';
    $this->withHeader('X-Ilmu360-Client-Origin', 'iosapp');
    $grant = $this->postJson($url, ['decision' => 'allow'])->assertOk();
    $property = TrackedProperty::query()->where('write_key', $grant->json('data.write_key'))->sole();
    $consent = SignalConsent::query()->where('tracked_property_id', $property->id)->where('status', 'granted')->sole();
    $property->update(['is_active' => false]);

    $this->withHeader('X-Signals-Consent-Handle', $grant->json('data.consent_handle'))
        ->postJson($url, ['decision' => 'deny'])->assertOk()
        ->assertJsonPath('data.allowed', false);
    expect($consent->fresh()->status)->toBe('withdrawn')
        ->and($consent->fresh()->token_hash)->toBeNull();

    $this->postJson($url, ['decision' => 'deny'])->assertOk();
    expect(SignalConsent::query()->where('tracked_property_id', $property->id)->count())->toBe(1);
});

it('treats a blank consent handle as omitted and rejects nonempty invalid handles', function (): void {
    $url = '/api/v1/mobile/telemetry/consent';
    $this->withHeader('X-Ilmu360-Client-Origin', 'ios')
        ->withHeader('X-Signals-Consent-Handle', '')
        ->postJson($url, ['decision' => 'deny'])->assertOk()->assertJsonPath('data.consent_handle', null);

    $this->withHeader('X-Signals-Consent-Handle', '   ')
        ->postJson($url, ['decision' => 'allow'])->assertOk()->assertJsonPath('data.allowed', true);
    $this->withHeader('X-Signals-Consent-Handle', 'invalid')
        ->postJson($url, ['decision' => 'deny'])->assertUnprocessable()->assertJsonValidationErrors('consent_handle');
});

it('revokes all bearer tokens and withdraws their grants on password reset', function (string $method): void {
    $user = User::factory()->create();
    $first = $user->createToken('First device');
    $second = $user->createToken('Second device');
    $user->createToken('Unconsented device');
    $url = '/api/v1/mobile/telemetry/consent';

    $this->withHeader('X-Ilmu360-Client-Origin', 'ios')->withToken($first->plainTextToken)
        ->postJson($url, ['decision' => 'allow'])->assertOk();
    Auth::forgetGuards();
    $this->withToken($second->plainTextToken)->postJson($url, ['decision' => 'allow'])->assertOk();

    $access = app(AccountAccess::class);
    if ($method === 'resetPassword') {
        $access->resetPassword((string) $user->getKey(), 'new-password');
    } else {
        $access->persistResetPassword((string) $user->getKey(), 'new-password');
    }

    expect($user->tokens()->count())->toBe(0)
        ->and(Hash::check('new-password', (string) $user->fresh()->getAuthPassword()))->toBeTrue()
        ->and(SignalConsent::query()->where('status', 'granted')->count())->toBe(0)
        ->and(SignalConsent::query()->where('status', 'withdrawn')->count())->toBe(2);

    Auth::forgetGuards();
    $this->postJson($url, ['decision' => 'allow'])->assertUnauthorized();
})->with(['resetPassword', 'persistResetPassword']);

it('retires linked identity and queued observations when analytics consent is downgraded', function (): void {
    $user = User::factory()->create();
    $token = $user->createToken('Linked device');
    $url = '/api/v1/mobile/telemetry/consent';

    $this->withHeader('X-Ilmu360-Client-Origin', 'ios')->withToken($token->plainTextToken);
    $grant = $this->postJson($url, ['decision' => 'allow', 'identity_linkage' => true, 'anonymous_id' => 'linked-installation'])
        ->assertOk()->assertJsonPath('data.identity_linkage', true);
    $identity = SignalIdentity::query()->sole();
    $event = [
        'event_name' => 'custom.mobile.screen',
        'event_category' => 'screen_view',
        'idempotency_key' => 'linked-processed',
        'anonymous_id' => 'linked-installation',
        'session_identifier' => 'linked-session',
        'consent_token' => $grant->json('data.consent_token'),
        'consent_revision' => $grant->json('data.consent_revision'),
        'properties' => ['client_origin' => 'mobile', 'client_platform' => 'ios', 'app_version' => '1.0.0', 'app_build' => '42', 'screen' => 'catalog'],
    ];
    $this->withHeader('Origin', (string) config('app.url'))
        ->postJson($grant->json('data.batch_endpoint'), ['write_key' => $grant->json('data.write_key'), 'events' => [$event]])
        ->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');
    $this->artisan('signals:process-inbox')->assertSuccessful();
    $session = SignalSession::query()->where('consent_id', $identity->consent_id)->sole();
    $this->postJson($grant->json('data.batch_endpoint'), ['write_key' => $grant->json('data.write_key'), 'events' => [[...$event, 'idempotency_key' => 'linked-pending']]])
        ->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');

    $renewed = $this->withHeader('X-Signals-Consent-Handle', $grant->json('data.consent_handle'))
        ->postJson($url, ['decision' => 'allow', 'identity_linkage' => false])->assertOk()
        ->assertJsonPath('data.identity_linkage', false);
    expect($renewed->json('data.consent_revision'))->not->toBe($grant->json('data.consent_revision'))
        ->and($identity->fresh()->external_id)->toBeNull()
        ->and($identity->fresh()->anonymous_id)->toBeNull()
        ->and($session->fresh()->session_identifier)->toBeNull()
        ->and(SignalInbox::query()->where('idempotency_key', 'linked-pending')->sole()->status)->toBe('discarded');
    $this->postJson($grant->json('data.batch_endpoint'), ['write_key' => $grant->json('data.write_key'), 'events' => [[...$event, 'idempotency_key' => 'linked-stale']]])
        ->assertAccepted()->assertJsonPath('receipts.0.code', 'consent_denied');
});

it('returns forbidden and rolls back the grant when the identity authority refuses linkage', function (): void {
    $token = User::factory()->create()->createToken('Device');
    $url = '/api/v1/mobile/telemetry/consent';
    $this->withHeader('X-Ilmu360-Client-Origin', 'ios')->withToken($token->plainTextToken);
    $grant = $this->postJson($url, ['decision' => 'allow'])->assertOk();
    $consent = SignalConsent::query()->where('status', 'granted')->sole();
    $before = $consent->getAttributes();

    $this->mock(IdentityLinkAdministration::class, function ($mock): void {
        $mock->shouldReceive('link')->once()->andThrow(new SignalConsentDenied);
    });
    $this->withHeader('X-Signals-Consent-Handle', $grant->json('data.consent_handle'))
        ->postJson($url, ['decision' => 'allow', 'identity_linkage' => true, 'anonymous_id' => 'denied-installation'])
        ->assertForbidden();

    expect($consent->fresh()->getAttributes())->toBe($before)
        ->and(SignalIdentity::query()->count())->toBe(0);
});
