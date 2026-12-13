<?php

use AIArmada\Contacting\Enums\ContactMethodType;
use AIArmada\Contacting\Enums\ContactPurpose;
use App\Features\Events\Models\EventSubmission;
use App\Features\Identity\Api\SocialAccounts;
use App\Features\Identity\Models\SocialAccount;
use App\Features\Identity\Persistence\OAuthTransactionStore;
use App\Models\User;
use App\Shared\Signals\SignalRecorder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Symfony\Component\HttpFoundation\Cookie as SymfonyCookie;

beforeEach(function () {
    config()->set('app.url', 'https://ilmu360.test');
    config()->set('services.google.client_id', 'google-client-id');
    config()->set('services.google.client_secret', 'google-client-secret');
    config()->set('services.google.redirect', 'https://ilmu360.test/oauth/google/callback');
});

it('redirects to google with the account chooser prompt when the provider is configured', function () {
    $response = $this->get(route('socialite.redirect', ['provider' => 'google']));

    $response->assertRedirect();

    $location = (string) $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)
        ->toContain('https://accounts.google.com/o/oauth2/auth')
        ->and($query)->toMatchArray([
            'client_id' => 'google-client-id',
            'redirect_uri' => 'https://ilmu360.test/oauth/google/callback',
            'prompt' => 'select_account',
        ])
        ->and($query['state'] ?? null)->toBeString()
        ->toHaveLength(64);
    $response->assertCookie(OAuthTransactionStore::VERIFIER_COOKIE);
});

it('does not expose google sign-in when the provider is not configured', function () {
    config()->set('services.google.client_id', '');
    config()->set('services.google.client_secret', '');
    config()->set('services.google.redirect', '');

    $this->get(route('login'))
        ->assertOk()
        ->assertDontSee('Sign in with Google');

    $this->get(route('register'))
        ->assertOk()
        ->assertDontSee('Sign up with Google');
});

it('redirects back to login when the provider is not configured', function () {
    config()->set('services.google.client_id', '');
    config()->set('services.google.client_secret', '');
    config()->set('services.google.redirect', '');

    $response = $this->get(route('socialite.redirect', ['provider' => 'google']));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('toast.type', 'error');
    $response->assertSessionHas('toast.message', __('Google sign-in is not configured right now. Please try again later.'));
});

it('redirects to the intended page after password login', function () {
    $user = User::factory()->create([
        'password' => Hash::make('Password123!'),
    ]);

    $target = route('events.index', absolute: false);

    $this->get(route('login', ['redirect' => $target]))->assertOk();

    $response = $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'Password123!',
    ]);

    $response->assertRedirect($target);
    $this->assertAuthenticatedAs($user);
});

it('redirects to the intended page after registration', function () {
    $target = route('events.index', absolute: false);

    $this->get(route('register', ['redirect' => $target]))->assertOk();

    $response = $this->post(route('register.store'), [
        'name' => 'New Member',
        'email' => 'new-member@example.com',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ]);

    $response->assertRedirect($target);
    $this->assertAuthenticated();
});

it('redirects to the intended page after google sign-in', function () {
    $target = route('persons.index', absolute: false);

    $state = googleOAuthState(['redirect' => $target]);

    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'google-intended-123',
        'name' => 'Jane Intended',
        'email' => 'intended@example.com',
        'avatar' => 'https://example.com/intended.jpg',
        'email_verified' => true,
        'hd' => 'example.com',
    ]));

    $response = $this->get(route('socialite.callback', ['provider' => 'google', 'state' => $state]));

    $response->assertRedirect($target);
});

it('creates a user and social account on callback', function () {
    $state = googleOAuthState();

    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'google-123',
        'name' => 'Jane Doe',
        'email' => 'jane@example.com',
        'avatar' => 'https://example.com/avatar.jpg',
        'email_verified' => true,
        'hd' => 'example.com',
    ]));

    $response = $this->get(route('socialite.callback', ['provider' => 'google', 'state' => $state]));

    $response->assertRedirect(route('home'));

    $this->assertDatabaseHas('users', [
        'email' => 'jane@example.com',
        'name' => 'Jane Doe',
    ]);

    $user = User::query()->where('email', 'jane@example.com')->first();

    expect($user)->not->toBeNull()
        ->and($user?->email_verified_at)->not->toBeNull();

    $this->assertDatabaseHas('socialite', [
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => 'google-123',
        'avatar_url' => 'https://example.com/avatar.jpg',
    ]);
});

