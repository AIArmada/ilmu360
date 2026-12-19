<?php

declare(strict_types=1);

namespace App\Features\Rewards\Policies;

use AIArmada\Rewards\Features\Entitlements\Models\RewardRecovery;
use App\Shared\Auth\AccountActor;

class RewardRecoveryPolicy
{
    public function viewAny(AccountActor $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin']);
    }

    public function view(AccountActor $user, RewardRecovery $recovery): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin']);
    }

    public function open(AccountActor $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin']);
    }

    public function settle(AccountActor $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin']);
    }

    public function writeOff(AccountActor $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin']);
    }
}
