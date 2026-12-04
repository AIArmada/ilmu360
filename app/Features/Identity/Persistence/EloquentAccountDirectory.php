<?php

declare(strict_types=1);

namespace App\Features\Identity\Persistence;

use AIArmada\Authz\Facades\Authz;
use App\Features\Identity\Api\AccountProfile;
use App\Features\Identity\Api\AccountRecord;
use App\Features\Identity\Support\GlobalRole;
use App\Models\User;
use App\Shared\Auth\AccountDirectory;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

final class EloquentAccountDirectory implements AccountDirectory
{
    public function resolveNotifiable(string $accountId): ?Authenticatable
    {
        return $this->findAccount($accountId);
    }

    public function maintainers(): array
    {
        return $this->withGlobalRoles([GlobalRole::SUPER_ADMIN, GlobalRole::ADMIN]);
    }

    public function admins(): array
    {
        return $this->withGlobalRoles([GlobalRole::SUPER_ADMIN, GlobalRole::ADMIN, GlobalRole::MODERATOR]);
    }

    public function exists(string $accountId): bool
    {
        return Str::isUuid($accountId) && User::query()->whereKey($accountId)->exists();
    }

    public function profile(string $accountId): ?AccountProfile
    {
        $user = $this->findAccount($accountId);

        if (! $user instanceof User) {
            return null;
        }

        return $this->profileFor($user);
    }

    private function profileFor(User $user): AccountProfile
    {
        $createdAt = $user->getAttribute('created_at');
        $dateOfBirth = $user->getAttribute('date_of_birth');
        $emailVerifiedAt = $user->getAttribute('email_verified_at');
        $phoneVerifiedAt = $user->getAttribute('phone_verified_at');

        return new AccountProfile(
            id: (string) $user->getKey(),
            name: (string) $user->getAttribute('name'),
            email: $this->nullableString($user->getAttribute('email')),
            phone: $this->nullableString($user->getAttribute('phone')),
            emailVerified: $emailVerifiedAt !== null,
            phoneVerified: $phoneVerifiedAt !== null,
            locale: $user->preferredLocale(),
            timezone: $user->preferredTimezone(),
            createdAt: $createdAt instanceof DateTimeInterface
                ? CarbonImmutable::instance($createdAt)
                : CarbonImmutable::now(),
            gender: $this->nullableString($user->getAttribute('gender')),
            dateOfBirth: $dateOfBirth instanceof DateTimeInterface
                ? $dateOfBirth->format('Y-m-d')
                : null,
            emailVerifiedAt: $emailVerifiedAt instanceof DateTimeInterface
                ? CarbonImmutable::instance($emailVerifiedAt)
                : null,
            phoneVerifiedAt: $phoneVerifiedAt instanceof DateTimeInterface
                ? CarbonImmutable::instance($phoneVerifiedAt)
                : null,
            rawTimezone: $this->nullableString($user->getAttribute('timezone')),
        );
    }

    public function record(string $accountId): ?AccountRecord
    {
        $user = $this->findAccount($accountId);

        if (! $user instanceof User) {
            return null;
        }

        /** @var array<string, mixed> $attributes */
        $attributes = $user->withoutRelations()->toArray();

        return new AccountRecord(
            profile: $this->profileFor($user),
            attributes: $attributes,
            roles: $this->rolesFor($user),
        );
    }

    /**
     * @return list<string>
     */
    public function roles(string $accountId): array
    {
        $user = $this->findAccount($accountId);

        if (! $user instanceof User) {
            return [];
        }

        return $this->rolesFor($user);
    }

    /** @return list<string> */
    private function rolesFor(User $user): array
    {
        return Authz::withScope(
            null,
            fn (): array => $user->getRoleNames()->sort()->values()->all(),
            $user,
        );
    }

    public function accountType(string $accountId): ?string
    {
        return $this->exists($accountId) ? (new User)->getMorphClass() : null;
    }

    public function lockForUpdate(string $accountId): void
    {
        if (! Str::isUuid($accountId)) {
            throw (new ModelNotFoundException)->setModel(User::class, [$accountId]);
        }

        User::query()->whereKey($accountId)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  list<string>  $roles
     * @return list<Authenticatable>
     */
    private function withGlobalRoles(array $roles): array
    {
        /** @var list<User> $accounts */
        $accounts = array_values(
            User::query()
                ->whereHas('globalRoles', static function (Builder $query) use ($roles): void {
                    $query->whereIn('name', $roles);
                })
                ->get()
                ->all(),
        );

        return $accounts;
    }

    private function findAccount(string $accountId): ?User
    {
        return Str::isUuid($accountId) ? User::query()->whereKey($accountId)->first() : null;
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
