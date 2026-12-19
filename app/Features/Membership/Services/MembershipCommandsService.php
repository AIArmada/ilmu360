<?php

declare(strict_types=1);

namespace App\Features\Membership\Services;

use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Actions\ChangeMemberRoleAction;
use AIArmada\Membership\Actions\RemoveMemberAction;
use AIArmada\Membership\Actions\TransferOwnershipAction;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Membership\Api\MembershipAuthorization;
use App\Features\Membership\Api\MembershipCommands;
use App\Features\Membership\Api\MemberSubjectType;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Membership command adapter over the canonical package actions.
 *
 * Package lifecycle actions remain canonical external writers for the member
 * pivots. Invitation lifecycle writes live in MembershipInvitations.
 */
final readonly class MembershipCommandsService implements MembershipCommands
{
    public function __construct(
        private AddMemberAction $addMember,
        private ChangeMemberRoleAction $changeMemberRole,
        private RemoveMemberAction $removeMember,
        private TransferOwnershipAction $transferOwnership,
        private MembershipAuthorization $authorization,
    ) {}

    public function assignOwner(
        MemberSubjectType $subjectType,
        string $subjectId,
        string $accountId,
    ): void {
        $this->addMember->bootstrapOwner(
            $this->subject($subjectType, $subjectId),
            $this->account($accountId),
        );
    }

    public function addMember(
        MemberSubjectType $subjectType,
        string $subjectId,
        string $accountId,
        string $role,
    ): void {
        $this->addMember->handle(
            $this->subject($subjectType, $subjectId),
            $this->account($accountId),
            MemberRole::from($role),
        );
    }

    public function changeMemberRole(
        MemberSubjectType $subjectType,
        string $subjectId,
        string $accountId,
        string $role,
    ): void {
        $this->changeMemberRole->handle(
            $this->subject($subjectType, $subjectId),
            $this->account($accountId),
            MemberRole::from($role),
        );
    }

    public function removeMember(
        MemberSubjectType $subjectType,
        string $subjectId,
        string $accountId,
    ): void {
        $this->removeMember->handle(
            $this->subject($subjectType, $subjectId),
            $this->account($accountId),
        );
    }

    public function transferPersonOwnership(
        string $personId,
        string $actorId,
        string $newOwnerId,
    ): void {
        $person = $this->subject(MemberSubjectType::Person, $personId);
        $actor = $this->account($actorId);
        $newOwner = $this->account($newOwnerId);

        if (! $this->authorization->can($actorId, 'person.transfer-ownership', MemberSubjectType::Person, $personId)) {
            throw new AuthorizationException('Only the current speaker owner can transfer ownership.');
        }

        $this->transferOwnership->handle($person, $actor, $newOwner);
    }

    private function subject(MemberSubjectType $subjectType, string $subjectId): Model
    {
        $modelClass = MorphModelResolver::resolve($subjectType->value);

        if (! Str::isUuid($subjectId)) {
            throw (new ModelNotFoundException)->setModel($modelClass, [$subjectId]);
        }

        return $modelClass::query()->findOrFail($subjectId);
    }

    private function account(string $accountId): Model
    {
        $modelClass = MorphModelResolver::resolve('user');

        if (! Str::isUuid($accountId)) {
            throw (new ModelNotFoundException)->setModel($modelClass, [$accountId]);
        }

        return $modelClass::query()->findOrFail($accountId);
    }
}
