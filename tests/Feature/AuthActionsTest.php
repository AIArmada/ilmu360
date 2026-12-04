<?php

use App\Features\Identity\Actions\AuthenticateApiUserAction;
use App\Features\Identity\Actions\ResolveSocialiteUserAction;
use App\Features\Identity\Models\SocialAccount;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Two\User as SocialiteUser;

it('resolves an existing social account by provider id', function () {
    $user = User::factory()->create();
    $provider = 'google';
    $providerId = 'google-123';

    SocialAccount::factory()->create([
        'user_id' => $user->id,
        'provider' => $provider,
        'provider_id' => $providerId,
    ]);

    $socialUser = SocialiteUser::fake([
        'id' => $providerId,
        'email' => $user->email,
        'avatar' => 'https://example.com/avatar.jpg',
        'email_verified' => true,
        'hd' => 'example.com',
    ]);

    $result = app(ResolveSocialiteUserAction::class)->handle($provider, $socialUser);

    expect($result['profile']->id)->toBe((string) $user->getKey())
        ->and($result['created_account'])->toBeFalse();
});

it('creates a new user when no social account or user exists', function () {
    $socialUser = SocialiteUser::fake([
        'id' => 'google-456',
        'name' => 'Ali New User',
        'nickname' => null,
        'email' => 'ali@example.com',
        'avatar' => null,
        'email_verified' => true,
        'hd' => 'example.com',
    ]);

    $result = app(ResolveSocialiteUserAction::class)->handle('google', $socialUser);

    expect($result['profile']->email)->toBe('ali@example.com')
        ->and($result['profile']->emailVerified)->toBeTrue()
        ->and($result['created_account'])->toBeTrue()
        ->and(SocialAccount::query()
            ->where('provider', 'google')
            ->where('provider_id', 'google-456')->exists())->toBeTrue();
});

it('links existing user by email when social account is new', function () {
    $user = User::factory()->create(['email' => 'existing@example.com']);

    $socialUser = SocialiteUser::fake([
        'id' => 'google-789',
        'name' => 'Existing User',
        'nickname' => null,
        'email' => 'existing@example.com',
        'avatar' => null,
        'email_verified' => true,
        'hd' => 'example.com',
    ]);

    $result = app(ResolveSocialiteUserAction::class)->handle('google', $socialUser);

    expect($result['profile']->id)->toBe((string) $user->getKey())
        ->and($result['created_account'])->toBeFalse()
        ->and(SocialAccount::query()
            ->where('user_id', $user->id)
            ->where('provider', 'google')->exists())->toBeTrue();
});

it('rejects an existing email without authoritative Google proof', function (bool $verified): void {
    $victim = User::factory()->unverified()->create(['email' => 'existing@example.com']);
    $socialUser = SocialiteUser::fake([
        'id' => 'google-unverified',
        'name' => 'Unverified Provider User',
        'email' => 'existing@example.com',
        'email_verified' => $verified,
    ]);
    $count = User::query()->count();

    expect(fn () => app(ResolveSocialiteUserAction::class)->handle('google', $socialUser))
        ->toThrow(ValidationException::class)
        ->and(User::query()->count())->toBe($count)
        ->and($victim->fresh()?->hasVerifiedEmail())->toBeFalse()
        ->and(SocialAccount::query()->where('provider_id', 'google-unverified')->exists())->toBeFalse();
})->with([true, false]);

it('accepts authoritative verified Gmail without a hosted domain', function (): void {
    $user = User::factory()->unverified()->create(['email' => 'authoritative@gmail.com']);
    $socialUser = SocialiteUser::fake([
        'id' => 'gmail-authoritative',
        'email' => $user->email,
        'email_verified' => true,
    ]);

    $result = app(ResolveSocialiteUserAction::class)->handle('google', $socialUser);

    expect($result['profile']->id)->toBe((string) $user->getKey())
        ->and($user->fresh()?->hasVerifiedEmail())->toBeTrue();
});

it('creates an unverified account without an asserted external address and retains exact subject login', function (): void {
    $socialUser = SocialiteUser::fake([
        'id' => 'external-subject',
        'name' => 'External Account',
        'email' => 'external@example.com',
        'email_verified' => true,
    ]);

    $created = app(ResolveSocialiteUserAction::class)->handle('google', $socialUser);
    $again = app(ResolveSocialiteUserAction::class)->handle('google', $socialUser);

    expect($created['created_account'])->toBeTrue()
        ->and($created['profile']->email)->toBeNull()
        ->and($created['profile']->emailVerified)->toBeFalse()
        ->and($again['created_account'])->toBeFalse()
        ->and($again['profile']->id)->toBe($created['profile']->id);
});

