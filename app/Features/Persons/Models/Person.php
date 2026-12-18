<?php

namespace App\Features\Persons\Models;

use AIArmada\Addressing\Features\AddressLifecycle\Traits\HasAddresses;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Contacting\Features\ContactMethods\Concerns\HasContactMethods;
use AIArmada\Contacting\Features\SocialProfiles\Concerns\HasSocialProfiles;
use AIArmada\Engagement\Contracts\Followable;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Membership\Contracts\MembershipMutationGuard;
use AIArmada\Membership\Data\MembershipIdentity;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Traits\HasMembers;
use AIArmada\Persons\Enums\Gender;
use AIArmada\Persons\Features\Credentials\Models\CredentialAssignment;
use AIArmada\Persons\Features\Titles\Models\TitleAssignment;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\DonationChannels\Concerns\HasDonationChannels;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventKeyPerson;
use App\Features\Events\Models\EventKeyPersonPivot;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Persons\Api\SpeakerStatus;
use App\Features\Persons\Services\PersonSearchService;
use App\Models\User;
use App\Platform\Auditing\AuditsModelChanges;
use App\Platform\Models\Concerns\HasLanguages;
use App\Platform\Models\MorphModelResolver;
use App\Platform\Search\DirectoryRotation;
use App\Shared\Auditing\RecordsCustomAuditDifferences;
use App\Shared\Auditing\RecordsCustomAuditEvents;
use App\Shared\Cache\DiscoveryCache;
use App\Shared\Contracts\HasAddressRelatedEvents;
use App\Shared\Contracts\PublicSearchIndexable;
use BackedEnum;
use Carbon\CarbonImmutable;
use Database\Factories\PersonFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Scout\Searchable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use RuntimeException;
use Spatie\DeletedModels\Models\Concerns\KeepsDeletedModels;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @property array<array-key, mixed>|string|null $bio
 * @property string $status
 * @property bool $allow_public_event_submission
 * @property bool $is_featured
 * @property int|null $order_column
 * @property CarbonImmutable|null $last_state_change_at
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable|null $rejected_at
 * @property string|null $verified_by
 * @property Carbon|null $updated_at
 * @property SpeakerStatus $speaker_status
 */
class Person extends \AIArmada\Persons\Models\Person implements AuditableContract, Followable, HasAddressRelatedEvents, HasMedia, MembershipMutationGuard, PublicSearchIndexable, RecordsCustomAuditDifferences, RecordsCustomAuditEvents
{
    #[\Override]
    protected $table = 'persons';

