<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Engagement\Features\Counters\Actions\UpdateEngagementCountersAction;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use App\Features\Events\Models\Event;
use App\Features\Identity\Api\AccountAccess;
use App\Features\Identity\Api\AccountPreferences;
use App\Features\Identity\Api\PrayerType;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Spatie\DeletedModels\Models\DeletedModel;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    config()->set('services.google.client_id', 'google-client-id');
    config()->set('services.google.client_secret', 'google-client-secret');
    config()->set('services.google.redirect', 'https://ilmu360.test/oauth/google/callback');
});

it('registers an api user and returns a bearer token', function () {
    $response = $this->postJson(route('api.auth.register'), [
        'name' => 'Mobile User',
        'email' => 'mobile@example.test',
        'password' => 'password',
        'password_confirmation' => 'password',
        'device_name' => 'iPhone 15 Pro',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.user.email', 'mobile@example.test')
        ->assertJsonPath('data.access_token', fn (string $token) => filled($token));

    $token = $response->json('data.access_token');

    $this->withToken($token)
        ->getJson('/api/v1/user')
        ->assertOk()
        ->assertJsonPath('data.email', 'mobile@example.test')
        ->assertJsonPath('data.current_team_id', null)
        ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));
});

it('rolls back api registration when issuing its initial token is vetoed', function () {
    EventFacade::fake([Registered::class]);
    PersonalAccessToken::creating(static fn (): bool => false);

    $this->withoutExceptionHandling();

    expect(fn () => $this->postJson(route('api.auth.register'), [
        'name' => 'Token Veto User',
        'email' => 'token-veto@example.test',
        'password' => 'password',
        'password_confirmation' => 'password',
        'device_name' => 'Vetoed Device',
    ]))->toThrow(RuntimeException::class, 'Account token creation was vetoed.');

    $this->assertDatabaseMissing('users', ['email' => 'token-veto@example.test']);
    $this->assertDatabaseMissing('personal_access_tokens', ['name' => 'Vetoed Device']);
    EventFacade::assertNotDispatched(Registered::class);
});

