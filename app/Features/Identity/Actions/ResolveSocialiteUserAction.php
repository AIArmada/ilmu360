<?php

declare(strict_types=1);

namespace App\Features\Identity\Actions;

use App\Features\Identity\Api\AccountAccess;
use App\Features\Identity\Api\AccountProfile;
use App\Features\Identity\Api\SocialAccounts;
use App\Features\Identity\Api\SocialAccountSnapshot;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class ResolveSocialiteUserAction
{
    use AsAction;

    public function __construct(
        private SocialAccounts $socialAccounts,
        private AccountAccess $accounts,
        private AccountDirectory $directory,
    ) {}

    /**
     * @return array{profile: AccountProfile, created_account: bool}
     */
    public function handle(string $provider, SocialiteUser $socialUser): array
    {
        return DB::transaction(fn (): array => $this->resolve($provider, $socialUser));
    }

    /** @return array{profile: AccountProfile, created_account: bool} */
    private function resolve(string $provider, SocialiteUser $socialUser): array
    {
        $providerEmailIsVerified = $this->providerEmailIsAuthoritative($provider, $socialUser);
        $account = $this->socialAccounts->findByProvider($provider, (string) $socialUser->getId());

        if ($account instanceof SocialAccountSnapshot) {
            $this->socialAccounts->link(
                $account->accountId,
                $provider,
                (string) $socialUser->getId(),
                $socialUser->getAvatar(),
            );

            $profile = $this->directory->profile($account->accountId)
                ?? abort(404, 'The linked social account no longer exists.');
            $createdAccount = false;
        } else {
            $providerEmail = $this->normalizedEmail($socialUser->getEmail());
            $profile = $providerEmail !== null
                ? $this->accounts->findByEmail($providerEmail)
                : null;

            if ($profile instanceof AccountProfile && ! $providerEmailIsVerified) {
                throw ValidationException::withMessages(['provider' => __('This email cannot be linked automatically. Sign in to your existing account and verify your email first.')]);
            }

            if ($profile instanceof AccountProfile) {
                $this->directory->lockForUpdate($profile->id);
                $profile = $this->directory->profile($profile->id)
                    ?? abort(404, 'The account no longer exists.');

                if ($this->normalizedEmail($profile->email) !== $providerEmail) {
                    throw ValidationException::withMessages(['provider' => __('The account email has changed. Please try again.')]);
                }
            }

            $createdAccount = false;

            if (! $profile instanceof AccountProfile) {
                $profile = $this->accounts->create([
                    'name' => $socialUser->getName() ?? $socialUser->getNickname() ?? 'User',
                    'email' => $providerEmailIsVerified ? $providerEmail : null,
                ]);
                $createdAccount = true;
            }

            $this->socialAccounts->link(
                $profile->id,
                $provider,
                (string) $socialUser->getId(),
                $socialUser->getAvatar(),
            );
        }

        $providerEmail = $this->normalizedEmail($socialUser->getEmail());

        if ($providerEmailIsVerified && ! $profile->emailVerified && $providerEmail !== null && $this->normalizedEmail($profile->email) === $providerEmail) {
            $profile = DB::transaction(function () use ($profile, $providerEmail): AccountProfile {
                $this->directory->lockForUpdate($profile->id);
                $current = $this->directory->profile($profile->id)
                    ?? abort(404, 'The linked social account no longer exists.');

                if (! $current->emailVerified && $this->normalizedEmail($current->email) === $providerEmail) {
                    $this->accounts->markEmailVerified($current->id);

                    return $this->directory->profile($current->id) ?? $current;
                }

                return $current;
            });
        }

        return [
            'profile' => $profile,
            'created_account' => $createdAccount,
        ];
    }

    private function providerEmailIsAuthoritative(string $provider, SocialiteUser $socialUser): bool
    {
        if ($provider !== 'google' || ! $socialUser instanceof AbstractUser) {
            return false;
        }

        $rawUser = $socialUser->getRaw();

        $email = $this->normalizedEmail($socialUser->getEmail());
        $verified = ($rawUser['email_verified'] ?? null) === true
            || ($rawUser['verified_email'] ?? null) === true;
        $hostedDomain = $rawUser['hd'] ?? null;

        return $verified
            && $email !== null
            && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && (str_ends_with($email, '@gmail.com')
                || str_ends_with($email, '@googlemail.com')
                || (is_string($hostedDomain) && trim($hostedDomain) !== '' && str_ends_with($email, '@'.strtolower(trim($hostedDomain)))));
    }

    private function normalizedEmail(?string $email): ?string
    {
        return $email === null || trim($email) === '' ? null : strtolower(trim($email));
    }
}