    /** @use HasMembers<User> */
    use AuditsModelChanges,
        HasAddresses,
        HasContactMethods,
        HasDonationChannels,
        HasLanguages,
        HasMembers,
        HasSocialProfiles,
        InteractsWithMedia,
        KeepsDeletedModels,
        Searchable {
            searchable as searchableViaScout;
            unsearchable as unsearchableViaScout;
            searchableSync as searchableSyncViaScout;
            unsearchableSync as unsearchableSyncViaScout;
        }

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'name',
        'family_name',
        'middle_name',
        'gender',
        'date_of_birth',
        'nationality_country_id',
        'slug',
        'searchable_name',
        'bio',
        'status',
        'verified_at',
        'verified_by',
        'rejected_at',
        'last_state_change_at',
        'published_at',
        'speaker_status',
        'is_featured',
        'order_column',
        'allow_public_event_submission',
        'public_submission_locked_at',
        'public_submission_locked_by',
    ];

    /**
     * Lock the person row before a membership mutation.
     *
     * Membership pivots do not have a database-level one-owner constraint, so
     * all person membership writes must serialize through this row lock.
     */
    public function lockForMembershipMutation(): void
    {
        $this->newQuery()
            ->whereKey($this->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function assertMemberCanBeAdded(MembershipIdentity $member, string $role, ?string $existingRole): void
    {
        $this->lockForMembershipMutation();

        $currentMember = $this->currentMemberForMutation($member);
        $observedRole = $existingRole === null ? null : MemberRole::from($existingRole);
        $existingRole = $this->memberRoleForMutation($currentMember);
        $role = MemberRole::from($role);

        if ($observedRole !== $existingRole) {
            throw new RuntimeException('Membership changed while this mutation was in progress. Please retry.');
        }

        if ($existingRole === MemberRole::Owner && $role !== MemberRole::Owner) {
            throw new AuthorizationException('Transfer speaker ownership before changing the owner role.');
        }

        if ($role === MemberRole::Owner
            && $existingRole !== MemberRole::Owner
            && $this->ownerMember()->lockForUpdate()->exists()) {
            throw new AuthorizationException('Transfer speaker ownership instead of assigning a second owner.');
        }
    }

    public function assertMemberCanBeRemoved(MembershipIdentity $member, ?string $currentRole): void
    {
        $this->lockForMembershipMutation();

        $currentMember = $this->currentMemberForMutation($member);
        $observedRole = $currentRole === null ? null : MemberRole::from($currentRole);
        $currentRole = $this->memberRoleForMutation($currentMember);

        if ($observedRole !== $currentRole) {
            throw new RuntimeException('Membership changed while this mutation was in progress. Please retry.');
        }

        if ($currentRole === MemberRole::Owner) {
            throw new AuthorizationException('Transfer speaker ownership before removing the owner.');
        }
    }

    public function assertMemberRoleCanChange(MembershipIdentity $member, string $role, ?string $currentRole): void
    {
        $this->lockForMembershipMutation();

        $currentMember = $this->currentMemberForMutation($member);

        if (! $currentMember instanceof Model) {
            throw new RuntimeException('Cannot change the role of a non-member.');
        }

        $observedRole = $currentRole === null ? null : MemberRole::from($currentRole);
        $currentRole = $this->memberRoleForMutation($currentMember);
        $role = MemberRole::from($role);

        if ($observedRole !== $currentRole) {
            throw new RuntimeException('Membership changed while this mutation was in progress. Please retry.');
        }

        if ($currentRole === MemberRole::Owner && $role !== MemberRole::Owner) {
            throw new AuthorizationException('Transfer speaker ownership before changing the owner role.');
        }

        if ($role === MemberRole::Owner && $currentRole !== MemberRole::Owner) {
            throw new AuthorizationException('Use the speaker ownership transfer workflow to assign an owner.');
        }
    }

    /**
     * @return BelongsToMany<User, $this, Pivot, 'pivot'>
     */
    public function ownerMember(): BelongsToMany
    {
        return $this->members()->wherePivot('role', MemberRole::Owner->spatieRoleName());
    }

    #[\Override]
    protected function casts(): array
    {
        $casts = parent::casts();

        // The application runs its own pending/verified person lifecycle and
        // does not use the package PersonStatus enum (active/published/archived).
        unset($casts['status']);

        return array_merge($casts, [
            'verified_at' => 'immutable_datetime',
            'rejected_at' => 'immutable_datetime',
            'last_state_change_at' => 'immutable_datetime',
            'speaker_status' => SpeakerStatus::class,
            'allow_public_event_submission' => 'boolean',
            'public_submission_locked_at' => 'datetime',
        ]);
    }

    private function memberRoleForMutation(?Model $member): ?MemberRole
    {
        $pivot = $member?->getRelationValue('pivot');

        if (! $pivot instanceof Model) {
            return null;
        }

        return MemberRole::fromSpatieRoleName((string) $pivot->getAttribute('role'));
    }

    private function currentMemberForMutation(MembershipIdentity $member): ?Model
    {
        if ($member->type !== (new User)->getMorphClass()) {
            throw new AuthorizationException('Invalid membership identity.');
        }

        return $this->members()
            ->whereKey($member->id)
            ->lockForUpdate()
            ->first();
    }

    public static function formatDisplayedName(
        string $name,
        ?string $middleName = null,
        ?string $familyName = null,
    ): string {
        return trim(implode(' ', array_filter([
            trim($name),
            trim((string) $middleName),
            trim((string) $familyName),
        ])));
    }

    public function followableName(): string
    {
        return $this->formatted_name;
    }

    public function followableUrl(): ?string
    {
        return route('persons.show', ['person' => $this->slug]);
    }

    public function followableImage(): ?string
    {
        return $this->avatar_url;
    }

    public function defaultFollowNotificationLevel(): ?string
    {
        return null;
    }

    public function getFormattedNameAttribute(): string
    {
        $formattedName = parent::getFormattedNameAttribute();
        $middleName = trim((string) $this->middle_name);
        $familyName = trim((string) $this->family_name);

        if ($middleName === '' && $familyName === '') {
            return $formattedName;
        }

        $nameWithoutPostNominals = trim(Str::before($formattedName, ','));
        $formattedBase = trim(implode(' ', array_filter([
            $nameWithoutPostNominals,
            $middleName,
            $familyName,
        ])));

        return Str::contains($formattedName, ',')
            ? $formattedBase.', '.Str::after($formattedName, ', ')
            : $formattedBase;
    }

    public function statusValue(): string
    {
        $status = $this->getAttribute('status');

        if ($status instanceof BackedEnum) {
            return (string) $status->value;
        }

        return (string) $status;
    }

    public function searchableAs(): string
    {
        return (string) config('scout.prefix', '').app(\App\Platform\Search\Typesense\DiscoveryDocumentProvider::class)->aliasFor($this);
    }

    /** @return void */
    public function searchable()
    {
        if (app(\App\Platform\Search\Typesense\DiscoverySearchEnqueuer::class)->enabled()) {
            app(\App\Platform\Search\Typesense\DiscoverySearchEnqueuer::class)->enqueueModel($this);

            return;
        }

        $this->searchableViaScout();
    }

    /** @return void */
    public function unsearchable()
    {
        if (app(\App\Platform\Search\Typesense\DiscoverySearchEnqueuer::class)->enabled()) {
            $surface = app(\App\Platform\Search\Typesense\DiscoveryDocumentProvider::class)->surfaceForModel($this);

            if ($surface !== null) {
                app(\App\Platform\Search\Typesense\DiscoverySearchEnqueuer::class)->enqueueDeletion($surface, (string) $this->getKey(), $this->getConnectionName());
            }

            return;
        }

        $this->unsearchableViaScout();
    }

    /** @return void */
    public function searchableSync()
    {
        if (app(\App\Platform\Search\Typesense\DiscoverySearchEnqueuer::class)->enabled()) {
            app(\App\Platform\Search\Typesense\DiscoverySearchEnqueuer::class)->enqueueModel($this);

            return;
        }

        $this->searchableSyncViaScout();
    }

    /** @return void */
    public function unsearchableSync()
    {
        if (app(\App\Platform\Search\Typesense\DiscoverySearchEnqueuer::class)->enabled()) {
            $surface = app(\App\Platform\Search\Typesense\DiscoveryDocumentProvider::class)->surfaceForModel($this);

            if ($surface !== null) {
                app(\App\Platform\Search\Typesense\DiscoverySearchEnqueuer::class)->enqueueDeletion($surface, (string) $this->getKey(), $this->getConnectionName());
            }

            return;
        }

        $this->unsearchableSyncViaScout();
    }

    public function shouldBeSearchable(): bool
    {
        return in_array($this->statusValue(), ['verified', 'pending'], true)
            && $this->speaker_status === SpeakerStatus::Active;
    }

    public function searchIndexShouldBeUpdated(): bool
    {
        return $this->wasRecentlyCreated || $this->wasChanged([
            'name',
            'middle_name',
            'family_name',
            'slug',
            'status',
            'gender',
            'speaker_status',
        ]);
    }

    /** @var list<string> */
    private const array SEARCH_INDEX_RELATIONS = ['names', 'titleAssignments.title', 'addresses'];

    /**
     * @param  Builder<Person>  $query
     * @return Builder<Person>
     */
    protected function makeAllSearchableUsing(Builder $query): Builder
    {
        return $query
            ->with(self::SEARCH_INDEX_RELATIONS)
            ->whereIn('persons.status', ['verified', 'pending'])
            ->where('persons.speaker_status', SpeakerStatus::Active->value);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, self>  $models
     * @return \Illuminate\Support\Collection<int, self>
     */
    public function makeSearchableUsing(\Illuminate\Support\Collection $models): \Illuminate\Support\Collection
    {
        if ($models instanceof \Illuminate\Database\Eloquent\Collection) {
            $models->loadMissing(self::SEARCH_INDEX_RELATIONS);
        }

        return $models;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        if ($this->usesScoutDatabaseDriver()) {
            return $this->toScoutDatabaseSearchableArray();
        }

        $alternativeNames = $this->relationLoaded('names')
            ? $this->getRelation('names')->pluck('full_name')->all()
            : $this->names()->pluck('full_name')->all();
        $searchableText = app(PersonSearchService::class)
            ->buildSearchableText($this);
        $address = $this->primaryAddress();
        $updatedAt = $this->updated_at ?? now();

        return [
            'id' => (string) $this->getKey(),
            'name' => (string) $this->name,
            'middle_name' => $this->middle_name,
            'family_name' => $this->family_name,
            'formatted_name' => $this->formatted_name,
            'person_names' => implode(' ', $alternativeNames),
            'search_text' => $searchableText,
            'slug' => (string) $this->slug,
            'status' => $this->statusValue(),
            'gender' => $this->gender instanceof Gender ? $this->gender->value : $this->gender,
            'country_code' => $address?->country_code,
            'city' => $address?->city,
            'state' => $address?->state,
            'postcode' => $address?->postcode,
            'updated_at' => $updatedAt->timestamp,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function toScoutDatabaseSearchableArray(): array
    {
        return array_filter([
            'name' => (string) $this->name,
            'searchable_name' => app(PersonSearchService::class)
                ->buildSearchableText($this),
            'slug' => (string) $this->slug,
        ], static fn (string $value): bool => $value !== '');
    }

    private function usesScoutDatabaseDriver(): bool
    {
        return (string) config('scout.driver') === 'database';
    }

    /**
     * The package Person booted() registers its own multi-table deletion cascade.
     * App-owned lifecycle Actions replace those package model hooks.
     */
    #[\Override]
    protected static function booted(): void
    {
        $bumpFeatured = static function (): void {
            $versionKey = config('discovery.cache.versions.persons_featured', 'discovery:v:persons:featured');
            app(DiscoveryCache::class)->bump(is_string($versionKey) && $versionKey !== '' ? $versionKey : 'discovery:v:persons:featured');
        };

        static::created($bumpFeatured);
        static::updated(static function (self $person) use ($bumpFeatured): void {
            if ($person->wasChanged([
                'is_featured',
                'status',
                'speaker_status',
                'order_column',
                'sort_order',
                'name',
                'middle_name',
                'family_name',
                'slug',
            ])) {
                $bumpFeatured();
            }
        });
        static::deleted($bumpFeatured);
    }

    /** @param array<string, mixed> $options */
    #[\Override]
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::save($options));
    }

    public function getAvatarUrlAttribute(): ?string
    {
        if ($this->hasMedia('avatar')) {
            return $this->getFirstMediaUrl('avatar', 'thumb');
        }

        return null;
    }

    public function getPublicAvatarUrlAttribute(): string
    {
        if ($this->hasMedia('avatar')) {
            $avatarMedia = $this->getFirstMedia('avatar');

            if ($avatarMedia instanceof Media) {
                return $avatarMedia->getAvailableUrl(['thumb']) ?: $avatarMedia->getUrl();
            }
        }

        return $this->default_avatar_url;
    }

    public function getPublicMainUrlAttribute(): string
    {
        $profileMedia = $this->getFirstMedia('profile');

        if ($profileMedia instanceof Media) {
            return $profileMedia->getAvailableUrl(['profile_thumb']) ?: $profileMedia->getUrl();
        }

        return $this->default_portrait_url;
    }

    public function getDefaultPortraitUrlAttribute(): string
    {
        if ($this->gender === Gender::Female) {
            return asset('images/placeholders/person-female-portrait.webp');
        }

        return asset('images/placeholders/person-male-portrait.webp');
    }

    public function getDefaultAvatarUrlAttribute(): string
    {
        if ($this->avatar_url) {
            return $this->avatar_url;
        }

        if ($this->gender === Gender::Female) {
            return asset('images/placeholders/person-female.png');
        }

        return asset('images/placeholders/person-male.png');
    }

    /**
     * Generic key-person link across all event roles.
     *
     * Prefer personEvents() for talk history and nonSpeakerEventKeyPeople()
     * when role-specific assignment matters.
     *
     * @return BelongsToMany<Event, $this, EventKeyPersonPivot, 'pivot'>
     */
    public function events(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'event_involvements', 'involveable_id', 'event_id')
            ->using(EventKeyPersonPivot::class)
            ->wherePivot('involveable_type', 'person')
            ->withPivot(['id', 'involveable_type', 'role_code', 'sort_order', 'notes'])
            ->withTimestamps()
            ->orderByPivot('sort_order');
    }

    /**
     * @return BelongsToMany<Event, $this, EventKeyPersonPivot, 'pivot'>
     */
    public function personEvents(): BelongsToMany
    {
        return $this->events()
            ->wherePivot('role_code', EventKeyPersonRole::Speaker->value)
            ->withPivotValue('role_code', EventKeyPersonRole::Speaker->value);
    }

    /**
     * @return HasMany<EventKeyPerson, $this>
     */
    public function eventKeyPeople(): HasMany
    {
        return $this->hasMany(EventKeyPerson::class, 'involveable_id')
            ->where('involveable_type', 'person');
    }

    /**
     * @return HasMany<EventKeyPerson, $this>
     */
    public function nonSpeakerEventKeyPeople(): HasMany
    {
        return $this->eventKeyPeople()
            ->where('role_code', '!=', EventKeyPersonRole::Speaker->value)
            ->where('visibility', 'public')
            ->orderBy('sort_order');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /** @return MorphMany<ContributionRequest, $this> */
    public function contributionRequests(): MorphMany
    {
        return $this->morphMany(ContributionRequest::class, 'entity');
    }

    /** @return MorphMany<MembershipApplication, $this> */
    public function membershipApplications(): MorphMany
    {
        return $this->morphMany(MembershipApplication::class, 'subject');
    }

    /**
     * @return MorphMany<Model, $this>
     */
    public function reports(): MorphMany
    {
        return $this->morphMany(MorphModelResolver::resolve('report'), 'reportable');
    }

    /**
     * @return MorphMany<TitleAssignment, $this>
     */
    #[\Override]
    public function titleAssignments(): MorphMany
    {
        return $this->morphMany(TitleAssignment::class, 'titleable');
    }

    /**
     * @return MorphMany<MembershipInvitation, $this>
     */
    public function memberInvitations(): MorphMany
    {
        return $this->invitations();
    }

    /**
     * @return MorphMany<CredentialAssignment, $this>
     */
    #[\Override]
    public function credentialAssignments(): MorphMany
    {
        return $this->morphMany(CredentialAssignment::class, 'credentialable');
    }

    /**
     * @return MorphToMany<Institution, $this>
     */
    public function institutions(): MorphToMany
    {
        return $this->morphToMany(Institution::class, 'affiliatable', 'affiliations')
            ->withPivot(['id', 'position', 'is_primary', 'joined_at'])
            ->withTimestamps();
    }

    #[\Override]
    public function getTable(): string
    {
        return $this->table ?? throw new \LogicException('A table must be configured for persons.');
    }

    /**
     * @return BelongsTo<AddressCountry, $this>
     */
    public function nationality(): BelongsTo
    {
        return $this->belongsTo(AddressCountry::class, 'nationality_country_id');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('avatar')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->useFallbackUrl(asset('images/placeholders/person.png'))
            ->singleFile();

        $this->addMediaCollection('square')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->useFallbackUrl(asset('images/placeholders/person.png'))
            ->withResponsiveImages()
            ->singleFile();

        $this->addMediaCollection('gallery')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->withResponsiveImages();

        $this->addMediaCollection('profile')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->useFallbackUrl(asset('images/placeholders/person.png'))
            ->withResponsiveImages()
            ->singleFile();

        $this->addMediaCollection('documents')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp']);

        $this->addMediaCollection('certificates')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp']);
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('ai_reference')
            ->performOnCollections('avatar', 'profile', 'square', 'gallery')
            ->fit(Fit::Max, 1600, 1600)
            ->format('webp');

        $this->addMediaConversion('thumb')
            ->performOnCollections('avatar')
            ->width(1080)
            ->height(1080)
            ->sharpen(10)
            ->format('webp');

        $this->addMediaConversion('profile_thumb')
            ->performOnCollections('profile')
            ->fit(Fit::Crop, 1080, 1440)
            ->format('webp');

        $this->addMediaConversion('thumb')
            ->performOnCollections('square')
            ->width(1080)
            ->height(1080)
            ->sharpen(10)
            ->format('webp');

        $this->addMediaConversion('gallery_thumb')
            ->performOnCollections('gallery')
            ->fit(Fit::Max, 1080, 1080)
            ->sharpen(10)
            ->format('webp');
    }

    /**
     * @param  Builder<Person>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereIn('persons.status', ['verified', 'pending']);
    }

    /**
     * @param  Builder<Person>  $query
     */
    #[Scope]
    protected function speakers(Builder $query): void
    {
        $query->where('persons.speaker_status', SpeakerStatus::Active->value);
    }

    /**
     * @param  Builder<Person>  $query
     */
    #[Scope]
    protected function publicDirectoryOrder(Builder $query, ?string $directorySeed = null): void
    {
        DirectoryRotation::apply($query, 'persons.id', $directorySeed);
    }

    /**
     * @return MorphMany<Follow, $this>
     */
    public function follows(): MorphMany
    {
        return $this->morphMany(Follow::class, 'followable');
    }

    public function followersCount(): int
    {
        return $this->follows()->active()->count();
    }

    protected static function newFactory(): PersonFactory
    {
        return PersonFactory::new();
    }
}
