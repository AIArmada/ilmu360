<?php

declare(strict_types=1);

namespace App\Features\Identity\Contributors;

use App\Features\Identity\Actions\SocialAccountLifecycleAction;
use App\Shared\Auth\AccountLifecycleContributor;

final readonly class IdentityAccountLifecycleContributor implements AccountLifecycleContributor
{
    public function __construct(private SocialAccountLifecycleAction $socialAccounts) {}

    public function key(): string
    {
        return 'identity';
    }

    public function priority(): int
    {
        return 300;
    }

    public function snapshot(string $accountId): array
    {
        return $this->socialAccounts->snapshot($accountId);
    }

    public function detach(string $accountId): void
    {
        $this->socialAccounts->detach($accountId);
    }

    public function restore(string $accountId, array $snapshot): void
    {
        $this->socialAccounts->restore($accountId, $snapshot);
    }

    public function afterRestore(string $accountId): void {}
}
