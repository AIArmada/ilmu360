<?php

declare(strict_types=1);

namespace App\Features\Places\Policies;

use App\Features\Places\Models\Venue;
use App\Models\User;

class VenuePolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, Venue $venue): bool
    {
        if ($venue->status === 'verified' && (string) $venue->visibility === 'public') {
            return true;
        }

        return $user instanceof User
            && $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    public function create(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    public function update(User $user, Venue $venue): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    public function delete(User $user, Venue $venue): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function restore(User $user, Venue $venue): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function restoreAny(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function forceDelete(User $user, Venue $venue): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }
}
