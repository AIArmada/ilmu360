<?php

declare(strict_types=1);

namespace App\Features\Rewards\Policies;

use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitItem;
use App\Shared\Auth\AccountActor;

class RewardBenefitItemPolicy
{
    public function viewAny(AccountActor $user): bool
    {
        return true;
    }

    public function view(AccountActor $user, RewardBenefitItem $item): bool
    {
        return true;
    }

    public function create(AccountActor $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin']);
    }

    public function retire(AccountActor $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin']);
    }
}
