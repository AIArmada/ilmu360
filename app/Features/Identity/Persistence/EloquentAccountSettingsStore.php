<?php

declare(strict_types=1);

namespace App\Features\Identity\Persistence;

use App\Features\Identity\Api\AccountProfile;
use App\Features\Identity\Api\AccountProfileUpdate;
use App\Features\Identity\Api\AccountSettingsStore;
use App\Features\Identity\Api\AccountToken;
use App\Models\User;
use App\Platform\Telemetry\UpdateMobileTelemetryConsentAction;
use App\Shared\Auth\AccountDirectory;
use App\Shared\Contracts\AccountTimezoneUpdater;
use App\Shared\Contracts\AccountTokenRevoker;
use DateTimeImmutable;
use DateTimeInterface;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;

final readonly class EloquentAccountSettingsStore implements AccountSettingsStore, AccountTimezoneUpdater, AccountTokenRevoker
{
    public function __construct(
        private AccountDirectory $accounts,
        private UpdateMobileTelemetryConsentAction $mobileConsent,
    ) {}

    public function updateProfile(string $accountId, AccountProfileUpdate $update): void
    {
        (new User)->getConnection()->transaction(function () use ($accountId, $update): void {
            $user = User::query()->lockForUpdate()->findOrFail($accountId);
            $emailChanged = $update->email !== $this->nullableString($user->getAttribute('email'));
            $phoneChanged = $update->phone !== $this->nullableString($user->getAttribute('phone'));

            $attributes = [
                'name' => $update->name,
                'email' => $update->email,
                'phone' => $update->phone,
                'timezone' => $update->timezone,
                'email_verified_at' => $emailChanged ? null : $user->getAttribute('email_verified_at'),
                'phone_verified_at' => $phoneChanged ? null : $user->getAttribute('phone_verified_at'),
            ];

            if ($update->genderProvided) {
                $attributes['gender'] = $update->gender;
            }

            if ($update->dateOfBirthProvided) {
                $attributes['date_of_birth'] = $update->dateOfBirth;
            }

            if ($update->password !== null) {
                $attributes['password'] = $update->password;
            }

            if (! $user->forceFill($attributes)->save()) {
                throw new RuntimeException('Account save was vetoed.');
            }
        });
    }

    public function updateTimezone(string $accountId, string $timezone): void
    {
        if (! $this->user($accountId)->forceFill(['timezone' => $timezone])->save()) {
            throw new RuntimeException('Account save was vetoed.');
        }
    }

    public function updateAdministrative(string $accountId, array $attributes): void
    {
        if (! $this->user($accountId)->forceFill($attributes)->save()) {
            throw new RuntimeException('Account save was vetoed.');
        }
    }

    public function createAdministrative(array $attributes): string
    {
        $user = new User;
        if (! $user->forceFill($attributes)->save()) {
            throw new RuntimeException('Account save was vetoed.');
        }

        return (string) $user->getKey();
    }

    public function delete(string $accountId): void
    {
        $user = $this->user($accountId);

        $user->getConnection()->transaction(function () use ($user): void {
            $deleted = $user->delete();
            if ($deleted === false || ($deleted === null && User::query()->whereKey($user->getKey())->exists())) {
                throw new RuntimeException('Account deletion was vetoed.');
            }
        });
    }

    public function restore(string $deletedKey): AccountProfile
    {
        $user = User::restoreDeletedUser($deletedKey);

        return $this->accounts->profile((string) $user->getKey())
            ?? throw new RuntimeException('The restored account could not be loaded.');
    }

    public function tokens(string $accountId): array
    {
        return array_values($this->user($accountId)
            ->tokens()
            ->latest('created_at')
            ->get(['id', 'name', 'created_at', 'last_used_at'])
            ->map(fn (PersonalAccessToken $token): AccountToken => new AccountToken(
                id: $token->getKey(),
                name: (string) $token->name,
                createdAt: $this->immutable($token->created_at),
                lastUsedAt: $this->immutable($token->last_used_at),
            ))
            ->all());
    }

    public function createToken(string $accountId, string $name): string
    {
        return (new User)->getConnection()->transaction(function () use ($accountId, $name): string {
            $user = User::query()->lockForUpdate()->findOrFail($accountId);
            $token = $user->createToken($name);

            if (! $token->accessToken->exists) {
                throw new RuntimeException('Account token creation was vetoed.');
            }

            return $token->plainTextToken;
        });
    }

    public function revokeToken(string $accountId, int|string $tokenId): bool
    {
        return (new User)->getConnection()->transaction(function () use ($accountId, $tokenId): bool {
            $user = User::query()->lockForUpdate()->findOrFail($accountId);
            $token = $user->tokens()->whereKey($tokenId)->lockForUpdate()->first();

            if ($token === null) {
                return false;
            }

            $this->mobileConsent->withdrawForRevokedToken((string) $token->token);

            if (! $token->delete()) {
                throw new RuntimeException('Account token revocation was vetoed.');
            }

            return true;
        });
    }

    public function revokeAllTokens(string $accountId): void
    {
        (new User)->getConnection()->transaction(function () use ($accountId): void {
            $user = User::query()->lockForUpdate()->findOrFail($accountId);

            foreach ($user->tokens()->orderBy('id')->lockForUpdate()->get() as $token) {
                $this->mobileConsent->withdrawForRevokedToken((string) $token->token);

                if (! $token->delete()) {
                    throw new RuntimeException('Account token revocation was vetoed.');
                }
            }
        });
    }

    private function user(string $accountId): User
    {
        return User::query()->findOrFail($accountId);
    }

    private function immutable(mixed $value): ?DateTimeImmutable
    {
        if (! $value instanceof DateTimeInterface) {
            return null;
        }

        return DateTimeImmutable::createFromInterface($value);
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
