<?php

namespace App\Features\Persons\Policies;

use App\Features\Membership\Api\MemberPermissions;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Models\Person;
use App\Models\User;
use App\Platform\Admin\Filament\UrusTenantContext;

class PersonPolicy
{
    public function viewAny(?User $user): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $user instanceof User
                && $context->selectedType() === MemberSubjectType::Person
                && $context->canAccessFor($user);
        }

        return true;
    }

    public function view(?User $user, Person $person): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $person, 'person.view');
        }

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
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $person, 'person.update');
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return app(MemberPermissions::class)->canSubject($user, 'person.update', MemberSubjectType::Person, (string) $person->getKey());
    }

    public function delete(User $user, Person $person): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $person, 'person.delete');
        }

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
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $person, 'person.manageMembers');
        }

        if ($user->hasAnyGlobalRole(['super_admin'])) {
            return true;
        }

        return app(MemberPermissions::class)->canSubject($user, 'person.manageMembers', MemberSubjectType::Person, (string) $person->getKey());
    }

    public function transferOwnership(User $user, Person $person): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $person, 'person.transferOwnership');
        }

        return app(MemberPermissions::class)->canSubject($user, 'person.transferOwnership', MemberSubjectType::Person, (string) $person->getKey());
    }

    private function urusCan(?User $user, Person $person, string $permission): bool
    {
        $context = app(UrusTenantContext::class);
        $subjectId = (string) $person->getKey();

        return $user instanceof User
            && $context->isSelected(MemberSubjectType::Person, $subjectId)
            && $context->canForActor($user, MemberSubjectType::Person, $subjectId, $permission);
    }
}
