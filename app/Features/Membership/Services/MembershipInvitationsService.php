<?php

declare(strict_types=1);

namespace App\Features\Membership\Services;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\AcceptInvitationAction;
use AIArmada\Membership\Actions\InviteMemberAction;
use AIArmada\Membership\Actions\RevokeInvitationAction;
use AIArmada\Membership\Data\MembershipIdentity;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Exceptions\AlreadyMemberException;
use AIArmada\Membership\Exceptions\InvalidInvitationException;
use AIArmada\Membership\Exceptions\PendingApplicationConflictException;
use AIArmada\Membership\Exceptions\PendingInvitationExistsException;
use AIArmada\Membership\Queries\MembershipInvitationsQuery;
use App\Features\Membership\Api\MemberInvitationAccess;
use App\Features\Membership\Api\MembershipInvitationDetail;
use App\Features\Membership\Api\MembershipInvitations;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Membership\Models\MemberInvitation;
use App\Models\User;
use App\Platform\Models\MorphModelResolver;
use App\Shared\Auth\AccountActor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class MembershipInvitationsService implements MembershipInvitations
{
    public function __construct(
        private InviteMemberAction $inviteMember,
        private AcceptInvitationAction $acceptInvitation,
        private RevokeInvitationAction $revokeInvitation,
        private MembershipInvitationsQuery $invitations,
    ) {}

    public function find(string $invitationId, AccountActor $actor): ?MembershipInvitationDetail
    {
        $invitation = OwnerContext::withOwner(null, fn () => $this->invitations->find($invitationId));

        if (! $invitation instanceof MemberInvitation
            || ! $invitation->subject_type instanceof MemberSubjectType
            || ! $this->canRead($actor, $invitation->subject_type, (string) $invitation->subject_id)) {
            return null;
        }

        return MembershipValueMapper::invitation($invitation);
    }

    public function findByToken(string $rawToken): ?MembershipInvitationDetail
    {
        $invitation = OwnerContext::withOwner(null, fn () => $this->invitations->findByToken($rawToken));

        return $invitation instanceof MemberInvitation ? MembershipValueMapper::invitation($invitation) : null;
    }

    public function pendingForSubject(MemberSubjectType $subjectType, string $subjectId, AccountActor $actor): array
    {
        if (! $this->canRead($actor, $subjectType, $subjectId)) {
            return [];
        }

        return OwnerContext::withOwner(null, fn (): array => array_map(
            MembershipValueMapper::invitation(...),
            $this->invitations->pendingForSubject(new MembershipIdentity($subjectType->value, $subjectId)),
        ));
    }

    public function recentForSubject(MemberSubjectType $subjectType, string $subjectId, AccountActor $actor, int $limit = 20): array
    {
        if (! $this->canRead($actor, $subjectType, $subjectId)) {
            return [];
        }

        return OwnerContext::withOwner(null, fn (): array => array_map(
            MembershipValueMapper::invitation(...),
            $this->invitations->recentForSubject(new MembershipIdentity($subjectType->value, $subjectId), $limit),
        ));
    }

    public function pendingExistsForRecipient(MemberSubjectType $subjectType, string $subjectId, string $channel, string $recipient, AccountActor $actor): bool
    {
        return $this->canRead($actor, $subjectType, $subjectId)
            && OwnerContext::withOwner(null, fn (): bool => $this->invitations->pendingExistsForRecipient(
                new MembershipIdentity($subjectType->value, $subjectId), $channel, $recipient,
            ));
    }

    private function canRead(AccountActor $actor, MemberSubjectType $type, string $id): bool
    {
        return Str::isUuid($id) && app(MemberInvitationAccess::class)->canInvite($actor, $type, $id);
    }

    public function invite(
        MemberSubjectType $subjectType,
        string $subjectId,
        string $channel,
        string $recipient,
        string $role,
        string $inviterId,
    ): MembershipInvitationDetail {
        if (! Str::isUuid($subjectId) || ! Str::isUuid($inviterId)) {
            throw ValidationException::withMessages(['invitation' => 'Invalid subject or inviter identifier.']);
        }

        $inviter = User::query()->findOrFail($inviterId);
        $this->authorizeSubject($inviter, $subjectType, $subjectId);

        try {
            return OwnerContext::withOwner(null, fn (): MembershipInvitationDetail => MembershipValueMapper::invitation($this->inviteMember->handle(
                $this->subject($subjectType, $subjectId),
                $recipient,
                MemberRole::from($role),
                $inviter,
                channel: $channel,
            )));
        } catch (PendingInvitationExistsException|PendingApplicationConflictException|AlreadyMemberException $exception) {
            throw ValidationException::withMessages(['inviteRecipient' => $exception->getMessage()]);
        }
    }

    public function accept(string $invitationId, string $accountId, string $token): MembershipInvitationDetail
    {
        if (! Str::isUuid($invitationId) || ! Str::isUuid($accountId)) {
            throw ValidationException::withMessages(['invitation' => 'This invitation is no longer valid.']);
        }

        $invitation = MemberInvitation::query()->globalOnly()->findOrFail($invitationId);

        if (! $invitation instanceof MemberInvitation) {
            throw new RuntimeException('The member invitation model must extend the package invitation.');
        }

        try {
            OwnerContext::withOwner(null, fn () => $this->acceptInvitation->handle(
                $invitation,
                User::query()->findOrFail($accountId),
                $token,
            ));
        } catch (InvalidInvitationException $exception) {
            throw ValidationException::withMessages(['invitation' => $exception->getMessage()]);
        }

        return MembershipValueMapper::invitation(MemberInvitation::query()->globalOnly()->findOrFail($invitationId));
    }

    public function revoke(string $invitationId, string $actorId): void
    {
        if (! Str::isUuid($invitationId) || ! Str::isUuid($actorId)) {
            throw ValidationException::withMessages(['invitation' => 'This invitation is no longer valid.']);
        }

        $invitation = MemberInvitation::query()->globalOnly()->findOrFail($invitationId);

        if (! $invitation instanceof MemberInvitation) {
            throw new RuntimeException('The member invitation model must extend the package invitation.');
        }

        $actor = User::query()->findOrFail($actorId);
        $subjectType = $invitation->subject_type;

        if (! $subjectType instanceof MemberSubjectType) {
            throw new AuthorizationException;
        }

        $this->authorizeSubject($actor, $subjectType, (string) $invitation->subject_id);

        OwnerContext::withOwner(null, fn () => $this->revokeInvitation->handle($invitation, $actor));
    }

    private function subject(MemberSubjectType $subjectType, string $subjectId): Model
    {
        $modelClass = MorphModelResolver::resolve($subjectType->value);

        return $modelClass::query()->findOrFail($subjectId);
    }

    private function authorizeSubject(User $actor, MemberSubjectType $subjectType, string $subjectId): void
    {
        if (! app(MemberInvitationAccess::class)->canInvite($actor, $subjectType, $subjectId)) {
            throw new AuthorizationException;
        }
    }
}
