<?php

namespace App\Features\References\Policies;

use App\Features\Membership\Api\MemberPermissions;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\References\Models\Reference;
use App\Models\User;
use App\Platform\Admin\Filament\UrusTenantContext;

class ReferencePolicy
{
    public function viewAny(?User $user): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $user instanceof User
                && $context->selectedType() === MemberSubjectType::Reference
                && $context->canAccessFor($user);
        }

        return true;
    }

    public function view(?User $user, Reference $reference): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $reference, 'reference.view');
        }

        if ($reference->isPubliclyVisible()) {
            return true;
        }

        if (! $user instanceof User) {
            return false;
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return app(MemberPermissions::class)->canSubject($user, 'reference.view', MemberSubjectType::Reference, (string) $reference->getKey());
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Reference $reference): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $reference, 'reference.update');
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return app(MemberPermissions::class)->canSubject($user, 'reference.update', MemberSubjectType::Reference, (string) $reference->getKey());
    }

    public function delete(User $user, Reference $reference): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $reference, 'reference.delete');
        }

        if ($user->hasAnyGlobalRole(['super_admin'])) {
            return true;
        }

        return app(MemberPermissions::class)->canSubject($user, 'reference.delete', MemberSubjectType::Reference, (string) $reference->getKey());
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function manageMembers(User $user, Reference $reference): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $reference, 'reference.manageMembers');
        }

        if ($user->hasAnyGlobalRole(['super_admin'])) {
            return true;
        }

        return app(MemberPermissions::class)->canSubject($user, 'reference.manageMembers', MemberSubjectType::Reference, (string) $reference->getKey());
    }

    public function approve(User $user, Reference $reference): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $reference, 'reference.approve');
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'moderator'])) {
            return true;
        }

        return app(MemberPermissions::class)->canSubject($user, 'reference.approve', MemberSubjectType::Reference, (string) $reference->getKey());
    }

    private function urusCan(?User $user, Reference $reference, string $permission): bool
    {
        $context = app(UrusTenantContext::class);
        $subjectId = (string) $reference->getKey();

        return $user instanceof User
            && $context->isSelected(MemberSubjectType::Reference, $subjectId)
            && $context->canForActor($user, MemberSubjectType::Reference, $subjectId, $permission);
    }
}
