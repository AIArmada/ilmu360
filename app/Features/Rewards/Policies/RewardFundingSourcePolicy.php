<?php

declare(strict_types=1);

namespace App\Features\Rewards\Policies;

use App\Shared\Auth\AccountActor;

final class RewardFundingSourcePolicy
{
    public function record(AccountActor $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin']);
    }
}
