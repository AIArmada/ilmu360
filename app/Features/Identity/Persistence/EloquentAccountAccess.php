<?php

declare(strict_types=1);

namespace App\Features\Identity\Persistence;

use App\Features\Identity\Api\AccountAccess;
use App\Features\Identity\Api\AccountProfile;
use App\Features\Identity\Api\AccountSession;
use App\Features\Identity\Api\AccountSettingsStore;
use App\Models\User;
use App\Shared\Auth\AccountDirectory;
use App\Shared\Signals\SignalRecorder;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Features;
use RuntimeException;

final readonly class EloquentAccountAccess implements AccountAccess
{
    public function __construct(
        private AccountDirectory $accounts,
        private AccountSettingsStore $settings,
        private SignalRecorder $signals,
    ) {}

    public function create(array $attributes): AccountProfile
    {
        $user = new User($attributes);

        if (! $user->save()) {
            throw new RuntimeException('Account creation was vetoed.');
        }

        return $this->profileOrFail((string) $user->getKey());
    }

    public function findByEmail(string $email): ?AccountProfile
    {
        $matches = User::query()->whereRaw('lower(trim(email)) = ?', [strtolower(trim($email))])->limit(2)->get();

        if ($matches->count() > 1) {
            throw ValidationException::withMessages(['provider' => __('This email cannot be linked automatically. Sign in to your existing account and verify your email first.')]);
        }

        $user = $matches->first();

        return $user instanceof User
            ? $this->accounts->profile((string) $user->getKey())
            : null;
    }

    public function authenticate(string $login, string $password, string $deviceName): AccountSession
    {
        $user = $this->resolveUser($login);
        $verifiedHash = $user?->password;

        if (! $user instanceof User || ! is_string($verifiedHash) || ! Hash::check($password, $verifiedHash)) {
            throw ValidationException::withMessages([
                'login' => [__('auth.failed')],
            ]);
        }

        return $user->getConnection()->transaction(function () use ($user, $login, $verifiedHash, $deviceName): AccountSession {
            $locked = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();
            $loginAttribute = filter_var(trim($login), FILTER_VALIDATE_EMAIL) !== false ? 'email' : 'phone';

            if (! $locked instanceof User || ! is_string($locked->password) || ! hash_equals($verifiedHash, $locked->password)
                || $locked->getAttribute($loginAttribute) !== trim($login)) {
                throw ValidationException::withMessages([
                    'login' => [__('auth.failed')],
                ]);
            }

            return new AccountSession(
                accountId: (string) $locked->getKey(),
                accessToken: $this->issueToken((string) $locked->getKey(), $deviceName),
            );
        });
    }

    public function issueToken(string $accountId, string $deviceName): string
    {
        return (new User)->getConnection()->transaction(function () use ($accountId, $deviceName): string {
            $user = User::query()->lockForUpdate()->findOrFail($accountId);

            if (Features::enabled(Features::twoFactorAuthentication()) && $user->hasEnabledTwoFactorAuthentication()) {
                throw ValidationException::withMessages([
                    'two_factor_required' => [__('Two-factor authentication is required.')],
                ]);
            }

            return $this->settings->createToken($accountId, $deviceName);
        });
    }

    public function dispatchRegistered(string $accountId): void
    {
        event(new Registered($this->user($accountId)));
    }

    public function revokeCurrentToken(string $accountId, int|string|null $accessTokenId): void
    {
        if ($accessTokenId === null) {
            return;
        }

        $this->settings->revokeToken($accountId, $accessTokenId);
    }

    public function markEmailVerified(string $accountId): void
    {
        $user = $this->user($accountId);

        if (! $user->hasVerifiedEmail() && ! $user->markEmailAsVerified()) {
            throw new RuntimeException('Email verification was not persisted.');
        }
    }

    public function sendEmailVerification(string $accountId): void
    {
        $this->user($accountId)->sendEmailVerificationNotification();
    }

    public function persistResetPassword(string $accountId, string $password): void
    {
        $this->persistResetPasswordForUser($accountId, $password, rotateRememberToken: false);
    }

    public function resetPassword(string $accountId, string $password): void
    {
        $user = $this->persistResetPasswordForUser($accountId, $password, rotateRememberToken: true);

        event(new PasswordReset($user));
    }

    private function persistResetPasswordForUser(string $accountId, string $password, bool $rotateRememberToken): User
    {
        $user = (new User)->getConnection()->transaction(function () use ($accountId, $password, $rotateRememberToken): User {
            $user = User::query()->lockForUpdate()->findOrFail($accountId);
            $attributes = ['password' => $password];

            if ($rotateRememberToken) {
                $attributes['remember_token'] = Str::random(60);
            }

            if (! $user->forceFill($attributes)->save()) {
                throw new RuntimeException('Account password reset was vetoed.');
            }

            $this->settings->revokeAllTokens($accountId);

            return $user;
        });

        $this->recordPasswordReset($user);

        return $user;
    }

    private function recordPasswordReset(User $user): void
    {
        $this->signals->record(
            eventName: 'auth.password_reset.completed',
            eventCategory: 'auth',
            actorId: (string) $user->getKey(),
            request: request(),
        );
    }

    private function resolveUser(string $login): ?User
    {
        $normalizedLogin = trim($login);

        if ($normalizedLogin === '') {
            return null;
        }

        $query = User::query();

        if (filter_var($normalizedLogin, FILTER_VALIDATE_EMAIL) !== false) {
            return $query->where('email', $normalizedLogin)->first();
        }

        return $query->where('phone', $normalizedLogin)->first();
    }

    private function user(string $accountId): User
    {
        return User::query()->findOrFail($accountId);
    }

    private function profileOrFail(string $accountId): AccountProfile
    {
        return $this->accounts->profile($accountId)
            ?? throw new RuntimeException('The registered account could not be loaded.');
    }
}
