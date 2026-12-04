<?php

declare(strict_types=1);

namespace App\Platform\Addressing\Policies;

use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use App\Models\User;

class AddressCountryPolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, AddressCountry $addressCountry): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function update(User $user, AddressCountry $addressCountry): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function delete(User $user, AddressCountry $addressCountry): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function restore(User $user, AddressCountry $addressCountry): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function forceDelete(User $user, AddressCountry $addressCountry): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }
}
