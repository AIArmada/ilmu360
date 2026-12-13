<?php

declare(strict_types=1);

namespace App\Features\Identity\Actions;

use App\Features\Identity\Api\SocialAccountSnapshot;
use App\Features\Identity\Models\SocialAccount;
use App\Shared\Auth\AccountDirectory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Link or refresh one provider identity for an account.
 */
final readonly class LinkSocialAccountAction
{
    public function __construct(private AccountDirectory $accounts) {}

    public function handle(string $accountId, string $provider, string $providerId, ?string $avatarUrl): SocialAccountSnapshot
    {
        try {
            $account = DB::transaction(function () use ($accountId, $provider, $providerId, $avatarUrl): SocialAccount {
                $this->accounts->lockForUpdate($accountId);

                if ($this->linkedToAnotherAccount($accountId, $provider, $providerId)) {
                    throw ValidationException::withMessages(['provider' => __('This identity is already linked to another account.')]);
                }

                $account = SocialAccount::query()->firstOrNew([
                    'user_id' => $accountId,
                    'provider' => $provider,
                ]);

                if ($account->exists && $account->provider_id !== $providerId) {
                    throw ValidationException::withMessages(['provider' => __('A different identity is already linked to this account.')]);
                }

                $account->fill([
                    'provider_id' => $providerId,
                    'avatar_url' => $avatarUrl,
                ]);
                if (! $account->save()) {
                    throw new RuntimeException('Social account save was vetoed.');
                }

                return $account;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($this->linkedToAnotherAccount($accountId, $provider, $providerId)) {
                throw ValidationException::withMessages(['provider' => __('This identity is already linked to another account.')]);
            }

            throw $exception;
        }

        return new SocialAccountSnapshot(
            id: (string) $account->getKey(),
            accountId: (string) $account->user_id,
            provider: (string) $account->provider,
            providerId: (string) $account->provider_id,
            avatarUrl: $account->avatar_url,
        );
    }

    private function linkedToAnotherAccount(string $accountId, string $provider, string $providerId): bool
    {
        return SocialAccount::query()
            ->where('provider', $provider)
            ->where('provider_id', $providerId)
            ->where('user_id', '!=', $accountId)
            ->exists();
    }
}
