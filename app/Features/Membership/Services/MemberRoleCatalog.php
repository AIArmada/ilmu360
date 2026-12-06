<?php

declare(strict_types=1);

namespace App\Features\Membership\Services;

use AIArmada\Authz\Features\Authorization\Queries\ScopedRoleCatalog;
use AIArmada\CommerceSupport\Data\RecordReference;
use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MemberSubjectType;
use App\Models\User;
use App\Shared\Auth\AccountActor;

final readonly class MemberRoleCatalog
{
    public function __construct(
        private MembershipDirectory $memberships,
        private ScopedRoleCatalog $roles,
    ) {}

    /** @return list<string> */
    public function roleNamesFor(AccountActor $user, MemberSubjectType $type): array
    {
        if (! $user instanceof User) {
            return [];
        }

        $subjectId = $this->memberships->subjectIdsFor($user->actorId(), $type)[0] ?? null;

        return $subjectId === null ? [] : $this->roles->roleNamesFor(
            new RecordReference($user->getMorphClass(), $user->actorId()),
            new RecordReference($type->value, $subjectId),
        );
    }
}
