<?php

namespace App\Features\Registration\Policies;

use AIArmada\Events\Contracts\EventRefundEligibility;
use App\Features\Events\Models\Event;
use App\Features\Membership\Api\MemberPermissions;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Registration\Models\Registration;
use App\Models\User;

class RegistrationPolicy
{
    public function viewAny(User $user): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        $memberPermissions = app(MemberPermissions::class);

        return $memberPermissions->hasAnyInstitutionPermission($user, 'event.viewRegistrations')
            || $memberPermissions->hasAnyEventPermission($user, 'event.viewRegistrations');
    }

    public function view(User $user, Registration $registration): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        if ($registration->isForUser($user)) {
            return true;
        }

        $memberPermissions = app(MemberPermissions::class);

        $event = $registration->event;
        if ($event instanceof Event && $memberPermissions->canSubject($user, 'event.viewRegistrations', MemberSubjectType::Event, (string) $event->getKey())) {
            return true;
        }

        if ($event instanceof Event && $event->institution) {
            return $memberPermissions->canSubject($user, 'event.viewRegistrations', MemberSubjectType::Institution, (string) $event->institution->getKey());
        }

        return false;
    }

    public function update(User $user, Registration $registration): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        if ($registration->isForUser($user)) {
            return true;
        }

        $memberPermissions = app(MemberPermissions::class);

        $event = $registration->event;
        if ($event instanceof Event && $memberPermissions->canSubject($user, 'event.exportRegistrations', MemberSubjectType::Event, (string) $event->getKey())) {
            return true;
        }

        if ($event instanceof Event && $event->institution) {
            return $memberPermissions->canSubject($user, 'event.exportRegistrations', MemberSubjectType::Institution, (string) $event->institution->getKey());
        }

        return false;
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin']);
    }

    /**
     * Only the purchaser may request a normal event refund. Organizers use
     * the event-level manageAdmissions permission for exceptional refunds.
     */
    public function requestRefund(User $user, Registration $registration): bool
    {
        $event = $registration->event;

        return $event instanceof Event
            && app(EventRefundEligibility::class)->canSelfServiceRefund(
                $user,
                (string) $event->getKey(),
                (string) $registration->getKey(),
            );
    }

    public function export(User $user): bool
    {
        if ($user->hasAnyGlobalRole(['super_admin'])) {
            return true;
        }

        $memberPermissions = app(MemberPermissions::class);

        return $memberPermissions->hasAnyInstitutionPermission($user, 'event.exportRegistrations')
            || $memberPermissions->hasAnyEventPermission($user, 'event.exportRegistrations');
    }
}
