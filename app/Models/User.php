<?php

namespace App\Models;

use AIArmada\Authz\Facades\Authz;
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Features\Interactions\Concerns\CanBookmark;
use AIArmada\Engagement\Features\Interactions\Concerns\CanFollow;
use AIArmada\Engagement\Features\Interactions\Concerns\CanRespond;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use App\Features\Communications\Api\AccountNotificationPreferences;
use App\Features\Communications\Api\NotificationTransport;
use App\Features\Communications\Api\PushDestinationManagement;
use App\Features\Communications\Api\PushDestinationSnapshot;
use App\Features\Feedback\Api\FeedbackActor;
use App\Features\GitHubIssues\Api\IntegrationFeedbackIdentity;
use App\Features\GitHubIssues\Api\IntegrationFeedbackUser;
use App\Features\Identity\Notifications\ResetPasswordNotification;
use App\Features\Identity\Notifications\VerifyEmailNotification;
use App\Features\Identity\Persistence\HasUserRestoration;
use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MemberSubjectType;
use App\Platform\Admin\Filament\UrusTenant;
use App\Platform\Admin\Filament\UrusTenantResolver;
use App\Platform\Admin\FilamentResourceRegistry;
use App\Platform\Auditing\AuditsModelChanges;
use App\Shared\Auth\AccountActor;
use App\Shared\Auth\ResourceOwner;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasDefaultTenant;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\DeletedModels\Models\Concerns\KeepsDeletedModels;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements AccountActor, AuditableContract, CanInteract, FeedbackActor, FilamentUser, HasDefaultTenant, HasLocalePreference, HasTenants, IntegrationFeedbackUser, MustVerifyEmailContract, ResourceOwner
{
    public function actorId(): string
    {
        return (string) $this->getKey();
    }

    public function actorType(): string
    {
        return $this->getMorphClass();
    }

    public function resourceOwnerType(): string
    {
        return $this->getMorphClass();
    }

    public function resourceOwnerId(): string
    {
        return (string) $this->getKey();
    }

    /** @use HasFactory<UserFactory> */
    use AuditsModelChanges, CanBookmark, CanRespond, HasApiTokens, HasFactory, HasRoles, HasUserRestoration, HasUuids, KeepsDeletedModels, MustVerifyEmail, TwoFactorAuthenticatable {
        HasUserRestoration::attributesToKeep insteadof KeepsDeletedModels;
        HasUserRestoration::afterRestoringModel insteadof KeepsDeletedModels;
        KeepsDeletedModels::attributesToKeep as protected deletedModelsAttributesToKeep;
    }

    use CanFollow {
        CanFollow::follow as traitFollow;
        CanFollow::unfollow as traitUnfollow;
        CanFollow::isFollowing as traitIsFollowing;
    }
    use Notifiable {
        Notifiable::routeNotificationFor as traitRouteNotificationFor;
    }

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $table = 'users';

    #[\Override]
    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'name',
        'email',
        'phone',
        'gender',
        'date_of_birth',
        'timezone',
        'current_team_id',
        'password',
    ];

    /**
     * @var list<string>
     */
    #[\Override]
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'immutable_datetime',
            'phone_verified_at' => 'immutable_datetime',
            'two_factor_confirmed_at' => 'immutable_datetime',
            'date_of_birth' => 'date',
            'password' => 'hashed',
        ];
    }

    public function canSubmitDirectoryFeedback(): bool
    {
        return ! $this->isDirectoryFeedbackBlocked();
    }

    public function canSubmitAppFeedback(): bool
    {
        return ! $this->isDirectoryFeedbackBlocked();
    }

    public function integrationFeedbackIdentity(): IntegrationFeedbackIdentity
    {
        return new IntegrationFeedbackIdentity(
            id: (string) $this->getKey(),
            name: (string) $this->name,
            isAdmin: $this->hasApplicationAdminAccess(),
            hasMemberMcpAccess: $this->hasMemberMcpAccess(),
        );
    }

    public function canSubmitIntegrationFeedback(): bool
    {
        return $this->canSubmitDirectoryFeedback();
    }

    public function isDirectoryFeedbackBlocked(): bool
    {
        return Authz::withScope(null, function (): bool {
            $permission = Permission::query()
                ->where('name', 'feedback.blocked')
                ->where('guard_name', $this->getDefaultGuardName())
                ->first();

            return $permission instanceof Permission && $this->hasDirectPermission($permission);
        }, $this);
    }

    public function directoryFeedbackBanMessage(): string
    {
        return __('Akaun anda tidak dibenarkan menghantar cadangan kemaskini, tuntutan keahlian, atau laporan buat masa ini.');
    }

    public function integrationFeedbackBanMessage(): string
    {
        return $this->directoryFeedbackBanMessage();
    }

    /**
     * @return MorphToMany<Role, $this, MorphPivot, 'pivot'>
     */
    public function globalRoles(): MorphToMany
    {
        $registrar = app(PermissionRegistrar::class);

        if (! $registrar->teams) {
            /** @var MorphToMany<Role, $this, MorphPivot, 'pivot'> $relation */
            $relation = $this->roles();

            return $relation;
        }

        $teamsKey = $registrar->teamsKey;
        $rolesTable = config('permission.table_names.roles', 'roles');
        /** @var class-string<Role> $roleModel */
        $roleModel = config('permission.models.role', Role::class);

        return $this->morphToMany(
            $roleModel,
            'model',
            config('permission.table_names.model_has_roles'),
            config('permission.column_names.model_morph_key'),
            $registrar->pivotRole,
        )
            ->withPivot($teamsKey)
            ->wherePivot($teamsKey)
            ->whereNull("{$rolesTable}.{$teamsKey}");
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function follow(mixed $subject, array $options = []): Follow
    {
        return OwnerContext::withOwner(null, fn (): Follow => $this->traitFollow($subject, $options));
    }

    public function unfollow(mixed $subject): void
    {
        OwnerContext::withOwner(null, fn () => $this->traitUnfollow($subject));
    }

    public function isFollowing(mixed $subject): bool
    {
        if (! $subject instanceof Model) {
            return false;
        }

        return OwnerContext::withOwner(null, fn (): bool => $this->traitIsFollowing($subject));
    }

    public function interactionDisplayName(): string
    {
        return (string) ($this->name ?? $this->email);
    }

    public function interactionNotificationRoute(?string $channel = null): mixed
    {
        return $channel === null ? $this->email : $this->routeNotificationFor($channel);
    }

    /**
     * @param  mixed  $driver
     * @param  mixed  $notification
     * @return mixed
     */
    public function routeNotificationFor($driver, $notification = null)
    {
        if ($driver === NotificationTransport::Inbox->value) {
            return (string) $this->getKey();
        }

        if ($driver === NotificationTransport::DigestMail->value) {
            return $this->routeNotificationForMail($notification instanceof Notification ? $notification : null);
        }

        if ($driver === NotificationTransport::Push->value) {
            return (string) $this->getKey();
        }

        return $this->traitRouteNotificationFor($driver, $notification);
    }

    public function preferredLocale(): string
    {
        return app(AccountNotificationPreferences::class)->preferredLocale((string) $this->getKey());
    }

    public function preferredTimezone(): string
    {
        $stored = $this->attributes['timezone'] ?? null;

        return app(AccountNotificationPreferences::class)->preferredTimezone(
            (string) $this->getKey(),
            is_string($stored) ? $stored : null,
        );
    }

    #[\Override]
    public function markEmailAsVerified(): bool
    {
        /** @var string|null $email */
        $email = $this->getEmailForVerification();

        if (! is_string($email) || trim($email) === '') {
            return false;
        }

        return $this->getConnection()->transaction(function () use ($email): bool {
            $current = static::query()->lockForUpdate()->find($this->getKey());

            if (! $current instanceof self || $current->getEmailForVerification() !== $email || $current->hasVerifiedEmail()) {
                return false;
            }

            if (! $current->forceFill(['email_verified_at' => $current->freshTimestamp()])->save()) {
                return false;
            }

            $this->setAttribute('email_verified_at', $current->getAttribute('email_verified_at'));
            $this->syncOriginalAttribute('email_verified_at');

            return true;
        });
    }

    #[\Override]
    public function sendEmailVerificationNotification(): void
    {
        if (! is_string($this->email) || trim($this->email) === '') {
            return;
        }

        $this->notify(new VerifyEmailNotification);
    }

    #[\Override]
    public function sendPasswordResetNotification($token): void
    {
        if (! is_string($this->email) || trim($this->email) === '') {
            return;
        }

        $this->notify(new ResetPasswordNotification((string) $token));
    }

    /**
     * @return array<int, string>|string|null
     */
    public function routeNotificationForMail(?Notification $notification = null): array|string|null
    {
        return $this->email;
    }

    /** @return list<PushDestinationSnapshot> */
    public function routeNotificationForPush(?Notification $notification = null): array
    {
        return app(PushDestinationManagement::class)->forNotification((string) $this->getKey());
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if ($panel->getId() === FilamentResourceRegistry::PANEL_URUS) {
            return $this->hasUrusPanelAccess();
        }

        if ($panel->getId() === FilamentResourceRegistry::PANEL_ADMIN) {
            return $this->hasApplicationAdminAccess();
        }

        return false;
    }

    public function getTenants(Panel $panel): array
    {
        if ($panel->getId() !== FilamentResourceRegistry::PANEL_URUS) {
            return [];
        }

        return app(UrusTenantResolver::class)->forUser($this);
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant instanceof UrusTenant
            && app(UrusTenantResolver::class)->canAccess($this, $tenant);
    }

    public function getDefaultTenant(Panel $panel): ?Model
    {
        return app(UrusTenantResolver::class)->defaultForUser($this, $panel);
    }

    public function hasUrusPanelAccess(): bool
    {
        return app(UrusTenantResolver::class)->forUser($this) !== [];
    }

    public function hasApplicationAdminAccess(): bool
    {
        return $this->hasGlobalRoleAssignment();
    }

    public function hasAdminMcpAccess(): bool
    {
        return $this->hasApplicationAdminAccess();
    }

    public function hasMemberMcpAccess(): bool
    {
        $accountId = (string) $this->getKey();
        $memberships = app(MembershipDirectory::class);

        return array_any([
            MemberSubjectType::Institution,
            MemberSubjectType::Person,
            MemberSubjectType::Reference,
            MemberSubjectType::Event,
            MemberSubjectType::Organization,
        ], fn ($subjectType) => $memberships->subjectIdsFor($accountId, $subjectType) !== []);
    }

    public function hasAnyMcpAccess(): bool
    {
        return $this->hasAdminMcpAccess() || $this->hasMemberMcpAccess();
    }

    public function canBeManagedBy(self $actor): bool
    {
        return ! $this->globalRoles()->where('name', 'super_admin')->exists()
            || $actor->globalRoles()->where('name', 'super_admin')->exists();
    }

    public function canBeImpersonated(): bool
    {
        $actor = auth()->user();

        return $actor instanceof self && $this->canBeManagedBy($actor);
    }

    /** @param list<string> $roles */
    public function hasAnyGlobalRole(array $roles): bool
    {
        return $this->globalRoles()->whereIn('name', $roles)->exists();
    }

    public function hasGlobalAdminAccess(): bool
    {
        return $this->hasAnyGlobalRole(['super_admin', 'admin']);
    }

    public function canPublishDirectoryUpdates(): bool
    {
        return $this->hasGlobalAdminAccess();
    }

    private function hasGlobalRoleAssignment(): bool
    {
        $modelHasRolesTable = (string) (config('permission.table_names.model_has_roles') ?? 'model_has_roles');
        $modelMorphKey = (string) (config('permission.column_names.model_morph_key') ?? 'model_id');
        $teamForeignKey = (string) (config('permission.column_names.team_foreign_key') ?? 'team_id');

        $query = DB::table($modelHasRolesTable)
            ->where($modelMorphKey, $this->getKey())
            ->where('model_type', $this->getMorphClass());

        if (config('permission.teams')) {
            $query->whereNull($teamForeignKey);
        }

        return $query->exists();
    }
}
