<?php

use App\Features\Identity\Notifications\ResetPasswordNotification;
use App\Models\User;
use App\Platform\Auth\LockedPasswordBroker;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

it('resolves the locked password broker for every reset surface', function (): void {
    expect(Password::broker())->toBeInstanceOf(LockedPasswordBroker::class)
        ->and(Password::broker())->toBeInstanceOf(PasswordBroker::class);
});

it('sends a reset link and completes the reset under the account lock', function (): void {
    Notification::fake();
    $user = User::factory()->create(['password' => 'old-password']);
    $plainToken = Password::broker()->createToken($user);

    $status = Password::broker()->reset([
        'email' => $user->email,
        'password' => 'new-password',
        'password_confirmation' => 'new-password',
        'token' => $plainToken,
    ], static function ($resetUser, string $password): void {
        $resetUser->forceFill(['password' => $password])->save();
    });

    expect($status)->toBe(Password::PASSWORD_RESET)
        ->and(Hash::check('new-password', (string) $user->fresh()->getAuthPassword()))->toBeTrue()
        ->and(DB::table('password_reset_tokens')->where('email', $user->email)->exists())->toBeFalse();
});

it('rejects a pre-deletion reset token after the account is restored', function (): void {
    $user = User::factory()->create(['password' => 'old-password']);
    $accountId = (string) $user->getKey();
    $plainToken = Password::broker()->createToken($user);

    $user->delete();
    $restored = User::restoreDeletedUser($accountId);

    $callbackInvoked = false;
    $status = Password::broker()->reset([
        'email' => $restored->email,
        'password' => 'attacker-password',
        'password_confirmation' => 'attacker-password',
        'token' => $plainToken,
    ], static function ($resetUser, string $password) use (&$callbackInvoked): void {
        $callbackInvoked = true;
        $resetUser->forceFill(['password' => $password])->save();
    });

    expect($status)->toBe(Password::INVALID_TOKEN)
        ->and($callbackInvoked)->toBeFalse()
        ->and(DB::table('users')->where('id', $accountId)->value('password'))->toBeNull();
});

it('does not let a reset token inserted during deletion survive restore', function (): void {
    $user = User::factory()->create(['password' => 'old-password']);
    $accountId = (string) $user->getKey();
    $plainToken = null;

    User::deleting(static function (User $deleting) use (&$plainToken): void {
        $plainToken = Password::broker()->createToken($deleting);
    });

    $user->delete();

    expect(DB::table('password_reset_tokens')->where('email', $user->email)->exists())->toBeTrue();

    $restored = User::restoreDeletedUser($accountId);

    $status = Password::broker()->reset([
        'email' => $restored->email,
        'password' => 'attacker-password',
        'password_confirmation' => 'attacker-password',
        'token' => (string) $plainToken,
    ], static function ($resetUser, string $password): void {
        $resetUser->forceFill(['password' => $password])->save();
    });

    expect($status)->toBe(Password::INVALID_TOKEN)
        ->and(DB::table('password_reset_tokens')->where('email', $restored->email)->exists())->toBeFalse()
        ->and(DB::table('users')->where('id', $accountId)->value('password'))->toBeNull();
});

it('sends the reset notification through the locked broker initiation', function (): void {
    Notification::fake();
    $user = User::factory()->create();

    $status = Password::broker()->sendResetLink(['email' => $user->email]);

    expect($status)->toBe(Password::RESET_LINK_SENT)
        ->and(DB::table('password_reset_tokens')->where('email', $user->email)->exists())->toBeTrue();
    Notification::assertSentTo($user, ResetPasswordNotification::class);
});
