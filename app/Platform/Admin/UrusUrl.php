<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use AIArmada\Organizations\Models\Organization;
use App\Features\Events\Models\Event;
use App\Features\Events\Support\UrusEventVisibility;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Models\User;
use App\Platform\Admin\Filament\UrusTenant;
use App\Platform\Admin\Filament\UrusTenantContext;
use App\Platform\Admin\Filament\UrusTenantResolver;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final readonly class UrusUrl
{
    public function __construct(
        private UrusTenantResolver $tenants,
    ) {}

    public function current(): ?UrusTenant
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof UrusTenant ? $tenant : null;
    }

    public function tenant(UrusTenant $tenant, string $path = ''): string
    {
        $panel = $this->panel();

        $base = $panel->getUrl($tenant) ?? throw new \LogicException('The urus workspace URL could not be generated.');
        $path = trim($path, '/');

        return $path === '' ? $base : Str::finish($base, '/').$path;
    }

    public function routeFor(MemberSubjectType $type, string $subjectId, string $path = ''): string
    {
        return $this->tenant(UrusTenant::forSubject($type, $subjectId, ''), $path);
    }

    public function subject(MemberSubjectType $type, string $subjectId, string $path = ''): ?string
    {
        $tenant = $this->tenants->findBySubject($type, $subjectId);

        return $tenant instanceof UrusTenant ? $this->tenant($tenant, $path) : null;
    }

    public function dashboard(UrusTenant $tenant): ?string
    {
        return $this->pageUrl($tenant, EntryPoints\Filament\Pages\UrusDashboard::class);
    }

    /**
     * @param  class-string<resource>  $resourceClass
     * @param  array<string, mixed>  $parameters
     */
    public function resourceUrl(UrusTenant $tenant, string $resourceClass, string $page, array $parameters = []): ?string
    {
        if (! is_subclass_of($resourceClass, Resource::class)) {
            return null;
        }

        return $resourceClass::getUrl($page, $parameters, panel: FilamentResourceRegistry::PANEL_URUS, tenant: $tenant);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function pageUrl(UrusTenant $tenant, string $pageClass, array $parameters = []): ?string
    {
        if (! is_subclass_of($pageClass, Page::class)) {
            return null;
        }

        return $pageClass::getUrl($parameters, panel: FilamentResourceRegistry::PANEL_URUS, tenant: $tenant);
    }

    public function panelUrl(?UrusTenant $tenant = null): string
    {
        $panel = $this->panel();

        return $tenant instanceof UrusTenant
            ? (string) $panel->getUrl($tenant)
            : url($panel->getPath());
    }

    public function firstForUser(?User $user = null, ?MemberSubjectType $type = null): ?UrusTenant
    {
        $user ??= auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        foreach ($this->tenants->forUser($user) as $tenant) {
            if (! $type instanceof MemberSubjectType || $tenant->subjectType() === $type) {
                return $tenant;
            }
        }

        return null;
    }

    public function firstForUserAndType(?User $user, MemberSubjectType $type): ?UrusTenant
    {
        return $this->firstForUser($user, $type);
    }

    public function forSubjectId(MemberSubjectType $type, string $subjectId, ?User $user = null): ?UrusTenant
    {
        $user ??= auth()->user();

        if (! $user instanceof User || ! Str::isUuid($subjectId)) {
            return null;
        }

        return $this->tenants->resolveForUser(
            $user,
            UrusTenant::routeKey($type, $subjectId),
        );
    }

    /**
     * @param  list<MemberSubjectType>  $types
     */
    public function firstTenantWithPermission(?User $user, string $permission, array $types): ?UrusTenant
    {
        $user ??= auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        $permissions = app(\App\Features\Membership\Api\MemberPermissions::class);

        foreach ($this->tenants->forUser($user) as $tenant) {
            if (! in_array($tenant->subjectType(), $types, true)) {
                continue;
            }

            if ($permissions->canSubject($user, $permission, $tenant->subjectType(), $tenant->subjectId())) {
                return $tenant;
            }
        }

        return null;
    }

    public function tenantCanCreateEvent(?User $user): ?UrusTenant
    {
        $user ??= auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        $permissions = app(\App\Features\Membership\Api\MemberPermissions::class);
        $organizations = app(\App\Features\Organizations\Api\OrganizationAccess::class);

        foreach ($this->tenants->forUser($user) as $tenant) {
            $allowed = match ($tenant->subjectType()) {
                MemberSubjectType::Institution => $permissions->canSubject($user, 'event.create', $tenant->subjectType(), $tenant->subjectId()),
                MemberSubjectType::Person => $permissions->canSubject($user, 'event.update', $tenant->subjectType(), $tenant->subjectId()),
                MemberSubjectType::Organization => $organizations->canCreateEvent((string) $user->getKey(), $tenant->subjectId()),
                MemberSubjectType::Event,
                MemberSubjectType::Reference => false,
            };

            if ($allowed) {
                return $tenant;
            }
        }

        return null;
    }

    public function forModel(Model $model, ?User $user = null): ?UrusTenant
    {
        $user ??= auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        $type = match (true) {
            $model instanceof Institution => MemberSubjectType::Institution,
            $model instanceof Person => MemberSubjectType::Person,
            $model instanceof Reference => MemberSubjectType::Reference,
            $model instanceof Organization => MemberSubjectType::Organization,
            default => null,
        };

        if ($type instanceof MemberSubjectType) {
            return $this->tenants->resolveForUser(
                $user,
                UrusTenant::routeKey($type, (string) $model->getKey()),
            );
        }

        if ($model instanceof Event) {
            return $this->forEvent($model, $user);
        }

        return null;
    }

    public function forEvent(Event $event, ?User $user = null, ?string $permission = null): ?UrusTenant
    {
        $user ??= auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        $context = app(UrusTenantContext::class);

        foreach ($this->tenants->forUser($user) as $tenant) {
            if (! UrusEventVisibility::eventIsInSelectedWorkspace($event, $tenant)) {
                continue;
            }

            if ($permission !== null
                && (! $context->canAccessFor($user, $tenant)
                    || ! $context->canForActor($user, $tenant->subjectType(), $tenant->subjectId(), $permission))) {
                continue;
            }

            return $tenant;
        }

        return null;
    }

    public function forEventEdit(Event $event, ?User $user = null): ?UrusTenant
    {
        $user ??= auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        foreach ($this->tenants->forUser($user) as $tenant) {
            if (UrusEventVisibility::eventAllowsUser(
                $event,
                $user,
                'event.update',
                includePersonSubject: false,
                tenant: $tenant,
            )) {
                return $tenant;
            }
        }

        return null;
    }

    public function forEventId(string $eventId, ?User $user = null): ?UrusTenant
    {
        if (! Str::isUuid($eventId)) {
            return null;
        }

        $event = Event::query()
            ->withoutGlobalScope(UrusEventVisibility::EVENT_SCOPE)
            ->whereKey($eventId)
            ->first();

        return $event instanceof Event ? $this->forEvent($event, $user) : null;
    }

    public function rootOr(?UrusTenant $tenant = null): string
    {
        if ($tenant instanceof UrusTenant) {
            return $this->panelUrl($tenant);
        }

        $panel = $this->panel();

        return route($panel->generateRouteName('tenant'));
    }

    private function panel(): Panel
    {
        $panel = Filament::getPanel(FilamentResourceRegistry::PANEL_URUS);

        if (! $panel instanceof Panel) {
            throw new \LogicException('The urus panel must be registered.');
        }

        return $panel;
    }
}