it('links a social account to an existing user', function () {
    $user = User::factory()->create([
        'email' => 'existing@example.com',
        'name' => 'Existing User',
        'email_verified_at' => null,
    ]);

    $state = googleOAuthState();

    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'google-456',
        'name' => 'Existing User',
        'email' => 'existing@example.com',
        'avatar' => 'https://example.com/existing.jpg',
        'email_verified' => true,
        'hd' => 'example.com',
    ]));

    $response = $this->get(route('socialite.callback', ['provider' => 'google', 'state' => $state]));

    $response->assertRedirect(route('home'));

    expect(User::query()->where('email', 'existing@example.com')->count())
        ->toBe(1);

    $this->assertDatabaseHas('socialite', [
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => 'google-456',
        'avatar_url' => 'https://example.com/existing.jpg',
    ]);

    expect(SocialAccount::query()->where('user_id', $user->id)->count())
        ->toBe(1)
        ->and($user->fresh()?->email_verified_at)->not->toBeNull();
});

it('verifies an existing user when signing in through an existing google social account', function () {
    $user = User::factory()->unverified()->create([
        'email' => 'linked@example.com',
        'name' => 'Linked User',
    ]);

    SocialAccount::factory()->create([
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => 'google-789',
        'avatar_url' => 'https://example.com/old-avatar.jpg',
    ]);

    $state = googleOAuthState();

    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'google-789',
        'name' => 'Linked User',
        'email' => 'linked@example.com',
        'avatar' => 'https://example.com/new-avatar.jpg',
        'email_verified' => true,
        'hd' => 'example.com',
    ]));

    $response = $this->get(route('socialite.callback', ['provider' => 'google', 'state' => $state]));

    $response->assertRedirect(route('home'));

    expect($user->fresh()?->email_verified_at)->not->toBeNull();

    $this->assertDatabaseHas('socialite', [
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => 'google-789',
        'avatar_url' => 'https://example.com/new-avatar.jpg',
    ]);
});

it('loads the livewire runtime on the login page so toasts and alpine widgets render', function () {
    // The auth layout once shipped only @livewireScriptConfig (config JSON,
    // no runtime), which left every Alpine-driven widget on /login dead —
    // including the error toasts OAuth failures flash.
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('livewire.js', false);
});

it('loads the livewire runtime on the register page so toasts and alpine widgets render', function () {
    $this->get(route('register'))
        ->assertOk()
        ->assertSee('livewire.js', false);
});

it('sets the verifier cookie without a domain attribute so browsers accept the __Host- prefix', function () {
    // Cookie::make() applies the CookieJar default when the domain is null
    // (config session.domain in production), and any Domain attribute makes
    // browsers reject __Host- cookies outright — breaking every OAuth
    // completion with verifier_mismatch. Pin the production-like default
    // explicitly: the jar singleton resolves at boot, so a config override
    // here would bypass that behavior and this would pass vacuously.
    $session = config('session');
    app('cookie')->setDefaultPathAndDomain($session['path'], '.ilmu360.test', $session['secure'], $session['same_site'] ?? null);

    $response = $this->get(route('socialite.redirect', ['provider' => 'google']));

    $verifier = collect($response->headers->getCookies())
        ->first(fn (SymfonyCookie $cookie) => $cookie->getName() === OAuthTransactionStore::VERIFIER_COOKIE);

    expect($verifier)->not->toBeNull()
        ->and($verifier->getDomain())->toBeNull()
        ->and($verifier->isSecure())->toBeTrue()
        ->and($verifier->getPath())->toBe('/');

    $raw = collect($response->headers->all('set-cookie'))
        ->first(fn (string $header) => str_starts_with($header, OAuthTransactionStore::VERIFIER_COOKIE.'='));

    expect($raw)->not->toBeNull()
        ->and(strtolower((string) strstr((string) $raw, ';')))->not->toContain('domain=');
});