it('logs in an api user with phone credentials and returns a bearer token', function () {
    User::factory()->create([
        'phone' => '+60111222333',
        'password' => 'password',
    ]);

    $response = $this->postJson(route('api.auth.login'), [
        'login' => '+60111222333',
        'password' => 'password',
        'device_name' => 'Pixel 9',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.user.phone', '+60111222333')
        ->assertJsonPath('data.access_token', fn (string $token) => filled($token));
});

it('rejects incorrect credentials without locking the account row', function (): void {
    $user = User::factory()->create(['password' => 'password']);
    $locks = [];
    DB::listen(static function (QueryExecuted $query) use (&$locks): void {
        if (str_contains(strtolower($query->sql), 'for update') && str_contains($query->sql, '"users"')) {
            $locks[] = $query->sql;
        }
    });

    expect(fn () => app(AccountAccess::class)->authenticate((string) $user->email, 'incorrect', 'Invalid Device'))
        ->toThrow(ValidationException::class)
        ->and($locks)->toBeEmpty();
});

it('rejects issuance when the verified password changes before the account lock', function (): void {
    $user = User::factory()->create(['password' => 'password']);
    $replacementHash = Hash::make('replacement-password');

    Hash::partialMock()->shouldReceive('check')->once()->andReturnUsing(static function () use ($user, $replacementHash): bool {
        DB::table('users')->where('id', $user->getKey())->update(['password' => $replacementHash]);

        return true;
    });

    expect(fn () => app(AccountAccess::class)->authenticate((string) $user->email, 'password', 'Stale Device'))
        ->toThrow(ValidationException::class)
        ->and($user->tokens()->where('name', 'Stale Device')->exists())->toBeFalse();
});

it('serializes the auth user payload with verification timestamps and timezone', function () {
    $emailVerifiedAt = now()->startOfSecond();
    $phoneVerifiedAt = now()->addMinute()->startOfSecond();

    $user = User::factory()->create([
        'email' => 'verified-auth@example.test',
        'phone' => '+60119998877',
        'timezone' => 'Asia/Kuala_Lumpur',
        'email_verified_at' => $emailVerifiedAt,
        'phone_verified_at' => $phoneVerifiedAt,
        'password' => 'password',
    ]);

    $this->postJson(route('api.auth.login'), [
        'login' => 'verified-auth@example.test',
        'password' => 'password',
        'device_name' => 'Galaxy S30',
    ])->assertOk()
        ->assertJsonPath('data.user.id', $user->id)
        ->assertJsonPath('data.user.email', 'verified-auth@example.test')
        ->assertJsonPath('data.user.phone', '+60119998877')
        ->assertJsonPath('data.user.timezone', 'Asia/Kuala_Lumpur')
        ->assertJsonPath('data.user.email_verified_at', $emailVerifiedAt->format(DateTimeInterface::ATOM))
        ->assertJsonPath('data.user.phone_verified_at', $phoneVerifiedAt->format(DateTimeInterface::ATOM));
});

it('preserves the authenticated user endpoint payload contract', function () {
    $dailyPrayerInstitution = Institution::factory()->create(['status' => 'verified']);
    $fridayPrayerInstitution = Institution::factory()->create(['status' => 'verified']);
    $previousTeam = getPermissionsTeamId();

    try {
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        if (! Role::query()->where('name', 'viewer')->where('guard_name', 'web')->exists()) {
            $roleRecord = new Role;
            $roleRecord->forceFill([
                'id' => (string) Str::uuid(),
                'name' => 'viewer',
                'guard_name' => 'web',
            ])->save();
        }

        $user = User::factory()->create([
            'name' => 'Current User',
            'email' => 'current-user@example.test',
            'phone' => '+60115550000',
            'timezone' => 'Asia/Kuala_Lumpur',
            'email_verified_at' => now()->subHour()->startOfSecond(),
            'phone_verified_at' => now()->subMinutes(30)->startOfSecond(),
        ]);

        app(AccountPreferences::class)->syncPrayerInstitutions((string) $user->getKey(), PrayerType::Daily, [$dailyPrayerInstitution->id]);
        app(AccountPreferences::class)->syncPrayerInstitutions((string) $user->getKey(), PrayerType::Friday, [$fridayPrayerInstitution->id]);

        $user->assignRole('viewer');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Sanctum::actingAs($user);

        $response = $this->getJson(route('api.user.show'));

        $response->assertOk()
            ->assertJsonPath('data.roles', ['viewer'])
            ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));

        $expectedPayload = $user->fresh()->toArray();
        $expectedPayload['daily_prayer_institution_ids'] = [$dailyPrayerInstitution->id];
        $expectedPayload['friday_prayer_institution_ids'] = [$fridayPrayerInstitution->id];

        expect($response->json('data'))->toEqual(array_merge($expectedPayload, [
            'roles' => ['viewer'],
        ]));
    } finally {
        setPermissionsTeamId($previousTeam);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
});

it('deletes the authenticated user account, revokes tokens, and keeps a sanitized restore snapshot', function () {
    $user = User::factory()->create([
        'name' => 'Deleting User',
        'email' => 'delete-me@example.test',
        'password' => 'password',
        'remember_token' => 'remember-me-token',
    ]);

    $engagementEvent = Event::factory()->create();

    withGlobalOwnerContext(function () use ($user, $engagementEvent): void {
        app(ManageInteractionsAction::class)->bookmark($user, $engagementEvent);
        $user->respond($engagementEvent, 'going');
    });

    $plainTextToken = $user->createToken('iPhone 17')->plainTextToken;
    $passportAccessTokenId = Str::random(80);

    DB::table('sessions')->insert([
        'id' => 'delete-me-session',
        'user_id' => $user->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Pest',
        'payload' => 'serialized-session',
        'last_activity' => now()->timestamp,
    ]);
    DB::table('password_reset_tokens')->insert([
        'email' => $user->email,
        'token' => 'password-reset-token',
        'created_at' => now(),
    ]);
    DB::table('oauth_auth_codes')->insert([
        'id' => Str::random(80),
        'user_id' => $user->id,
        'client_id' => (string) Str::uuid(),
        'scopes' => '[]',
        'revoked' => false,
        'expires_at' => now()->addMinutes(10),
    ]);
    DB::table('oauth_access_tokens')->insert([
        'id' => $passportAccessTokenId,
        'user_id' => $user->id,
        'client_id' => (string) Str::uuid(),
        'name' => 'passport-token',
        'scopes' => '[]',
        'revoked' => false,
        'created_at' => now(),
        'updated_at' => now(),
        'expires_at' => now()->addDay(),
    ]);
    DB::table('oauth_refresh_tokens')->insert([
        'id' => Str::random(80),
        'access_token_id' => $passportAccessTokenId,
        'revoked' => false,
        'expires_at' => now()->addMonth(),
    ]);
    DB::table('oauth_device_codes')->insert([
        'id' => Str::random(80),
        'user_id' => $user->id,
        'client_id' => (string) Str::uuid(),
        'user_code' => 'ABC12345',
        'scopes' => '[]',
        'revoked' => false,
        'user_approved_at' => now(),
        'last_polled_at' => null,
        'expires_at' => now()->addMinutes(10),
    ]);

    $response = $this->withToken($plainTextToken)->deleteJson(route('api.user.destroy'));

    $response->assertOk()
        ->assertJsonPath('message', 'Account deleted successfully.')
        ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));

    $this->assertDatabaseMissing('users', ['id' => $user->id]);
    $this->assertDatabaseHas('deleted_models', [
        'key' => $user->id,
        'model' => $user->getMorphClass(),
    ]);
    $this->assertDatabaseMissing('personal_access_tokens', [
        'tokenable_type' => User::class,
        'tokenable_id' => $user->id,
    ]);
    $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    $this->assertDatabaseMissing('oauth_auth_codes', ['user_id' => $user->id]);
    $this->assertDatabaseMissing('oauth_access_tokens', ['user_id' => $user->id]);
    $this->assertDatabaseMissing('oauth_refresh_tokens', ['access_token_id' => $passportAccessTokenId]);
    $this->assertDatabaseMissing('oauth_device_codes', ['user_id' => $user->id]);
    $this->assertDatabaseMissing('engagement_bookmarks', [
        'bookmarkable_type' => $engagementEvent->getMorphClass(),
        'bookmarkable_id' => $engagementEvent->id,
        'bookmarker_type' => $user->getMorphClass(),
        'bookmarker_id' => $user->id,
        'status' => 'active',
    ]);
    $this->assertDatabaseMissing((string) config('engagement.database.tables.responses'), [
        'respondable_type' => $engagementEvent->getMorphClass(),
        'respondable_id' => $engagementEvent->id,
        'responder_type' => $user->getMorphClass(),
        'responder_id' => $user->id,
        'response_type' => 'going',
    ]);
    expect($engagementEvent->fresh())
        ->not->toBeNull()
        ->and(withGlobalOwnerContext(fn (): int => app(UpdateEngagementCountersAction::class)->countBookmarks($engagementEvent)))->toBe(0)
        ->and(withGlobalOwnerContext(fn (): int => app(UpdateEngagementCountersAction::class)->countResponses($engagementEvent, 'going')))->toBe(0);

    $deletedModel = DeletedModel::query()
        ->where('key', $user->id)
        ->where('model', $user->getMorphClass())
        ->firstOrFail();

    expect($deletedModel->values)
        ->toMatchArray([
            'name' => 'Deleting User',
            'email' => 'delete-me@example.test',
        ])
        ->not->toHaveKey('password')
        ->not->toHaveKey('remember_token');
});

