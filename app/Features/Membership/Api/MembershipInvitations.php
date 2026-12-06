<?php

declare(strict_types=1);

namespace App\Features\Membership\Api;

use App\Shared\Auth\AccountActor;

/**
 * Boundary for membership invitations.
 *
 * The package InviteMemberAction, AcceptInvitationAction and
 * RevokeInvitationAction remain the canonical external writers. This boundary
 * owns the host notification integration and error translation.
 */
interface MembershipInvitations
{
    public function find(string $invitationId, AccountActor $actor): ?MembershipInvitationDetail;

    public function findByToken(string $rawToken): ?MembershipInvitationDetail;

    /**
     * Pending, unexpired invitations for one subject.
     *
     * @return list<MembershipInvitationDetail>
     */
    public function pendingForSubject(
        MemberSubjectType $subjectType,
        string $subjectId,
        AccountActor $actor,
    ): array;

    /**
     * Invitations for one subject ordered newest first.
     *
     * @return list<MembershipInvitationDetail>
     */
    public function recentForSubject(
        MemberSubjectType $subjectType,
        string $subjectId,
        AccountActor $actor,
        int $limit = 20,
    ): array;

    public function pendingExistsForRecipient(
        MemberSubjectType $subjectType,
        string $subjectId,
        string $channel,
        string $recipient,
        AccountActor $actor,
    ): bool;

    /**
     * Issue an app-side invitation with the app-only invitation email.
     *
     * Rejects owner-role invitations and any pending, unexpired invitation for
     * the same subject, channel and recipient.
     */
    public function invite(
        MemberSubjectType $subjectType,
        string $subjectId,
        string $channel,
        string $recipient,
        string $role,
        string $inviterId,
    ): MembershipInvitationDetail;

    /**
     * Accept one invitation on behalf of an account.
     *
     * Delegates the lifecycle transition and membership grant to the canonical
     * package action, including expiry, status, identity and owner-role guards.
     */
    public function accept(string $invitationId, string $accountId, string $token): MembershipInvitationDetail;

    /**
     * Revoke one pending invitation on behalf of an actor.
     */
    public function revoke(string $invitationId, string $actorId): void;
}
