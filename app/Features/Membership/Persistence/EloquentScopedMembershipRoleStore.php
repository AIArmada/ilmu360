<?php

declare(strict_types=1);

namespace App\Features\Membership\Persistence;

use AIArmada\Authz\Features\Authorization\Actions\ManageScopedRoleLifecycleAction;
use AIArmada\CommerceSupport\Data\RecordReference;
use App\Features\Membership\Api\ScopedMembershipRoleStore;
use App\Shared\Auth\UserMorphType;

final readonly class EloquentScopedMembershipRoleStore implements ScopedMembershipRoleStore
{
    public function __construct(
        private UserMorphType $userMorphType,
        private ManageScopedRoleLifecycleAction $lifecycle,
        private MembershipScopedAssignmentRestorationPolicy $policy,
    ) {}

    public function snapshot(string $accountId): array
    {
        return $this->lifecycle->snapshot($this->actor($accountId));
    }

    public function detach(string $accountId): void
    {
        $this->lifecycle->detach($this->actor($accountId));
    }

    public function restore(string $accountId, array $snapshot): void
    {
        $this->lifecycle->restore($this->actor($accountId), $snapshot, $this->policy);
    }

    private function actor(string $accountId): RecordReference
    {
        return new RecordReference($this->userMorphType->morphClass(), $accountId);
    }
}
