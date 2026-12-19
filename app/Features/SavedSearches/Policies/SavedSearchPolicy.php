<?php

declare(strict_types=1);

namespace App\Features\SavedSearches\Policies;

use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use App\Features\SavedSearches\Api\SavedSearchSnapshot;
use App\Shared\Auth\ResourceOwner;

class SavedSearchPolicy
{
    public function viewAny(ResourceOwner $user): bool
    {
        return true;
    }

    public function view(ResourceOwner $user, SavedSearch|SavedSearchSnapshot $savedSearch): bool
    {
        return $this->isOwner($user, $savedSearch);
    }

    public function create(ResourceOwner $user): bool
    {
        return true;
    }

    public function update(ResourceOwner $user, SavedSearch|SavedSearchSnapshot $savedSearch): bool
    {
        return $this->isOwner($user, $savedSearch);
    }

    public function delete(ResourceOwner $user, SavedSearch|SavedSearchSnapshot $savedSearch): bool
    {
        return $this->isOwner($user, $savedSearch);
    }

    public function deleteAny(ResourceOwner $user): bool
    {
        return false;
    }

    private function isOwner(ResourceOwner $user, SavedSearch|SavedSearchSnapshot $savedSearch): bool
    {
        $ownerType = $savedSearch instanceof SavedSearchSnapshot ? $savedSearch->userType : $savedSearch->user_type;
        $ownerId = $savedSearch instanceof SavedSearchSnapshot ? $savedSearch->userId : $savedSearch->user_id;

        return $user->resourceOwnerType() === $ownerType && $user->resourceOwnerId() === $ownerId;
    }
}
