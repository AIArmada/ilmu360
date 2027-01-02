<?php

namespace App\Features\Membership\Integrations;

use AIArmada\Membership\Contracts\MembershipHook;
use AIArmada\Membership\Data\MembershipIdentity;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\Api\PublicSubmissionLockSweeper;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Platform\Admin\Filament\UrusTenantContext;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

readonly class AppMembershipHook implements MembershipHook
{
    public function __construct(
        private PublicSubmissionLockSweeper $publicSubmissionLockService,
    ) {}

    public function onMemberAdded(MembershipIdentity $subject, MembershipIdentity $user, string $role): void
    {
        app(UrusTenantContext::class)->clearMemo();

        $subject = $this->resolve($subject);
        $user = $this->resolve($user);
        if (! $subject instanceof Model || ! $user instanceof Model) {
            return;
        }

        $role = MemberRole::from($role);
        $this->recordMemberSyncAudit($subject);
        $this->recordMemberRoleAudit($subject, $user, null, $role);
        $this->syncSubmissionLock($subject);
    }

    public function onMemberRemoved(MembershipIdentity $subject, MembershipIdentity $user, ?string $previousRole): void
    {
        app(UrusTenantContext::class)->clearMemo();

        $subject = $this->resolve($subject);
        if (! $subject instanceof Model) {
            return;
        }

        $this->syncSubmissionLock($subject);
    }

    public function onMemberRoleChanged(MembershipIdentity $subject, MembershipIdentity $user, string $oldRole, string $newRole): void
    {
        app(UrusTenantContext::class)->clearMemo();

        $subject = $this->resolve($subject);
        $user = $this->resolve($user);
        if (! $subject instanceof Model || ! $user instanceof Model) {
            return;
        }

        $oldRole = MemberRole::from($oldRole);
        $newRole = MemberRole::from($newRole);
        $this->recordMemberRoleAudit($subject, $user, $oldRole, $newRole);

        $this->syncSubmissionLock($subject);
    }

    private function resolve(MembershipIdentity $identity): ?Model
    {
        if (! Str::isUuid($identity->id)) {
            return null;
        }

        $model = MorphModelResolver::resolve($identity->type);

        return $model::query()->find($identity->id);
    }

    private function recordMemberRoleAudit(Model $subject, Model $user, ?MemberRole $oldRole, MemberRole $newRole): void
    {
        if (! method_exists($subject, 'recordCustomAudit')) {
            return;
        }

        $subject->recordCustomAudit(
            'member_role_changed',
            ['member_role' => ['user_id' => $user->getKey(), 'role' => $oldRole?->spatieRoleName()]],
            ['member_role' => ['user_id' => $user->getKey(), 'role' => $newRole->spatieRoleName()]],
        );
    }

    private function recordMemberSyncAudit(Model $subject): void
    {
        if (! method_exists($subject, 'recordCustomAudit') || ! method_exists($subject, 'members')) {
            return;
        }

        /** @var Collection<int, Model> $members */
        $members = $subject->members()->get();

        $subject->recordCustomAudit('sync', [], [
            'members' => $members->map(fn (Model $member): array => [
                'id' => $member->getKey(),
                'name' => $member->getAttribute('name'),
                'role' => $member->getRelationValue('pivot')?->getAttribute('role'),
            ])->values()->all(),
        ]);
    }

    private function syncSubmissionLock(Model $subject): void
    {
        if (! $subject->exists) {
            return;
        }

        match ($subject::class) {
            Institution::class => $this->publicSubmissionLockService->ensureInstitutionUnlockedIfIneligible((string) $subject->getKey()),
            Person::class => $this->publicSubmissionLockService->ensurePersonUnlockedIfIneligible((string) $subject->getKey()),
            default => null,
        };
    }
}
