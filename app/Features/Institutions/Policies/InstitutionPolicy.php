<?php

declare(strict_types=1);

namespace App\Features\Institutions\Policies;

use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MembershipAuthorization;
use App\Features\Membership\Api\MemberSubjectType;
use App\Platform\Admin\Filament\UrusTenantContext;
use App\Shared\Auth\AccountActor;

class InstitutionPolicy
{
    public function __construct(private readonly MembershipAuthorization $authorization) {}

    public function viewAny(?AccountActor $user): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $user instanceof \App\Models\User
                && $context->selectedType() === MemberSubjectType::Institution
                && $context->canAccessFor($user);
        }

        return true;
    }

    public function view(?AccountActor $user, Institution $institution): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $institution, 'institution.view');
        }

        if (in_array($institution->status, InstitutionStatus::publiclyVisible(), true)) {
            return true;
        }

        if (! $user instanceof AccountActor) {
            return false;
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return $this->authorization->can(
            $user->actorId(),
            'institution.view',
            MemberSubjectType::Institution,
            (string) $institution->getKey(),
        );
    }

    public function create(AccountActor $user): bool
    {
        return true;
    }

    public function update(AccountActor $user, Institution $institution): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $institution, 'institution.update');
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return $this->authorization->can(
            $user->actorId(),
            'institution.update',
            MemberSubjectType::Institution,
            (string) $institution->getKey(),
        );
    }

    public function delete(AccountActor $user, Institution $institution): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $institution, 'institution.delete');
        }

        if ($user->hasAnyGlobalRole(['super_admin'])) {
            return true;
        }

        return $this->authorization->can(
            $user->actorId(),
            'institution.delete',
            MemberSubjectType::Institution,
            (string) $institution->getKey(),
        );
    }

    public function deleteAny(AccountActor $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function manageMembers(AccountActor $user, Institution $institution): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $institution, 'institution.manageMembers');
        }

        if ($user->hasAnyGlobalRole(['super_admin'])) {
            return true;
        }

        return $this->authorization->can(
            $user->actorId(),
            'institution.manageMembers',
            MemberSubjectType::Institution,
            (string) $institution->getKey(),
        );
    }

    public function manageDonationChannels(AccountActor $user, Institution $institution): bool
    {
        $context = app(UrusTenantContext::class);

        if ($context->isUrusPanel()) {
            return $this->urusCan($user, $institution, 'institution.manageDonationChannels');
        }

        if ($user->hasAnyGlobalRole(['super_admin'])) {
            return true;
        }

        return $this->authorization->can(
            $user->actorId(),
            'institution.manageDonationChannels',
            MemberSubjectType::Institution,
            (string) $institution->getKey(),
        );
    }

    private function urusCan(?AccountActor $user, Institution $institution, string $permission): bool
    {
        $context = app(UrusTenantContext::class);
        $subjectId = (string) $institution->getKey();

        return $user instanceof AccountActor
            && $context->isSelected(MemberSubjectType::Institution, $subjectId)
            && $context->canForActor($user, MemberSubjectType::Institution, $subjectId, $permission);
    }
}
