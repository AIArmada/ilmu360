<?php

use App\Models\User;
use App\Shared\Auth\IntendedRedirect;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Http\Request;
use Laravel\Fortify\Actions\EnsureLoginIsNotThrottled;
use Laravel\Fortify\Fortify;

it('does not allow verification timestamps through mass assignment', function () {
    $user = new User;

    expect(fn () => $user->fill([
        'email_verified_at' => now(),
        'phone_verified_at' => now(),
    ]))->toThrow(MassAssignmentException::class);
});

it('uses the configured Fortify login route limiter without duplicating its pipeline throttle', function () {
    $callback = Fortify::$authenticateThroughCallback;

    expect($callback)->toBeCallable();

    if (! is_callable($callback)) {
        return;
    }

    $pipeline = $callback(Request::create('/login'));

    expect($pipeline)->not->toContain(EnsureLoginIsNotThrottled::class);
});

it('supports Fortify two-factor authentication and hides its secrets', function () {
    $user = User::factory()->withTwoFactor()->create();

    expect($user->hasEnabledTwoFactorAuthentication())->toBeTrue()
        ->and($user->getHidden())
        ->toContain('two_factor_secret')
        ->toContain('two_factor_recovery_codes');
});

it('uses prefixed Sanctum tokens without imposing a global expiry', function () {
    expect(config('sanctum.expiration'))->toBeNull()
        ->and(config('sanctum.token_prefix'))->toBe('ilmu360_');
});

it('rejects unsafe intended redirect paths even when the absolute host matches', function (): void {
    $request = Request::create('https://ilmu360.test/login');

    foreach ([
        '//example.org',
        '/\\example.org',
        '/%2fexample.org',
        '/%5cexample.org',
        "/\texample.org",
        'https://ilmu360.test//example.org',
        'https://ilmu360.test/%2fexample.org',
        'https://example.org/account',
        'ftp://ilmu360.test/account',
    ] as $target) {
        expect(IntendedRedirect::sanitize($target, $request))->toBeNull();
    }

    expect(IntendedRedirect::sanitize('/account?tab=profile', $request))->toBe('/account?tab=profile')
        ->and(IntendedRedirect::sanitize('https://ilmu360.test/account?tab=profile', $request))->toBe('/account?tab=profile')
        ->and(IntendedRedirect::sanitize('/search?q=a%2Fb', $request))->toBe('/search?q=a%2Fb');
});
