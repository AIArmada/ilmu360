<?php

declare(strict_types=1);

namespace App\Features\Referrals\Actions;

use AIArmada\Referrals\Actions\ResolveReferralInviteLandingAction as PackageLanding;
use App\Features\Referrals\Api\ReferralInvitations;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

final readonly class ResolveReferralInviteLandingAction implements ReferralInvitations
{
    public function __construct(private PackageLanding $landing) {}

    public function land(string $token, string $actorId): array
    {
        $userClass = MorphModelResolver::resolve('user');

        if (! Str::isUuid($actorId)) {
            throw (new ModelNotFoundException)->setModel($userClass, [$actorId]);
        }

        $user = $userClass::query()->findOrFail($actorId);
        $result = $this->landing->handle($token, $user);

        return [
            'outcome' => $result->outcome->value,
            'invite_id' => $result->invite?->id,
            'program_id' => $result->invite?->program_id,
        ];
    }
}
