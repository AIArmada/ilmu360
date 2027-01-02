<?php

declare(strict_types=1);

namespace App\Platform\Admin\Filament;

use App\Features\Membership\Api\MemberPermissions;
use App\Features\Membership\Api\MemberSubjectType;
use App\Models\User;
use App\Platform\Admin\FilamentResourceRegistry;
use App\Shared\Auth\AccountActor;
use Filament\Facades\Filament;

final class UrusTenantContext
{
    /**
     * @var array<string, bool>
     */
    private array $permissionCache = [];

    /**
     * @var array<string, mixed>
     */
    private array $memo = [];

    public function __construct(
        private readonly UrusTenantResolver $resolver,
        private readonly MemberPermissions $permissions,
    ) {}

    public function isUrusPanel(): bool
    {
        return Filament::getCurrentPanel()?->getId() === FilamentResourceRegistry::PANEL_URUS;
    }

    public function tenant(): ?UrusTenant
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof UrusTenant ? $tenant : null;
    }

    public function hasTenant(): bool
    {
        return $this->tenant() instanceof UrusTenant;
    }

    public function selectedType(): ?MemberSubjectType
    {
        return $this->tenant()?->subjectType();
    }

    public function selectedId(): ?string
    {
        return $this->tenant()?->subjectId();
    }

    public function isSelected(MemberSubjectType $type, ?string $subjectId = null): bool
    {
        $tenant = $this->tenant();

        if (! $tenant instanceof UrusTenant || $tenant->subjectType() !== $type) {
            return false;
        }

        return $subjectId === null || $tenant->subjectId() === $subjectId;
    }

    public function actor(): ?AccountActor
    {
        $actor = auth()->user();

        return $actor instanceof AccountActor ? $actor : null;
    }

    public function canSelected(string $permission): bool
    {
        $tenant = $this->tenant();
        $actor = $this->actor();

        if (! $tenant instanceof UrusTenant || ! $actor instanceof AccountActor) {
            return false;
        }

        return $this->canForActor($actor, $tenant->subjectType(), $tenant->subjectId(), $permission);
    }

    public function canFor(MemberSubjectType $type, string $subjectId, string $permission): bool
    {
        $actor = $this->actor();

        if (! $actor instanceof AccountActor) {
            return false;
        }

        return $this->canForActor($actor, $type, $subjectId, $permission);
    }

    public function canForActor(
        AccountActor $actor,
        MemberSubjectType $type,
        string $subjectId,
        string $permission,
    ): bool {
        $key = $actor->actorId().'|'.$type->value.'|'.$subjectId.'|'.$permission;

        return $this->permissionCache[$key] ??= $this->permissions->canSubject(
            $actor,
            $permission,
            $type,
            $subjectId,
        );
    }

    public function canAccessTenant(?UrusTenant $tenant = null): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && $this->canAccessFor($actor, $tenant);
    }

    public function canAccessFor(User $actor, ?UrusTenant $tenant = null): bool
    {
        $tenant ??= $this->tenant();

        if (! $tenant instanceof UrusTenant) {
            return false;
        }

        return $this->resolver->canAccess($actor, $tenant);
    }

    /**
     * @template TValue
     *
     * @param  \Closure(): TValue  $callback
     * @return TValue
     */
    public function remember(string $key, \Closure $callback): mixed
    {
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $callback();
        }

        return $this->memo[$key];
    }

    public function clearMemo(): void
    {
        $this->permissionCache = [];
        $this->memo = [];
        $this->resolver->clearCaches();
    }
}
