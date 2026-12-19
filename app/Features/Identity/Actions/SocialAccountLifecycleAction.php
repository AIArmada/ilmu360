<?php

declare(strict_types=1);

namespace App\Features\Identity\Actions;

use App\Features\Identity\Models\SocialAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Snapshot, remove, and recreate an account's social login links around
 * account deletion and restoration.
 */
final class SocialAccountLifecycleAction
{
    /**
     * @return array{social_accounts: list<array<string, mixed>>}
     */
    public function snapshot(string $accountId): array
    {
        return [
            'social_accounts' => array_values(SocialAccount::query()
                ->where('user_id', $accountId)
                ->get()
                ->map->attributesToArray()
                ->all()),
        ];
    }

    public function detach(string $accountId): void
    {
        SocialAccount::query()
            ->where('user_id', $accountId)
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function restore(string $accountId, array $snapshot): void
    {
        $records = $snapshot['social_accounts'] ?? [];

        if (! is_array($records)) {
            return;
        }

        foreach ($records as $attributes) {
            if (! is_array($attributes)
                || ($attributes['user_id'] ?? null) !== $accountId
                || ! is_string($attributes['id'] ?? null)
                || ! Str::isUuid($attributes['id'])
                || ! is_string($attributes['provider'] ?? null)
                || ! is_string($attributes['provider_id'] ?? null)) {
                continue;
            }

            $socialAccount = new SocialAccount;
            $socialAccount->forceFill($attributes);

            $inserted = DB::table('socialite')->insertOrIgnore($socialAccount->getAttributes());

            if ($inserted === 0 && ! SocialAccount::query()
                ->where('provider', $attributes['provider'])
                ->where('provider_id', $attributes['provider_id'])
                ->exists()) {
                throw new RuntimeException('Social account restoration failed.');
            }
        }
    }
}
