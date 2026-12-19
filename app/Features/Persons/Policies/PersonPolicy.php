<?php

namespace App\Features\Persons\Policies;

use App\Features\Membership\Api\MemberPermissions;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Models\Person;
use App\Models\User;

class PersonPolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, Person $person): bool
    {
        if ($person->status === 'verified') {
            return true;
        }

        if (! $user instanceof User) {
            return false;
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return app(MemberPermissions::class)->canSubject($user, 'person.view', MemberSubjectType::Person, (string) $person->getKey());
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Person $person): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        if ($person->members()->whereKey($user->getKey())->wherePivotIn('role', ['owner', 'admin', 'editor'])->exists()) {
            return true;
        }

        return app(MemberPermissions::class)->canSubject($user, 'person.update', MemberSubjectType::Person, (string) $person->getKey());
    }

    public function delete(User $user, Person $person): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin'])) {
            return true;
        }

        return app(MemberPermissions::class)->canSubject($user, 'person.delete', MemberSubjectType::Person, (string) $person->getKey());
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function manageMembers(User $user, Person $person): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin'])) {
            return true;
        }

        return app(MemberPermissions::class)->canSubject($user, 'person.manage-members', MemberSubjectType::Person, (string) $person->getKey());
    }

    public function transferOwnership(User $user, Person $person): bool
    {
        return app(MemberPermissions::class)->canSubject($user, 'person.transfer-ownership', MemberSubjectType::Person, (string) $person->getKey());
    }
}
