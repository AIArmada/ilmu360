<?php

declare(strict_types=1);

namespace App\Platform\Auditing\Policies;

use App\Models\User;
use App\Platform\Auditing\Models\Audit;

class FilamentAuditPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->globalRoles()->whereIn('name', ['super_admin', 'admin', 'moderator'])->exists();
    }

    public function view(User $user, Audit $audit): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Audit $audit): bool
    {
        return false;
    }

    public function delete(User $user, Audit $audit): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
