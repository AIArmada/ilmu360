<?php

declare(strict_types=1);

namespace App\Features\Events\Policies;

use App\Features\Events\Models\Series;
use App\Models\User;

class SeriesPolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, Series $series): bool
    {
        if ($series->visibility === 'public' && (string) $series->status === 'active') {
            return true;
        }

        return $user instanceof User
            && $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    public function create(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    public function update(User $user, Series $series): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    public function delete(User $user, Series $series): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function restore(User $user, Series $series): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function restoreAny(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function forceDelete(User $user, Series $series): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }
}