it('rejects invalid api login credentials', function () {
    User::factory()->create([
        'email' => 'mobile@example.test',
        'password' => 'password',
    ]);

    $this->postJson(route('api.auth.login'), [
        'login' => 'mobile@example.test',
        'password' => 'wrong-password',
        'device_name' => 'Pixel 9',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['login'])
        ->assertJsonPath('error.code', 'validation_error')
        ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));
});

it('rate limits repeated api login attempts for the same account fingerprint', function () {
    User::factory()->create([
        'email' => 'rate-limited@example.test',
        'password' => 'password',
    ]);

    $payload = [
        'login' => 'rate-limited@example.test',
        'password' => 'wrong-password',
        'device_name' => 'Pixel 9',
    ];

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson(route('api.auth.login'), $payload)->assertUnprocessable();
    }

    $this->postJson(route('api.auth.login'), $payload)->assertTooManyRequests();
});

it('logs in through google api token exchange and returns a bearer token', function () {
    $provider = Mockery::mock();
    $provider->shouldReceive('stateless')->once()->andReturnSelf();
    $provider->shouldReceive('userFromToken')->once()->with('eyJhbGciOiJSUzI1NiJ9.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.signature')->andReturn(
        SocialiteUser::fake([
            'id' => 'google-api-123',
            'name' => 'Mobile Google User',
            'email' => 'google-mobile@example.test',
            'avatar' => 'https://example.com/google-mobile.jpg',
            'email_verified' => true,
            'hd' => 'example.test',
        ])
    );

    Socialite::shouldReceive('driver')->once()->with('google')->andReturn($provider);

    $response = $this->postJson(route('api.auth.social.google'), [
        'id_token' => 'eyJhbGciOiJSUzI1NiJ9.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.signature',
        'device_name' => 'iPhone 16',
    ]);

    $response->assertOk()
        ->assertJsonPath('message', 'API Google login successful.')
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.user.email', 'google-mobile@example.test')
        ->assertJsonPath('data.access_token', fn (string $token) => filled($token));

    $this->assertDatabaseHas('socialite', [
        'provider' => 'google',
        'provider_id' => 'google-api-123',
        'avatar_url' => 'https://example.com/google-mobile.jpg',
    ]);
});

