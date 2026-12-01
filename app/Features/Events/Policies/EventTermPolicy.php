<?php

declare(strict_types=1);

namespace App\Features\Events\Policies;

use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Models\User;

final class EventTermPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['super_admin', 'admin']);
    }

    public function view(User $user, EventTerm $term): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, EventTerm $term): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, EventTerm $term): bool
    {
        return $this->viewAny($user);
    }
}
