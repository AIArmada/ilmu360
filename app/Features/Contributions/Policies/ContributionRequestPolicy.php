<?php

declare(strict_types=1);

namespace App\Features\Contributions\Policies;

use AIArmada\Organizations\Models\Organization;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Models\Event;
use App\Features\Events\Support\UrusEventVisibility;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Models\User;
use App\Platform\Admin\Filament\UrusTenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ContributionRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, ContributionRequest $request): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            if (! $this->inSelectedWorkspace($user, $request)) {
                return false;
            }

            if ((string) $request->proposer_id === (string) $user->getKey()
                || (string) $request->reviewer_id === (string) $user->getKey()) {
                return true;
            }

            return $this->review($user, $request);
        }

        if ($user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        if ((string) $request->proposer_id === (string) $user->getKey()
            || (string) $request->reviewer_id === (string) $user->getKey()) {
            return true;
        }

        return $this->review($user, $request);
    }

    public function review(User $user, ContributionRequest $request): bool
    {
        $isUrus = UrusEventVisibility::isUrusPanel();

        if ($isUrus && ! $this->inSelectedWorkspace($user, $request)) {
            return false;
        }

        if ($request->type === ContributionRequestType::Update
            && (string) $request->proposer_id === (string) $user->getKey()) {
            return false;
        }

        if (! $isUrus && $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator'])) {
            return true;
        }

        if ($request->type === ContributionRequestType::Create) {
            return false;
        }

        $entity = $request->entity;

        if (! $entity instanceof Model || ! $user->can('update', $entity)) {
            return false;
        }

        return ! $entity instanceof Event || $user->can('publishChange', $entity);
    }

    public function delete(User $user, ContributionRequest $request): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            return false;
        }

        return $user->hasAnyGlobalRole(['super_admin']);
    }

    public function deleteAny(User $user): bool
    {
        if (UrusEventVisibility::isUrusPanel()) {
            return false;
        }

        return $user->hasAnyGlobalRole(['super_admin']);
    }

    private function inSelectedWorkspace(User $user, ContributionRequest $request): bool
    {
        $context = app(UrusTenantContext::class);
        $tenant = $context->tenant();

        if (! $tenant instanceof \App\Platform\Admin\Filament\UrusTenant || ! $context->canAccessFor($user, $tenant)) {
            return false;
        }

        $entityType = (string) $request->getAttribute('entity_type');
        $entityId = (string) $request->getAttribute('entity_id');

        if ($entityType === '' || ! Str::isUuid($entityId)) {
            return false;
        }

        $eventType = (new Event)->getMorphClass();

        if ($entityType === $eventType) {
            $event = $request->relationLoaded('entity')
                ? $request->getRelation('entity')
                : Event::query()
                    ->withoutGlobalScope(UrusEventVisibility::EVENT_SCOPE)
                    ->whereKey($entityId)
                    ->first();

            return $event instanceof Event
                && (string) $event->getKey() === $entityId
                && UrusEventVisibility::eventIsInSelectedWorkspace($event, $tenant);
        }

        return match ($tenant->subjectType()) {
            MemberSubjectType::Institution => $entityType === (new Institution)->getMorphClass()
                && $entityId === $tenant->subjectId(),
            MemberSubjectType::Person => $entityType === (new Person)->getMorphClass()
                && $entityId === $tenant->subjectId(),
            MemberSubjectType::Organization => $entityType === (new Organization)->getMorphClass()
                && $entityId === $tenant->subjectId(),
            MemberSubjectType::Reference => $entityType === (new Reference)->getMorphClass()
                && $entityId === $tenant->subjectId(),
            MemberSubjectType::Event => false,
        };
    }
}