it('links an existing user during google api token exchange', function () {
    $user = User::factory()->unverified()->create([
        'email' => 'existing-google@example.test',
        'name' => 'Existing Google User',
    ]);

    $provider = Mockery::mock();
    $provider->shouldReceive('stateless')->once()->andReturnSelf();
    $provider->shouldReceive('userFromToken')->once()->with('eyJhbGciOiJSUzI1NiJ9.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.signature')->andReturn(
        SocialiteUser::fake([
            'id' => 'google-api-456',
            'name' => 'Existing Google User',
            'email' => 'existing-google@example.test',
            'avatar' => 'https://example.com/existing-google.jpg',
            'email_verified' => true,
            'hd' => 'example.test',
        ])
    );

    Socialite::shouldReceive('driver')->once()->with('google')->andReturn($provider);

    $this->postJson(route('api.auth.social.google'), [
        'id_token' => 'eyJhbGciOiJSUzI1NiJ9.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.signature',
        'device_name' => 'Pixel 10',
    ])->assertOk()
        ->assertJsonPath('data.user.email', 'existing-google@example.test');

    expect(User::query()->where('email', 'existing-google@example.test')->count())->toBe(1)
        ->and($user->fresh()?->email_verified_at)->not->toBeNull();

    $this->assertDatabaseHas('socialite', [
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => 'google-api-456',
    ]);
});

