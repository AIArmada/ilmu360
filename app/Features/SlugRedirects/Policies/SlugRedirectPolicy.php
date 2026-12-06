<?php

declare(strict_types=1);

namespace App\Features\SlugRedirects\Policies;

use AIArmada\CommerceSupport\Features\SlugRedirects\Models\SlugRedirect;
use App\Shared\Auth\AccountActor;

class SlugRedirectPolicy
{
    public function delete(AccountActor $user, SlugRedirect $redirect): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function deleteAny(AccountActor $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }
}
