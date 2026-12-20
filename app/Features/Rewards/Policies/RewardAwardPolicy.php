<?php

declare(strict_types=1);

namespace App\Features\Rewards\Policies;

use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use App\Shared\Auth\AccountActor;

class RewardAwardPolicy
{
    public function viewAny(AccountActor $user): bool
    {
        return true;
    }

    public function view(AccountActor $user, RewardAward $award): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin', 'admin'])) {
            return true;
        }

        return $this->isRecipient($user, $award);
    }

    public function review(AccountActor $user, RewardAward $award): bool
    {
        return $this->canDecide($user, $award);
    }

    public function requestPayout(AccountActor $user, RewardAward $award): bool
    {
        return $this->canDecide($user, $award);
    }

    public function fulfill(AccountActor $user, RewardAward $award): bool
    {
        return $this->canDecide($user, $award);
    }

    public function approve(AccountActor $user, RewardAward $award): bool
    {
        return $this->canDecide($user, $award);
    }

    public function reverse(AccountActor $user, RewardAward $award): bool
    {
        return $this->canDecide($user, $award);
    }

    public function dismissFraud(AccountActor $user, RewardAward $award): bool
    {
        return $this->canDecide($user, $award);
    }

    public function openAppeal(AccountActor $user, RewardAward $award): bool
    {
        return $this->isRecipient($user, $award);
    }

    private function canDecide(AccountActor $user, RewardAward $award): bool
    {
        if (! $user->hasAnyGlobalRole(['super_admin', 'admin'])) {
            return false;
        }

        return ! $this->isRecipient($user, $award);
    }

    private function isRecipient(AccountActor $user, RewardAward $award): bool
    {
        return (string) $award->recipient_type === $user->actorType()
            && (string) $award->recipient_id === $user->actorId();
    }
}
