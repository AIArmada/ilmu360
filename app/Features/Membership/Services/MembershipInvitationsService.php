<?php

declare(strict_types=1);

namespace App\Features\Membership\Services;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\AcceptInvitationAction;
use AIArmada\Membership\Actions\InviteMemberAction;
use AIArmada\Membership\Actions\RevokeInvitationAction;
use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Exceptions\AlreadyMemberException;
use AIArmada\Membership\Exceptions\InvalidInvitationException;
use AIArmada\Membership\Exceptions\PendingApplicationConflictException;
use AIArmada\Membership\Exceptions\PendingInvitationExistsException;
use AIArmada\Membership\Support\InvitationChannelManager;
use App\Features\Membership\Api\MemberInvitationAccess;
use App\Features\Membership\Api\MembershipInvitationDetail;
use App\Features\Membership\Api\MembershipInvitations;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Membership\Models\MemberInvitation;
use App\Models\User;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

final readonly class MembershipInvitationsService implements MembershipInvitations
{
    public function __construct(
        private InviteMemberAction $inviteMember,
        private AcceptInvitationAction $acceptInvitation,
        private RevokeInvitationAction $revokeInvitation,
        private InvitationChannelManager $channels,
    ) {}

    public function find(string $invitationId): ?MembershipInvitationDetail
    {
        if (! Str::isUuid($invitationId)) {
            return null;
        }

        $invitation = $this->query()->find($invitationId);

        return $invitation instanceof Model
            ? MembershipValueMapper::invitation($invitation)
            : null;
    }

    public function findByToken(string $rawToken): ?MembershipInvitationDetail
    {
        $modelClass = MorphModelResolver::resolve('member_invitation');
        $invitation = $this->query()
            ->where('token', $modelClass::tokenForStorage($rawToken))
            ->first();

        return $invitation instanceof Model
            ? MembershipValueMapper::invitation($invitation)
            : null;
    }

    public function pendingForSubject(
        MemberSubjectType $subjectType,
        string $subjectId,
    ): array {
        if (! Str::isUuid($subjectId)) {
            return [];
        }

        return array_values($this->pendingQuery($subjectType, $subjectId)
            ->latest('created_at')
            ->get()
            ->map(static fn (Model $invitation): MembershipInvitationDetail => MembershipValueMapper::invitation($invitation))
            ->all());
    }

    public function recentForSubject(
        MemberSubjectType $subjectType,
        string $subjectId,
        int $limit = 20,
    ): array {
        if (! Str::isUuid($subjectId)) {
            return [];
        }

        return array_values($this->query()
            ->where('subject_type', $subjectType->value)
            ->where('subject_id', $subjectId)
            ->latest('created_at')
            ->orderByDesc('id')
            ->limit(max(0, min(100, $limit)))
            ->get()
            ->map(static fn (Model $invitation): MembershipInvitationDetail => MembershipValueMapper::invitation($invitation))
            ->all());
    }

    public function pendingExistsForRecipient(
        MemberSubjectType $subjectType,
        string $subjectId,
        string $channel,
        string $recipient,
    ): bool {
        if (! Str::isUuid($subjectId)) {
            return false;
        }

        try {
            $normalizedRecipient = $this->channels->channel($channel)->normalize($recipient);
        } catch (InvalidArgumentException) {
            return false;
        }

        return $this->pendingQuery($subjectType, $subjectId)
            ->where('channel', $channel)
            ->where('recipient', $normalizedRecipient)
            ->exists();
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

        $invitation = $this->query()->findOrFail($invitationId);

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

        return MembershipValueMapper::invitation($this->query()->findOrFail($invitationId));
    }

    public function revoke(string $invitationId, string $actorId): void
    {
        if (! Str::isUuid($invitationId) || ! Str::isUuid($actorId)) {
            throw ValidationException::withMessages(['invitation' => 'This invitation is no longer valid.']);
        }

        $invitation = $this->query()->findOrFail($invitationId);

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

    /**
     * @return Builder<MemberInvitation>
     */
    private function pendingQuery(
        MemberSubjectType $subjectType,
        string $subjectId,
    ): Builder {
        return $this->query()
            ->where('subject_type', $subjectType->value)
            ->where('subject_id', $subjectId)
            ->where('status', InvitationStatus::Pending->value)
            ->where(function (Builder $query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
    }

    /**
     * @return Builder<MemberInvitation>
     */
    private function query(): Builder
    {
        $modelClass = MorphModelResolver::resolve('member_invitation');

        return $modelClass::query();
    }
}
