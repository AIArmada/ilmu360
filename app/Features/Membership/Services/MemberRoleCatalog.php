<?php

declare(strict_types=1);

namespace App\Features\Membership\Services;

use AIArmada\Authz\Facades\Authz;
use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MemberSubjectType;
use App\Models\User;
use App\Shared\Auth\AccountActor;

final readonly class MemberRoleCatalog
{
    public function __construct(
        private MembershipDirectory $memberships,
    ) {}

    /** @return list<string> */
    public function roleNamesFor(AccountActor $user, MemberSubjectType $type): array
    {
        if (! $user instanceof User) {
            return [];
        }

        $subjectId = $this->memberships->subjectIdsFor($user->actorId(), $type)[0] ?? null;

        if ($subjectId === null) {
            return [];
        }

        $scope = AuthzScope::query()
            ->where('scopeable_type', $type->value)
            ->where('scopeable_id', $subjectId)
            ->first();

        if ($scope === null) {
            return [];
        }

        /** @var list<string> $roles */
        $roles = Authz::withScope($scope, fn (): array => $user->getRoleNames()->values()->all(), $user);

        return $roles;
    }
}
