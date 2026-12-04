<?php

declare(strict_types=1);

namespace App\Features\Membership\Policies;

use App\Features\Membership\Models\MembershipApplication;
use App\Models\User;

class MembershipApplicationPolicy
{
    public function downloadEvidence(User $user, MembershipApplication $application): bool
    {
        return (string) $application->applicant_id === (string) $user->getKey()
            || $user->globalRoles()->whereIn('name', ['super_admin', 'admin', 'moderator'])->exists();
    }

    public function delete(User $user, MembershipApplication $application): bool
    {
        return $user->globalRoles()->where('name', 'super_admin')->exists();
    }

    public function deleteAny(User $user): bool
    {
        return $user->globalRoles()->where('name', 'super_admin')->exists();
    }
}
