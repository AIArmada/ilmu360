<?php

namespace App\Features\Events\Policies;

use AIArmada\Events\Data\EventVisibility;
use App\Features\Events\Models\Event;
use App\Features\Events\States\EventStatus\Draft;
use App\Models\User;

class EventPolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, Event $event): bool
    {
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
        return true;
    }

    public function update(User $user, Event $event): bool
    {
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
        return $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    public function approve(User $user, Event $event): bool
    {
        return $event->userCanApprovePublicSubmission($user);
    }

    public function viewRegistrations(User $user, Event $event): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return $event->userHasScopedEventPermission($user, 'event.viewRegistrations');
    }

    public function exportRegistrations(User $user, Event $event): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin'])) {
            return true;
        }

        return $event->userHasScopedEventPermission($user, 'event.exportRegistrations');
    }

    public function manageMembers(User $user, Event $event): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return $event->userHasScopedEventPermission($user, 'event.manageMembers');
    }

    public function manageAttendance(User $user, Event $event): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return $event->userHasScopedEventPermission($user, 'event.manageAttendance');
    }

    public function manageAdmissions(User $user, Event $event): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return $event->userHasScopedEventPermission($user, 'event.manageAdmissions');
    }

    public function publishChange(User $user, Event $event): bool
    {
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
        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return $event->userHasScopedEventPermission($user, 'event.update', includePersonSubject: false);
    }

    public function approveFactualCorrection(User $user, Event $event): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        return $event->userHasScopedEventPermission($user, 'event.approve', includePersonSubject: false);
    }

    private function isDraftCreatedBy(User $user, Event $event): bool
    {
        return (string) $event->status === 'draft'
            && $event->created_by_type === $user->getMorphClass()
            && (string) $event->created_by_id === (string) $user->getKey();
    }
}
