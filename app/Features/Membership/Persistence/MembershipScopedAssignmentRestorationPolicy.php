<?php

declare(strict_types=1);

namespace App\Features\Membership\Persistence;

use AIArmada\Authz\Features\Authorization\Contracts\ScopedAssignmentRestorationPolicy;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MemberSubjectType;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class MembershipScopedAssignmentRestorationPolicy implements ScopedAssignmentRestorationPolicy
{
    public function __construct(private MembershipDirectory $memberships) {}

    public function assertRestorable(RecordReference $actor, RecordReference $subject, string $name, bool $role): void
    {
        $type = MemberSubjectType::tryFrom($subject->type);

        if ($type === null) {
            return;
        }

        $subjectClass = MorphModelResolver::resolve($type->value);
        if (! $subjectClass::query()->whereKey($subject->id)->exists()) {
            throw new AuthorizationException('The scoped authorization subject no longer exists.');
        }

        if ($role && MemberRole::fromSpatieRoleName($name) instanceof MemberRole
            && ! $this->memberships->hasRole($actor->id, $type, $subject->id, $name)) {
            throw new AuthorizationException('The scoped membership role no longer matches the current membership.');
        }
    }
}
