<?php

namespace App\Features\Events\Policies;

use AIArmada\Events\Data\EventVisibility;
use App\Features\Events\Models\Event;
use App\Features\Events\States\EventStatus\Draft;
use App\Features\Events\Support\UrusEventVisibility;
use App\Features\Membership\Api\MemberPermissions;
use App\Features\Organizations\Api\OrganizationAccess;
use App\Models\User;
use App\Platform\Admin\Filament\UrusTenantContext;

class EventPolicy
{
    public function viewAny(?User $user): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            if (! $user instanceof User) {
                return false;
            }

            $context = app(UrusTenantContext::class);

            return $context->canAccessFor($user)
                && UrusEventVisibility::hasAnyScopedViewPermission($user);
        }

        return true;
    }

    public function view(?User $user, Event $event): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            return $user instanceof User
                && UrusEventVisibility::eventAllowsUser($event, $user, 'event.view');
        }

        if ($event->visibility === EventVisibility::Public && $event->isPubliclyReachable()) {
            return true;
        }

        if ($event->visibility === EventVisibility::Unlisted && $event->isPubliclyReachable()) {
            return true;
        }

        if (! $user instanceof User) {
            return false;
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        if ($event->submissions()->where('submitter_type', $user->getMorphClass())->where('submitter_id', $user->id)->exists()) {
            return true;
        }

        if ($this->isDraftCreatedBy($user, $event)) {
            return true;
        }

        return $event->userCanView($user);
    }

    public function create(User $user): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            $context = app(UrusTenantContext::class);
            $tenant = $context->tenant();

            if (! $tenant instanceof \App\Platform\Admin\Filament\UrusTenant || ! $context->canAccessFor($user, $tenant)) {
                return false;
            }

            return match ($tenant->subjectType()) {
                \App\Features\Membership\Api\MemberSubjectType::Institution => $context->canForActor(
                    $user,
                    $tenant->subjectType(),
                    $tenant->subjectId(),
                    'event.create',
                ),
                \App\Features\Membership\Api\MemberSubjectType::Person => $context->canForActor(
                    $user,
                    $tenant->subjectType(),
                    $tenant->subjectId(),
                    'event.update',
                ),
                \App\Features\Membership\Api\MemberSubjectType::Organization => app(OrganizationAccess::class)->canCreateEvent(
                    (string) $user->getKey(),
                    $tenant->subjectId(),
                ),
                \App\Features\Membership\Api\MemberSubjectType::Event,
                \App\Features\Membership\Api\MemberSubjectType::Reference => false,
            };
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        $permissions = app(MemberPermissions::class);

        return $permissions->hasAnyEventPermission($user, 'event.create')
            || $permissions->hasAnyInstitutionPermission($user, 'event.create')
            || $permissions->hasAnyPersonPermission($user, 'event.update');
    }

    public function update(User $user, Event $event): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            return UrusEventVisibility::eventAllowsUser($event, $user, 'event.update');
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        if ($event->submissions()->where('submitter_type', $user->getMorphClass())->where('submitter_id', $user->id)->exists() && in_array((string) $event->status, ['draft', 'pending', 'needs_changes'])) {
            return true;
        }

        if ($this->isDraftCreatedBy($user, $event)) {
            return true;
        }

        if ($event->userCanApprovePublicSubmission($user)) {
            return true;
        }

        return $event->userCanManage($user);
    }

    public function delete(User $user, Event $event): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            if (! UrusEventVisibility::eventAllowsUser($event, $user, 'event.delete')) {
                return false;
            }

            if (UrusEventVisibility::isDirectEventWorkspace()) {
                $status = $event->getAttribute('status');

                return $status !== null && $status->equals(Draft::class);
            }

            return true;
        }

        if ($user->hasAnyGlobalRole(['super_admin'])) {
            return true;
        }

        if ($event->userHasScopedEventPermission($user, 'event.delete', includeEventScope: false)) {
            return true;
        }

        $status = $event->getAttribute('status');

        if ($status === null || ! $status->equals(Draft::class)) {
            return false;
        }

        return $event->userCanDelete($user);
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function moderate(User $user, Event $event): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            return UrusEventVisibility::eventAllowsUser($event, $user, 'event.approve');
        }

        return $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    public function approve(User $user, Event $event): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            if (! $event->userCanApprovePublicSubmission($user)) {
                return false;
            }

            return UrusEventVisibility::eventAllowsUser($event, $user, 'event.approve', includeEventScope: false);
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return ! $event->submissions()
                ->where('submitter_type', $user->getMorphClass())
                ->where('submitter_id', (string) $user->getKey())
                ->exists();
        }

        return $event->userCanApprovePublicSubmission($user);
    }

    public function viewRegistrations(User $user, Event $event): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            return UrusEventVisibility::eventAllowsUser($event, $user, 'event.viewRegistrations');
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return $event->userHasScopedEventPermission($user, 'event.viewRegistrations');
    }

    public function exportRegistrations(User $user, Event $event): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            return UrusEventVisibility::eventAllowsUser($event, $user, 'event.exportRegistrations');
        }

        if ($user->hasAnyGlobalRole(['super_admin'])) {
            return true;
        }

        return $event->userHasScopedEventPermission($user, 'event.exportRegistrations');
    }

    public function manageMembers(User $user, Event $event): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            return UrusEventVisibility::eventAllowsUser($event, $user, 'event.manageMembers');
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return $event->userHasScopedEventPermission($user, 'event.manageMembers');
    }

    public function manageAttendance(User $user, Event $event): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            return UrusEventVisibility::eventAllowsUser($event, $user, 'event.manageAttendance');
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return $event->userHasScopedEventPermission($user, 'event.manageAttendance');
    }

    public function manageAdmissions(User $user, Event $event): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            return UrusEventVisibility::eventAllowsUser($event, $user, 'event.manageAdmissions');
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return $event->userHasScopedEventPermission($user, 'event.manageAdmissions');
    }

    public function publishChange(User $user, Event $event): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            return UrusEventVisibility::eventAllowsUser($event, $user, 'event.update', includePersonSubject: false);
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return $event->userHasScopedEventPermission($user, 'event.update', includePersonSubject: false);
    }

    public function createReplacement(User $user, Event $event): bool
    {
        return $this->publishChange($user, $event);
    }

    public function linkReplacement(User $user, Event $event): bool
    {
        return $this->publishChange($user, $event);
    }

    private function isDraftCreatedBy(User $user, Event $event): bool
    {
        return (string) $event->status === 'draft'
            && $event->created_by_type === $user->getMorphClass()
            && (string) $event->created_by_id === (string) $user->getKey();
    }
}
