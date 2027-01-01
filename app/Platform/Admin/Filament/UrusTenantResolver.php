<?php

declare(strict_types=1);

namespace App\Platform\Admin\Filament;

use AIArmada\Membership\Enums\MemberRole;
use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MembershipSubject;
use App\Features\Membership\Api\MembershipSubjectCatalog;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Organizations\Api\OrganizationAccess;
use App\Models\User;
use App\Platform\Admin\FilamentResourceRegistry;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\Arr;

final class UrusTenantResolver
{
    private const array TYPE_ORDER = [
        'institution' => 1,
        'person' => 2,
        'organization' => 3,
        'event' => 4,
        'reference' => 5,
    ];

    /**
     * @var array<string, list<UrusTenant>>
     */
    private array $tenantsByAccount = [];

    /**
     * @var array<string, array<string, array<string, bool>>>
     */
    private array $rolesByAccount = [];

    /**
     * @var array<string, bool>
     */
    private array $canAccessCache = [];

    /**
     * @var array<string, bool>
     */
    private array $existsCache = [];

    public function __construct(
        private readonly MembershipSubjectCatalog $subjects,
        private readonly MembershipDirectory $memberships,
        private readonly OrganizationAccess $organizations,
    ) {}

    /**
     * @return list<UrusTenant>
     */
    public function forUser(User $user): array
    {
        $accountId = $user->actorId();

        if (array_key_exists($accountId, $this->tenantsByAccount)) {
            return $this->tenantsByAccount[$accountId];
        }

        $roles = $this->validRolesByAccount($accountId);

        if ($roles === []) {
            return $this->tenantsByAccount[$accountId] = [];
        }

        $tenants = [];

        foreach ($this->subjects->allForAccount($accountId) as $subject) {
            if (! ($roles[$subject->type->value][$subject->id] ?? false)) {
                continue;
            }

            $tenants[] = UrusTenant::forSubject($subject->type, $subject->id, $subject->label);
        }

        usort($tenants, $this->compare(...));

        return $this->tenantsByAccount[$accountId] = $tenants;
    }

    public function find(string $routeKey): ?UrusTenant
    {
        $parsed = UrusTenant::parseRouteKey($routeKey);

        if ($parsed === null) {
            return null;
        }

        return $this->findBySubject($parsed['type'], $parsed['id']);
    }

    public function findBySubject(MemberSubjectType $type, string $subjectId): ?UrusTenant
    {
        $subject = $this->subjects->find($type, $subjectId);

        if (! $subject instanceof MembershipSubject) {
            return null;
        }

        $this->existsCache[$type->value.'|'.$subjectId] = true;

        return UrusTenant::forSubject($type, $subjectId, $subject->label);
    }

    public function resolveForUser(User $user, string $routeKey): ?UrusTenant
    {
        $tenant = $this->find($routeKey);

        if (! $tenant instanceof UrusTenant) {
            return null;
        }

        return $this->canAccess($user, $tenant) ? $tenant : null;
    }

    public function canAccess(User $user, UrusTenant $tenant): bool
    {
        $accountId = $user->actorId();
        $cacheKey = $accountId.'|'.$tenant->getKey();

        if (array_key_exists($cacheKey, $this->canAccessCache)) {
            return $this->canAccessCache[$cacheKey];
        }

        $type = $tenant->subjectType();
        $subjectId = $tenant->subjectId();
        $roles = $this->validRolesByAccount($accountId);

        if (! ($roles[$type->value][$subjectId] ?? false)) {
            return $this->canAccessCache[$cacheKey] = false;
        }

        if (! $this->exists($type, $subjectId)) {
            return $this->canAccessCache[$cacheKey] = false;
        }

        if ($type === MemberSubjectType::Organization
            && ! $this->organizations->can($accountId, $subjectId, 'organization.view')) {
            return $this->canAccessCache[$cacheKey] = false;
        }

        return $this->canAccessCache[$cacheKey] = true;
    }

    public function defaultForUser(User $user, ?Panel $panel = null): ?UrusTenant
    {
        $panel ??= Filament::getCurrentOrDefaultPanel();

        if ($panel?->getId() !== FilamentResourceRegistry::PANEL_URUS) {
            return null;
        }

        return Arr::first($this->forUser($user));
    }

    public function isUrusPanel(?Panel $panel = null): bool
    {
        $panel ??= Filament::getCurrentOrDefaultPanel();

        return $panel?->getId() === FilamentResourceRegistry::PANEL_URUS;
    }

    public function clearCaches(): void
    {
        $this->tenantsByAccount = [];
        $this->rolesByAccount = [];
        $this->canAccessCache = [];
        $this->existsCache = [];
    }

    /**
     * @return array<string, array<string, bool>>
     */
    private function validRolesByAccount(string $accountId): array
    {
        if (array_key_exists($accountId, $this->rolesByAccount)) {
            return $this->rolesByAccount[$accountId];
        }

        $roles = [];

        foreach ($this->memberships->membershipsFor($accountId) as $membership) {
            if (! MemberRole::fromSpatieRoleName($membership->role) instanceof MemberRole) {
                continue;
            }

            $roles[$membership->subjectType->value][$membership->subjectId] = true;
        }

        return $this->rolesByAccount[$accountId] = $roles;
    }

    private function exists(MemberSubjectType $type, string $subjectId): bool
    {
        $key = $type->value.'|'.$subjectId;

        return $this->existsCache[$key] ??= $this->subjects->exists($type, $subjectId);
    }

    private function compare(UrusTenant $left, UrusTenant $right): int
    {
        $leftOrder = self::TYPE_ORDER[$left->subjectType()->value];
        $rightOrder = self::TYPE_ORDER[$right->subjectType()->value];

        return $leftOrder <=> $rightOrder
            ?: strcasecmp($left->getFilamentName(), $right->getFilamentName())
            ?: strcmp($left->getKey(), $right->getKey());
    }
}
