<?php

declare(strict_types=1);

namespace App\Features\Community\Policies;

use App\Shared\Auth\AccountActor;

final class CommunityReleasePolicy
{
    public function viewAny(?AccountActor $user): bool
    {
        return $user instanceof AccountActor
            && $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator', 'editor', 'viewer']);
    }

    public function view(?AccountActor $user): bool
    {
        return $this->viewAny($user);
    }

    public function publish(AccountActor $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin']);
    }
}
