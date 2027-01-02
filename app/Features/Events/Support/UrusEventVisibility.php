<?php

declare(strict_types=1);

namespace App\Features\Events\Support;

use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Governance\Models\EventSubmission as PackageEventSubmission;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Organizations\Models\Organization;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Api\InstitutionLookup;
use App\Features\Membership\Api\MemberPermissions;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Api\PersonLookup;
use App\Models\User;
use App\Platform\Admin\Filament\UrusTenant;
use App\Platform\Admin\Filament\UrusTenantContext;
use App\Platform\Admin\FilamentResourceRegistry;
use App\Shared\Auth\AccountActor;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class UrusEventVisibility
{
    public const string EVENT_SCOPE = 'urus_member_visibility';

    public const string APPROVAL_REQUEST_SCOPE = 'urus_reviewer_visibility';

    public const string CHILD_SCOPE = 'urus_event_child_visibility';

    public static function isUrusPanel(): bool
    {
        return Filament::getCurrentPanel()?->getId() === FilamentResourceRegistry::PANEL_URUS;
    }

    public static function isGlobalEventAdmin(User $user): bool
    {
        return $user->hasAnyGlobalRole(['super_admin', 'admin', 'moderator']);
    }

    public static function isDirectEventWorkspace(?UrusTenant $tenant = null): bool
    {
        if (! self::isUrusPanel()) {
            return false;
        }

        $tenant ??= self::tenant();

        return $tenant instanceof UrusTenant && $tenant->subjectType() === MemberSubjectType::Event;
    }

    public static function canUseBulkEventActions(): bool
    {
        if (! self::isUrusPanel()) {
            return true;
        }

        $user = auth()->user();

        return $user instanceof User && self::selectedPermission($user, 'event.update');
    }

    /**
     * @return Builder<Event>
     */
    public static function applyGlobalScope(Builder $query): Builder
    {
        if (! self::isUrusPanel()) {
            return $query;
        }

        $tenant = self::tenant();
        $actor = auth()->user();

        if (! $tenant instanceof UrusTenant || ! $actor instanceof User || ! app(UrusTenantContext::class)->canAccessFor($actor, $tenant)) {
            return $query->whereRaw('1 = 0');
        }

        $creatingId = app(EventCreationWriteContext::class)->eventIdFor($actor, (string) $tenant->getKey());

        if ($creatingId === null) {
            return self::applySelectedTenant($query, $tenant);
        }

        return $query->where(static function (Builder $workspace) use ($tenant, $creatingId): void {
            self::applySelectedTenant($workspace, $tenant)->orWhere($workspace->getModel()->getQualifiedKeyName(), $creatingId);
        });
    }

    /**
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    public static function applyToEventQuery(Builder $query, ?AccountActor $user = null, ?UrusTenant $tenant = null): Builder
    {
        $tenant ??= self::tenant();

        if (! $tenant instanceof UrusTenant) {
            return $query->whereRaw('1 = 0');
        }

        $user ??= auth()->user();

        if (! $user instanceof User || ! app(UrusTenantContext::class)->canAccessFor($user, $tenant)) {
            return $query->whereRaw('1 = 0');
        }

        return self::applySelectedTenant($query, $tenant);
    }

    /**
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    private static function applySelectedTenant(Builder $query, UrusTenant $tenant): Builder
    {
        $eventTable = (new Event)->getTable();
        $institutionMorphType = app(InstitutionLookup::class)->institutionMorphType();
        $personMorphType = app(PersonLookup::class)->personMorphType();
        $organizationMorphType = (new Organization)->getMorphClass();

        return match ($tenant->subjectType()) {
            MemberSubjectType::Institution => $query->where(static function (Builder $scoped) use ($eventTable, $tenant, $institutionMorphType): void {
                $scoped->where("{$eventTable}.institution_id", $tenant->subjectId())
                    ->orWhereHas('involvements', static function (Builder $involvement) use ($tenant, $institutionMorphType): void {
                        $involvement->where('role_code', 'organizer')
                            ->where('is_primary', true)
                            ->where('involveable_type', $institutionMorphType)
                            ->where('involveable_id', $tenant->subjectId());
                    });
            }),
            MemberSubjectType::Person => $query->where(static function (Builder $scoped) use ($tenant, $personMorphType): void {
                $scoped->whereHas('persons', static function (Builder $person) use ($tenant): void {
                    $person->where('persons.id', $tenant->subjectId());
                })->orWhereHas('involvements', static function (Builder $involvement) use ($tenant, $personMorphType): void {
                    $involvement->where('role_code', 'organizer')
                        ->where('is_primary', true)
                        ->where('involveable_type', $personMorphType)
                        ->where('involveable_id', $tenant->subjectId());
                });
            }),
            MemberSubjectType::Organization => $query
                ->where("{$eventTable}.owner_type", $organizationMorphType)
                ->where("{$eventTable}.owner_id", $tenant->subjectId()),
            MemberSubjectType::Event => $query->where("{$eventTable}.id", $tenant->subjectId()),
            MemberSubjectType::Reference => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function applyChildScope(Builder $query): Builder
    {
        if (! self::isUrusPanel()) {
            return $query;
        }

        return $query->whereHas('event');
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function applyApprovalRequestScope(Builder $query): Builder
    {
        if (! self::isUrusPanel()) {
            return $query;
        }

        $tenant = self::tenant();
        $user = auth()->user();

        if (! $tenant instanceof UrusTenant
            || ! $user instanceof User
            || ! app(UrusTenantContext::class)->canAccessTenant($tenant)) {
            return $query->whereRaw('1 = 0');
        }

        if (! self::hasAnyScopedApprovePermission($user)) {
            return $query->whereRaw('1 = 0');
        }

        $submissionClass = ModelResolver::submissionClass();
        $morphType = (new $submissionClass)->getMorphClass();

        return $query
            ->where('approvable_type', $morphType)
            ->whereHasMorph('approvable', [$submissionClass], static function (Builder $submissionQuery): void {
                $submissionQuery->whereHas('event');
            });
    }

    public static function eventIsInSelectedWorkspace(Event $event, ?UrusTenant $tenant = null): bool
    {
        $tenant ??= self::tenant();

        if (! $tenant instanceof UrusTenant) {
            return false;
        }

        return match ($tenant->subjectType()) {
            MemberSubjectType::Institution => (string) $event->getAttribute('institution_id') === $tenant->subjectId()
                || self::hasOrganizer($event, app(InstitutionLookup::class)->institutionMorphType(), $tenant->subjectId()),
            MemberSubjectType::Person => self::hasOrganizer($event, app(PersonLookup::class)->personMorphType(), $tenant->subjectId())
                || self::hasListedSpeaker($event, $tenant->subjectId()),
            MemberSubjectType::Organization => (string) $event->getAttribute('owner_type') === (new Organization)->getMorphClass()
                && (string) $event->getAttribute('owner_id') === $tenant->subjectId(),
            MemberSubjectType::Event => (string) $event->getKey() === $tenant->subjectId(),
            MemberSubjectType::Reference => false,
        };
    }

    public static function eventAllowsUser(
        Event $event,
        AccountActor $user,
        string $permission,
        bool $includeEventScope = true,
        bool $includePersonSubject = true,
        ?UrusTenant $tenant = null,
    ): bool {
        if (! $user instanceof User) {
            return false;
        }

        $tenant ??= self::tenant();

        if (! $tenant instanceof UrusTenant) {
            return false;
        }

        if (! self::selectedPermission($user, $permission, $tenant) || ! self::eventIsInSelectedWorkspace($event, $tenant)) {
            return false;
        }

        if ($tenant->subjectType() === MemberSubjectType::Event) {
            return $includeEventScope;
        }

        if ($tenant->subjectType() === MemberSubjectType::Person) {
            if (self::hasOrganizer($event, app(PersonLookup::class)->personMorphType(), $tenant->subjectId())) {
                return true;
            }

            return $includePersonSubject;
        }

        return true;
    }

    private static function hasOrganizer(Event $event, string $morphType, string $subjectId): bool
    {
        if ($event->relationLoaded('primaryOrganizerInvolvement')) {
            $involvement = $event->getRelation('primaryOrganizerInvolvement');

            return $involvement instanceof Model
                && (string) $involvement->getAttribute('involveable_type') === $morphType
                && (string) $involvement->getAttribute('involveable_id') === $subjectId;
        }

        if ($event->relationLoaded('involvements')) {
            return $event->getRelation('involvements')->contains(
                static fn (Model $involvement): bool => (string) $involvement->getAttribute('role_code') === 'organizer'
                    && (bool) $involvement->getAttribute('is_primary')
                    && (string) $involvement->getAttribute('involveable_type') === $morphType
                    && (string) $involvement->getAttribute('involveable_id') === $subjectId,
            );
        }

        return $event->involvements()
            ->where('role_code', 'organizer')
            ->where('is_primary', true)
            ->where('involveable_type', $morphType)
            ->where('involveable_id', $subjectId)
            ->exists();
    }

    private static function hasListedSpeaker(Event $event, string $subjectId): bool
    {
        if ($event->relationLoaded('persons')) {
            return $event->getRelation('persons')->contains(
                static fn (Model $person): bool => (string) $person->getKey() === $subjectId,
            );
        }

        return $event->persons()->where('persons.id', $subjectId)->exists();
    }

    private static function selectedPermission(User $user, string $permission, ?UrusTenant $tenant = null): bool
    {
        $tenant ??= self::tenant();

        if (! $tenant instanceof UrusTenant) {
            return false;
        }

        $context = app(UrusTenantContext::class);

        return $context->canAccessFor($user, $tenant)
            && $context->canForActor($user, $tenant->subjectType(), $tenant->subjectId(), $permission);
    }

    public static function hasAnyScopedViewPermission(User $user): bool
    {
        if (self::isUrusPanel()) {
            $type = self::tenant()?->subjectType();

            if ($type === MemberSubjectType::Reference) {
                return false;
            }

            return $type instanceof MemberSubjectType && self::selectedPermission($user, 'event.view');
        }

        $permissions = app(MemberPermissions::class);

        return $permissions->hasAnyEventPermission($user, 'event.view')
            || $permissions->hasAnyInstitutionPermission($user, 'event.view')
            || $permissions->hasAnyPersonPermission($user, 'event.view')
            || $permissions->hasAnyOrganizationPermission($user, 'event.view');
    }

    public static function hasAnyScopedApprovePermission(User $user): bool
    {
        if (self::isUrusPanel()) {
            $type = self::tenant()?->subjectType();

            if (! in_array($type, [
                MemberSubjectType::Institution,
                MemberSubjectType::Person,
                MemberSubjectType::Organization,
            ], true)) {
                return false;
            }

            return self::selectedPermission($user, 'event.approve');
        }

        $permissions = app(MemberPermissions::class);

        return $permissions->hasAnyInstitutionPermission($user, 'event.approve')
            || $permissions->hasAnyPersonPermission($user, 'event.approve')
            || $permissions->hasAnyOrganizationPermission($user, 'event.approve');
    }

    public static function hasAnyScopedUpdatePermission(User $user): bool
    {
        if (self::isUrusPanel()) {
            $type = self::tenant()?->subjectType();

            if ($type === MemberSubjectType::Reference) {
                return false;
            }

            return $type instanceof MemberSubjectType && self::selectedPermission($user, 'event.update');
        }

        $permissions = app(MemberPermissions::class);

        return $permissions->hasAnyEventPermission($user, 'event.update')
            || $permissions->hasAnyInstitutionPermission($user, 'event.update')
            || $permissions->hasAnyPersonPermission($user, 'event.update')
            || $permissions->hasAnyOrganizationPermission($user, 'event.update');
    }

    public static function canViewEvent(User $user, Event $event): bool
    {
        if (self::isUrusPanel()) {
            return self::eventAllowsUser($event, $user, 'event.view');
        }

        if (self::isGlobalEventAdmin($user)) {
            return true;
        }

        return $event->userHasScopedEventPermission($user, 'event.view');
    }

    public static function canManageEvent(User $user, Event $event): bool
    {
        if (self::isUrusPanel()) {
            return Gate::forUser($user)->allows('publishChange', $event);
        }

        if (self::isGlobalEventAdmin($user)) {
            return true;
        }

        return Gate::forUser($user)->allows('publishChange', $event);
    }

    public static function resolveEventForSubject(Model $subject): ?Event
    {
        if ($subject instanceof Event) {
            return $subject;
        }

        if ($subject->exists && $subject->isDirty('event_id')) {
            return null;
        }

        $eventId = $subject->getAttribute('event_id');

        if (is_string($eventId) && $eventId !== '') {
            $loadedEvent = $subject->relationLoaded('event') ? $subject->getRelation('event') : null;

            if ($loadedEvent instanceof Event && (string) $loadedEvent->getKey() === $eventId) {
                return $loadedEvent;
            }

            return Str::isUuid($eventId)
                ? Event::query()->withoutGlobalScope(self::EVENT_SCOPE)->find($eventId)
                : null;
        }

        if (method_exists($subject, 'registration')) {
            $registration = $subject->getRelationValue('registration');

            if ($registration instanceof Model) {
                $registrationEventId = $registration->getAttribute('event_id');

                if (is_string($registrationEventId) && $registrationEventId !== '') {
                    $event = Event::query()
                        ->withoutGlobalScope(self::EVENT_SCOPE)
                        ->whereKey($registrationEventId)
                        ->first();

                    if ($event instanceof Event) {
                        return $event;
                    }
                }
            }
        }

        return null;
    }

    public static function assertCanWriteChildModel(Model $model, string $operation): void
    {
        if (! self::isUrusPanel()) {
            return;
        }

        $user = auth()->user();

        if (! $user instanceof User) {
            throw new AuthorizationException(__('You are not authorized to modify this event.'));
        }

        $event = self::resolveEventForSubject($model);
        $tenant = self::tenant();

        if (! $event instanceof Event || ! $tenant instanceof UrusTenant || ! app(UrusTenantContext::class)->canAccessFor($user, $tenant)) {
            throw new AuthorizationException(__('You are not authorized to modify this event.'));
        }

        if (app(EventCreationWriteContext::class)->eventIdFor($user, (string) $tenant->getKey()) === (string) $event->getKey()) {
            return;
        }

        if (! self::eventIsInSelectedWorkspace($event)) {
            throw new AuthorizationException(__('You are not authorized to modify this event.'));
        }

        if ($operation !== 'delete'
            && self::isModerationWritableModel($model)
            && app(EventModerationWriteContext::class)->allows($user, $event)) {
            return;
        }

        if ($operation === 'delete') {
            if (! Gate::forUser($user)->allows('delete', $event)) {
                throw new AuthorizationException(__('You are not authorized to modify this event.'));
            }

            return;
        }

        if (! self::canManageEvent($user, $event)) {
            throw new AuthorizationException(__('You are not authorized to modify this event.'));
        }
    }

    private static function isModerationWritableModel(Model $model): bool
    {
        return $model instanceof PackageEventSubmission
            || $model instanceof EventOccurrence
            || $model instanceof EventSession;
    }

    /**
     * @return list<class-string<Model>>
     */
    public static function childEventModels(): array
    {
        return array_values(array_unique([
            ModelResolver::occurrenceClass(),
            ModelResolver::sessionClass(),
            ModelResolver::registrationClass(),
            ModelResolver::registrationParticipantClass(),
            ModelResolver::registrationQuestionClass(),
            ModelResolver::submissionClass(),
            ModelResolver::attendanceClass(),
            ModelResolver::changeLogClass(),
        ]));
    }

    private static function tenant(): ?UrusTenant
    {
        if (! self::isUrusPanel()) {
            return null;
        }

        $tenant = Filament::getTenant();

        return $tenant instanceof UrusTenant ? $tenant : null;
    }
}