it('rejects google api token exchange when the provider is not configured', function () {
    config()->set('services.google.client_id', '');
    config()->set('services.google.client_secret', '');
    config()->set('services.google.redirect', '');

    $this->postJson(route('api.auth.social.google'), [
        'id_token' => 'eyJhbGciOiJSUzI1NiJ9.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.signature',
        'device_name' => 'iPhone 16',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['provider'])
        ->assertJsonPath('error.code', 'validation_error');
});

it('rejects invalid google api ID tokens', function () {
    $provider = Mockery::mock();
    $provider->shouldReceive('stateless')->once()->andReturnSelf();
    $provider->shouldReceive('userFromToken')->once()->with('eyJhbGciOiJSUzI1NiJ9.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.signatureinvalid')->andThrow(new RuntimeException('invalid token'));

    Socialite::shouldReceive('driver')->once()->with('google')->andReturn($provider);

    $this->postJson(route('api.auth.social.google'), [
        'id_token' => 'eyJhbGciOiJSUzI1NiJ9.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.signatureinvalid',
        'device_name' => 'Pixel 10',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['id_token'])
        ->assertJsonPath('error.code', 'validation_error');
});

it('revokes the current api token on logout', function () {
    $user = User::factory()->create();
    $token = $user->createToken('Test Device');

    $this->withToken($token->plainTextToken)
        ->postJson(route('api.auth.logout'))
        ->assertOk()
        ->assertJsonPath('message', 'API token revoked successfully.');

    expect(PersonalAccessToken::query()->count())->toBe(0);
});

it('returns success for session-authenticated logout without a bearer token', function () {
    $user = User::factory()->create();
    $token = $user->createToken('Other Device');

    $this->actingAs($user)
        ->postJson(route('api.auth.logout'))
        ->assertOk()
        ->assertJsonPath('message', 'API token revoked successfully.');

    expect(PersonalAccessToken::query()->whereKey($token->accessToken->id)->exists())->toBeTrue();
});

it('refuses bearer issuance when confirmed two-factor authentication is enabled', function (): void {
    $user = User::factory()->create(['password' => 'password', 'email' => 'two-factor@example.test']);
    $user->forceFill([
        'two_factor_secret' => encrypt('test-secret'),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $payload = [
        'login' => $user->email,
        'password' => 'password',
        'device_name' => 'Phone',
    ];

    $this->postJson(route('api.auth.login'), [...$payload, 'password' => 'invalid'])
        ->assertUnprocessable()->assertJsonValidationErrors(['login']);

    $this->postJson(route('api.auth.login'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors(['two_factor_required']);

    expect($user->tokens()->count())->toBe(0);

    $provider = Mockery::mock();
    $provider->shouldReceive('stateless')->once()->andReturnSelf();
    $provider->shouldReceive('userFromToken')->once()->andReturn(
        SocialiteUser::fake([
            'id' => 'two-factor-google',
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => true,
            'hd' => 'example.test',
        ])
    );
    Socialite::shouldReceive('driver')->once()->with('google')->andReturn($provider);

    $this->postJson(route('api.auth.social.google'), [
        'id_token' => 'eyJhbGciOiJSUzI1NiJ9.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.signature',
        'device_name' => 'Phone',
    ])->assertUnprocessable()->assertJsonValidationErrors(['two_factor_required']);

    expect($user->tokens()->count())->toBe(0);
    $this->assertDatabaseMissing('socialite', ['provider_id' => 'two-factor-google']);
});

it('rejects an opaque Google access token before provider lookup', function (): void {
    Socialite::shouldReceive('driver')->never();

    $this->postJson(route('api.auth.social.google'), [
        'id_token' => 'opaque-access-token',
        'device_name' => 'Phone',
    ])->assertUnprocessable()->assertJsonValidationErrors(['id_token']);

    expect(PersonalAccessToken::query()->count())->toBe(0);
});

it('verifies signed Google ID token issuer, audience and expiry through Socialite', function (string $case): void {
    $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($private, $pem);
    $rsa = openssl_pkey_get_details($private)['rsa'];
    $base64url = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $key = ['kty' => 'RSA', 'alg' => 'RS256', 'kid' => 'test-key', 'n' => $base64url($rsa['n']), 'e' => $base64url($rsa['e'])];
    $claims = [
        'iss' => $case === 'issuer' ? 'https://invalid.example' : 'https://accounts.google.com',
        'aud' => $case === 'audience' ? 'different-client' : 'google-client-id',
        'sub' => 'signed-test-subject',
        'email' => 'signed@gmail.com',
        'email_verified' => true,
        'name' => 'Signed Test User',
        'iat' => time() - 3600,
        'exp' => $case === 'expired' ? time() - 300 : time() + 300,
    ];
    $jwt = Firebase\JWT\JWT::encode($claims, $pem, 'RS256', 'test-key');
    $client = new GuzzleHttp\Client(['handler' => GuzzleHttp\HandlerStack::create(new GuzzleHttp\Handler\MockHandler([
        new GuzzleHttp\Psr7\Response(200, [], json_encode(['keys' => [$key]], JSON_THROW_ON_ERROR)),
    ]))]);
    $provider = new Laravel\Socialite\Two\GoogleProvider(request(), 'google-client-id', 'test-secret', 'https://ilmu360.test/oauth/google/callback');
    $provider->setHttpClient($client);
    Socialite::shouldReceive('driver')->once()->with('google')->andReturn($provider);

    $response = $this->postJson(route('api.auth.social.google'), ['id_token' => $jwt, 'device_name' => 'Phone']);

    if ($case === 'valid') {
        $response->assertOk()->assertJsonPath('data.user.email', 'signed@gmail.com');
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors(['id_token']);
        expect(User::query()->where('email', 'signed@gmail.com')->exists())->toBeFalse()
            ->and(PersonalAccessToken::query()->count())->toBe(0);
    }
})->with(['valid', 'issuer', 'audience', 'expired']);
