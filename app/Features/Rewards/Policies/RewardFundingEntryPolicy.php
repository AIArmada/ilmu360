<?php

declare(strict_types=1);

namespace App\Features\Rewards\Policies;

use AIArmada\Rewards\Features\Finance\Models\RewardFundingEntry;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use App\Shared\Auth\AccountActor;
use Illuminate\Support\Str;

/**
 * Funding entries are finance-staff only: members never read or write
 * program budgets. Recording requires staff; entries are immutable after.
 */
class RewardFundingEntryPolicy
{
    public function viewAny(AccountActor $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin']);
    }

    public function view(AccountActor $user, RewardFundingEntry $entry): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin']);
    }

    public function record(AccountActor $user, string $programId): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin'])
            && Str::isUuid($programId)
            && RewardProgram::query()->whereKey($programId)->exists();
    }
}