it('does not verify a local email that differs from the verified email of the linked provider', function () {
    $user = User::factory()->unverified()->create(['email' => 'unverified-local@example.com']);

    SocialAccount::factory()->create([
        'user_id' => $user->id,
        'provider' => 'google',
        'provider_id' => 'google-different-email',
    ]);

    $state = googleOAuthState();

    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'google-different-email',
        'name' => 'Linked User',
        'email' => 'verified-provider@example.com',
        'email_verified' => true,
        'hd' => 'example.com',
    ]));

    $this->get(route('socialite.callback', ['provider' => 'google', 'state' => $state]))
        ->assertRedirect(route('home'));

    $this->assertAuthenticatedAs($user);

    expect($user->refresh()->email)->toBe('unverified-local@example.com')
        ->and($user->email_verified_at)->toBeNull();
});

it('does not replace an existing provider identity when linking another identity', function (): void {
    $user = User::factory()->create();
    $accounts = app(SocialAccounts::class);
    $accountId = (string) $user->getKey();

    $linked = $accounts->link($accountId, 'google', 'original-provider-id', null);

    expect(fn () => $accounts->link($accountId, 'google', 'different-provider-id', null))
        ->toThrow(ValidationException::class)
        ->and($accounts->findByProvider('google', 'original-provider-id')?->id)->toBe($linked->id)
        ->and($accounts->findByProvider('google', 'different-provider-id'))->toBeNull();

    $updated = $accounts->link($accountId, 'google', 'original-provider-id', 'https://example.test/avatar.png');
    expect($updated->id)->toBe($linked->id)
        ->and($updated->avatarUrl)->toBe('https://example.test/avatar.png');
});

it('requires the confirmed second factor before completing Google browser sign-in', function (): void {
    $user = User::factory()->create(['email' => 'two-factor@example.com']);
    $user->forceFill([
        'two_factor_secret' => encrypt('test-secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['test-recovery-code'], JSON_THROW_ON_ERROR)),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $submission = EventSubmission::factory()->create([
        'submitter_type' => null,
        'submitter_id' => null,
    ]);
    $submission->contactMethods()->create([
        'type' => ContactMethodType::Email->value,
        'purpose' => ContactPurpose::General->value,
        'value' => $user->email,
        'is_public' => false,
        'sort_order' => 1,
    ]);
    $signals = $this->spy(SignalRecorder::class);
    $target = route('persons.index', absolute: false);
    $state = googleOAuthState(['redirect' => $target]);

    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'google-two-factor',
        'email' => $user->email,
        'email_verified' => true,
        'hd' => 'example.com',
    ]));

    $this->get(route('socialite.callback', ['provider' => 'google', 'state' => $state]))
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHas('login.id', $user->getKey());
    $this->assertGuest();
    $signals->shouldNotHaveReceived('record', fn (string $eventName): bool => $eventName === 'auth.login');
    expect($submission->fresh()->submitter_id)->toBeNull();

    $this->post('/two-factor-challenge', ['recovery_code' => 'test-recovery-code'])
        ->assertRedirect($target);
    $this->assertAuthenticatedAs($user);
    $signals->shouldHaveReceived('record', fn (string $eventName): bool => $eventName === 'auth.login')->once();
    expect((string) $submission->fresh()->submitter_id)->toBe((string) $user->getKey())
        ->and(session()->has('login.socialite'))->toBeFalse();
});

it('clears abandoned Google two factor context before a password challenge', function (): void {
    $user = User::factory()->create();
    $user->forceFill([
        'two_factor_secret' => encrypt('test-secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['password-recovery-code'], JSON_THROW_ON_ERROR)),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->withSession(['login.socialite' => ['account_id' => (string) $user->getKey(), 'provider' => 'google', 'created_account' => false]])
        ->post(route('login'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionMissing('login.socialite');
    $this->assertGuest();
});

it('rejects a provider identity already linked to another account', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();
    $accounts = app(SocialAccounts::class);
    $accounts->link((string) $first->getKey(), 'google', 'exclusive-provider-identity', null);

    expect(fn () => $accounts->link((string) $second->getKey(), 'google', 'exclusive-provider-identity', null))
        ->toThrow(\Illuminate\Validation\ValidationException::class)
        ->and(SocialAccount::query()->where('provider_id', 'exclusive-provider-identity')->sole()->user_id)->toBe($first->getKey());
});