it('accepts the Google provider verified_email claim', function () {
    $user = User::factory()->unverified()->create([
        'email' => 'verified-claim@example.com',
    ]);

    $socialUser = SocialiteUser::fake([
        'id' => 'google-verified-claim',
        'name' => 'Verified Claim User',
        'email' => 'verified-claim@example.com',
        'verified_email' => true,
        'hd' => 'example.com',
    ]);

    $result = app(ResolveSocialiteUserAction::class)->handle('google', $socialUser);

    expect($result['profile']->id)->toBe((string) $user->getKey())
        ->and($user->fresh()?->hasVerifiedEmail())->toBeTrue();
});

it('authenticates a user by email', function () {
    $user = User::factory()->create([
        'email' => 'test@example.com',
        'password' => bcrypt('password123'),
    ]);

    $result = app(AuthenticateApiUserAction::class)->handle(
        'test@example.com',
        'password123',
        'test-device',
        Request::create('/'),
    );

    expect($result->accountId)->toBe((string) $user->getKey())
        ->and($result->accessToken)->toBeString();
});

it('authenticates a user by phone', function () {
    $user = User::factory()->create([
        'email' => 'test@example.com',
        'phone' => '+60123456789',
        'password' => bcrypt('password123'),
    ]);

    $result = app(AuthenticateApiUserAction::class)->handle(
        '+60123456789',
        'password123',
        'test-device',
        Request::create('/'),
    );

    expect($result->accountId)->toBe((string) $user->getKey())
        ->and($result->accessToken)->toBeString();
});

it('throws validation exception for invalid credentials', function () {
    $user = User::factory()->create([
        'email' => 'test@example.com',
        'password' => bcrypt('correct-password'),
    ]);

    app(AuthenticateApiUserAction::class)->handle(
        'test@example.com',
        'wrong-password',
        'test-device',
        Request::create('/'),
    );
})->throws(ValidationException::class);

it('rejects an empty login string', function () {
    app(AuthenticateApiUserAction::class)->handle(
        '',
        'password123',
        'test-device',
        Request::create('/'),
    );
})->throws(ValidationException::class);

it('rejects mismatched hosted-domain authority and normalizes a matching mailbox', function (): void {
    $user = User::factory()->unverified()->create(['email' => 'mixed@example.com']);
    $socialUser = SocialiteUser::fake([
        'id' => 'mixed-case-provider',
        'email' => ' Mixed@Example.COM ',
        'email_verified' => true,
        'hd' => 'unrelated.example',
    ]);

    expect(fn () => app(ResolveSocialiteUserAction::class)->handle('google', $socialUser))
        ->toThrow(ValidationException::class)
        ->and($user->fresh()?->hasVerifiedEmail())->toBeFalse()
        ->and(SocialAccount::query()->where('provider_id', 'mixed-case-provider')->exists())->toBeFalse();

    $socialUser = SocialiteUser::fake([
        'id' => 'mixed-case-provider',
        'email' => ' Mixed@Example.COM ',
        'email_verified' => true,
        'hd' => ' EXAMPLE.COM ',
    ]);
    $result = app(ResolveSocialiteUserAction::class)->handle('google', $socialUser);

    expect($result['profile']->id)->toBe((string) $user->getKey())
        ->and($result['created_account'])->toBeFalse()
        ->and($user->fresh()?->hasVerifiedEmail())->toBeTrue();
});

it('does not link an ambiguous case-normalized email to an arbitrary account', function (): void {
    User::factory()->create(['email' => 'ambiguous@example.com']);
    User::factory()->create(['email' => 'Ambiguous@example.com']);

    $socialUser = SocialiteUser::fake([
        'id' => 'ambiguous-provider',
        'email' => 'AMBIGUOUS@example.com',
        'email_verified' => true,
        'hd' => 'example.com',
    ]);

    expect(fn () => app(ResolveSocialiteUserAction::class)->handle('google', $socialUser))
        ->toThrow(ValidationException::class)
        ->and(SocialAccount::query()->where('provider_id', 'ambiguous-provider')->exists())->toBeFalse();
});
