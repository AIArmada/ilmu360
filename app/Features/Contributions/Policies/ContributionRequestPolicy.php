<?php

declare(strict_types=1);

namespace App\Features\Contributions\Policies;

use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class ContributionRequestPolicy
{
    public function review(User $user, ContributionRequest $request): bool
    {
        if ($request->type === ContributionRequestType::Update
            && (string) $request->proposer_id === (string) $user->getKey()) {
            return false;
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        if ($request->type === ContributionRequestType::Create) {
            return false;
        }

        return $request->entity instanceof Model
            && $user->can('update', $request->entity);
    }

    public function delete(User $user, ContributionRequest $request): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }
}
