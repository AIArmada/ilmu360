<?php

namespace App\Features\Institutions\Models;

use AIArmada\Addressing\Features\AddressLifecycle\Traits\HasAddresses;
use AIArmada\CommerceSupport\Concerns\ParsesPostgresTimestamps;
use AIArmada\Contacting\Features\ContactMethods\Concerns\HasContactMethods;
use AIArmada\Contacting\Features\SocialProfiles\Concerns\HasSocialProfiles;
use AIArmada\Engagement\Contracts\Followable;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Events\Data\FacilityAvailability;
use AIArmada\Events\Features\Venues\Models\FacilityType;
use AIArmada\Events\Features\Venues\Models\VenueFacility;
use AIArmada\Membership\Traits\HasMembers;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\DonationChannels\Concerns\HasDonationChannels;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Actions\PrepareInstitutionPersistenceAction;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Api\Enums\InstitutionType;
use App\Features\Institutions\Api\Enums\InstitutionVenueRole;
use App\Features\Institutions\Support\InstitutionFacilities;
use App\Features\Membership\Models\MemberInvitation;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Persons\Api\PersonLookup;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Space;
use App\Features\Places\Models\Venue;
use App\Models\User;
use App\Platform\Auditing\AuditsModelChanges;
use App\Platform\Models\Concerns\HasLanguages;
use App\Platform\Models\MorphModelResolver;
use App\Platform\Search\DirectoryRotation;
use App\Shared\Contracts\HasAddressRelatedEvents;
use App\Shared\Contracts\PublicSearchIndexable;
use Carbon\CarbonInterface;
use Database\Factories\InstitutionFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Laravel\Scout\Searchable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\DeletedModels\Models\Concerns\KeepsDeletedModels;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @property-read InstitutionType|null $type
 * @property-write InstitutionType|string|null $type
 * @property InstitutionStatus $status
 * @property CarbonInterface|null $inactive_at
 * @property CarbonInterface|null $stale_inactive_flagged_at
 * @property array<string, bool>|null $facilities
 * @property array<string, bool>|null $own_facilities
 * @property array<string, bool> $effective_facilities
 */
#[\Illuminate\Database\Eloquent\Attributes\UseFactory(InstitutionFactory::class)]
class Institution extends Model implements AuditableContract, Followable, HasAddressRelatedEvents, HasMedia, PublicSearchIndexable
{
    /**
     * @use HasFactory<InstitutionFactory>
     * @use HasMembers<User>
     */
    use AuditsModelChanges, HasAddresses, HasContactMethods, HasDonationChannels, HasFactory, HasLanguages, HasMembers, HasSocialProfiles, HasUuids, InteractsWithMedia, KeepsDeletedModels, ParsesPostgresTimestamps, Searchable {
        searchable as searchableViaScout;
        unsearchable as unsearchableViaScout;
        searchableSync as searchableSyncViaScout;
        unsearchableSync as unsearchableSyncViaScout;
    }

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    #[\Override]
    protected $table = 'institutions';

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'type',
        'name',
        'slug',
        'description',
        'has_friday_prayer_permission',
        'facilities',
        'source',
        'external_ref',
        'imported_at',

        'status',
        'verified_at',
        'verified_by',
        'rejected_at',
        'inactive_at',
        'stale_inactive_flagged_at',
        'last_state_change_at',
        'allow_public_event_submission',
        'public_submission_locked_at',
        'public_submission_locked_by',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'type' => InstitutionType::class,
            'has_friday_prayer_permission' => 'boolean',
            'facilities' => 'array',
            'imported_at' => 'immutable_datetime',
            'status' => InstitutionStatus::class,
            'verified_at' => 'immutable_datetime',
            'rejected_at' => 'immutable_datetime',
            'inactive_at' => 'immutable_datetime',
            'stale_inactive_flagged_at' => 'immutable_datetime',
            'last_state_change_at' => 'immutable_datetime',
            'allow_public_event_submission' => 'boolean',
            'public_submission_locked_at' => 'datetime',
        ];
    }

    #[\Override]
    protected static function booted(): void
    {
        static::saving(static function (self $institution): void {
            app(PrepareInstitutionPersistenceAction::class)->handle($institution);
        });
    }

    /** @param array<string, mixed> $options */
    #[\Override]
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::save($options));
    }

    #[\Override]
    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(fn (): ?bool => parent::delete());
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
        return in_array($this->status, InstitutionStatus::publiclyVisible(), true);
    }

    public function searchIndexShouldBeUpdated(): bool
    {
        return $this->wasRecentlyCreated || $this->wasChanged([
            'type',
            'name',
            'description',
            'slug',
            'status',
        ]);
    }

    /** @var list<string> */
    private const array SEARCH_INDEX_RELATIONS = ['names', 'addresses'];

    /**
     * @param  Builder<Institution>  $query
     * @return Builder<Institution>
     */
    protected function makeAllSearchableUsing(Builder $query): Builder
    {
        return $query
            ->with(self::SEARCH_INDEX_RELATIONS)
            ->whereIn('institutions.status', InstitutionStatus::publiclyVisibleValues());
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

        $address = $this->primaryAddress();
        $type = $this->type;
        $updatedAt = $this->updated_at ?? now();

        return [
            'id' => (string) $this->getKey(),
            'type' => $type?->value,
            'name' => (string) $this->name,
            'display_name' => $this->display_name,
            'nicknames' => $this->names->map(fn (InstitutionName $n): string => $n->full_name)->values()->all(),
            'description' => $this->searchableDescriptionText(),
            'search_text' => $this->searchableText(),
            'slug' => (string) $this->slug,
            'status' => $this->status->value,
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
            'names' => $this->names->map(fn (InstitutionName $n): string => $n->full_name)->values()->all(),
            'description' => filled($this->description) ? (string) $this->description : null,
            'slug' => (string) $this->slug,
        ], static fn (mixed $value): bool => is_string($value) && $value !== '');
    }

    private function usesScoutDatabaseDriver(): bool
    {
        return (string) config('scout.driver') === 'database';
    }

    public function getDisplayNameAttribute(): string
    {
        return self::formatDisplayName($this->name, $this->primaryNickname);
    }

    public function followableName(): string
    {
        return $this->display_name;
    }

    public function followableUrl(): ?string
    {
        return route('institutions.show', ['institution' => $this->slug]);
    }

    public function followableImage(): ?string
    {
        return $this->public_logo_url;
    }

    public function defaultFollowNotificationLevel(): ?string
    {
        return null;
    }

    public function getPrimaryNicknameAttribute(): ?string
    {
        $primary = $this->names->firstWhere('is_primary', true);

        if ($primary instanceof InstitutionName) {
            return $primary->full_name;
        }

        return $this->names->first()?->full_name;
    }

    public static function formatDisplayName(?string $name, ?string $nickname): string
    {
        $normalizedName = trim((string) $name);
        $normalizedNickname = is_string($nickname) ? trim($nickname) : '';

        if ($normalizedNickname === '') {
            return $normalizedName;
        }

        return $normalizedName === ''
            ? $normalizedNickname
            : "{$normalizedName} ({$normalizedNickname})";
    }

    private function searchableText(): string
    {
        return trim(implode(' ', array_filter([
            trim($this->display_name),
            trim((string) $this->name),
            ...$this->names->pluck('full_name')->all(),
            $this->searchableDescriptionText(),
        ])));
    }

    private function searchableDescriptionText(): ?string
    {
        $description = trim(strip_tags((string) $this->description));

        return $description !== '' ? $description : null;
    }

    public function getPublicLogoUrlAttribute(): string
    {
        return $this->preferredMediaUrl($this->getFirstMedia('logo'), ['thumb']) ?? '';
    }

    public function getPublicCoverUrlAttribute(): string
    {
        return $this->preferredMediaUrl($this->getFirstMedia('cover'), ['banner']) ?? '';
    }

    public function getPublicImageUrlAttribute(): string
    {
        if ($this->public_cover_url !== '') {
            return $this->public_cover_url;
        }

        if ($this->public_logo_url !== '') {
            return $this->public_logo_url;
        }

        return asset('images/placeholders/institution.png');
    }

    /**
     * @param  list<string>  $preferredConversions
     */
    private function preferredMediaUrl(?Media $media, array $preferredConversions = []): ?string
    {
        if (! $media instanceof Media) {
            return null;
        }

        $availableUrl = $preferredConversions === []
            ? $media->getUrl()
            : $media->getAvailableUrl($preferredConversions);

        if ($availableUrl !== '') {
            return $availableUrl;
        }

        $originalUrl = $media->getUrl();

        return $originalUrl !== '' ? $originalUrl : null;
    }

    /**
     * @return BelongsToMany<Space, $this>
     */
    public function spaces(): BelongsToMany
    {
        return $this->belongsToMany(Space::class, 'institution_space')
            ->withPivot('capacity')
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<Venue, $this, InstitutionVenue, 'pivot'>
     */
    public function venues(): BelongsToMany
    {
        return $this->belongsToMany(Venue::class, 'institution_venue')
            ->using(InstitutionVenue::class)
            ->withPivot(['id', 'role', 'is_primary'])
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<Venue, $this, InstitutionVenue, 'pivot'>
     */
    public function operatedVenues(): BelongsToMany
    {
        return $this->venues()->wherePivot('role', InstitutionVenueRole::Operated->value);
    }

    /**
     * @return BelongsToMany<Venue, $this, InstitutionVenue, 'pivot'>
     */
    public function preferredVenues(): BelongsToMany
    {
        return $this->venues()->wherePivot('role', InstitutionVenueRole::Preferred->value);
    }

    /**
     * Own facilities flag map (code => bool), or null when unset.
     *
     * @return array<string, bool>|null
     */
    public function getOwnFacilitiesAttribute(): ?array
    {
        $raw = $this->getAttribute('facilities');

        if ($raw === null) {
            return null;
        }

        return InstitutionFacilities::normalize($raw);
    }

    /**
     * Effective facilities flag map (code => true).
     *
     * Merges public/available facilities from linked operated venues and
     * linked active spaces; explicit own flags win (false removes). Only
     * active, publicly visible operated venues and linked spaces
     * contribute; preferred venues never inherit.
     *
     * @return array<string, bool>
     */
    public function getEffectiveFacilitiesAttribute(): array
    {
        $this->loadMissing(['operatedVenues.facilities.facilityType', 'spaces.facilities.facilityType']);

        $merged = [];

        foreach ($this->operatedVenues as $venue) {
            if (! in_array($venue->getAttribute('status'), ['verified', 'pending'], true)) {
                continue;
            }

            if ($venue->getAttribute('visibility') !== 'public') {
                continue;
            }

            foreach ($venue->facilities as $facility) {
                if ($facility->venue_space_id !== null) {
                    continue;
                }

                $code = $this->publicAvailableFacilityCode($facility);

                if ($code !== null) {
                    $merged[$code] = true;
                }
            }
        }

        foreach ($this->spaces as $space) {
            if ((string) $space->getAttribute('status') !== 'active') {
                continue;
            }

            if ($space->getAttribute('visibility') !== 'public') {
                continue;
            }

            foreach ($space->facilities as $facility) {
                $code = $this->publicAvailableFacilityCode($facility);

                if ($code !== null) {
                    $merged[$code] = true;
                }
            }
        }

        foreach ($this->own_facilities ?? [] as $code => $enabled) {
            if ($enabled) {
                $merged[$code] = true;
            } else {
                unset($merged[$code]);
            }
        }

        return $merged;
    }

    private function publicAvailableFacilityCode(VenueFacility $facility): ?string
    {
        if ($facility->availability !== FacilityAvailability::Available || $facility->visibility !== 'public') {
            return null;
        }

        /** @var FacilityType|null $type */
        $type = $facility->facilityType;

        if (! $type instanceof FacilityType || ! $type->is_active) {
            return null;
        }

        $code = trim((string) $type->code);

        return $code !== '' ? $code : null;
    }

    /**
     * @return HasMany<Event, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    /**
     * @return HasMany<InstitutionName, $this>
     */
    public function names(): HasMany
    {
        return $this->hasMany(InstitutionName::class, 'institution_id');
    }

    /**
     * @return BelongsToMany<Person, $this>
     */
    public function persons(): BelongsToMany
    {
        return $this->belongsToMany(Person::class, 'affiliations', 'institution_id', 'affiliatable_id')
            ->wherePivot('affiliatable_type', app(PersonLookup::class)->personMorphType())
            ->withPivot(['position', 'is_primary'])
            ->withTimestamps();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * @return HasMany<MemberInvitation, $this>
     */
    public function memberInvitations(): HasMany
    {
        return $this->hasMany(MemberInvitation::class, 'subject_id')
            ->where('subject_type', $this->getMorphClass());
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
     * Register media collections for Spatie Media Library.
     */
    #[\Override]
    public function getTable(): string
    {
        return $this->table ?? throw new \LogicException('A table must be configured for institutions.');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('logo')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml'])
            ->useFallbackUrl(asset('images/placeholders/institution.png'))
            ->singleFile();

        $this->addMediaCollection('cover')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->useFallbackUrl(asset('images/placeholders/institution.png'))
            ->withResponsiveImages()
            ->singleFile();

        $this->addMediaCollection('gallery')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->withResponsiveImages();
    }

    /**
     * Register media conversions for optimized image delivery.
     */
    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('ai_reference')
            ->performOnCollections('cover', 'logo', 'gallery')
            ->fit(Fit::Max, 1600, 1600)
            ->format('webp');

        $this->addMediaConversion('thumb')
            ->performOnCollections('logo')
            ->fit(Fit::Max, 1080, 1080)
            ->sharpen(10)
            ->format('webp');

        $this->addMediaConversion('banner')
            ->performOnCollections('cover')
            ->fit(Fit::Crop, 1920, 1080)
            ->format('webp');

        $this->addMediaConversion('gallery_thumb')
            ->performOnCollections('gallery')
            ->fit(Fit::Max, 1080, 1080)
            ->sharpen(10)
            ->format('webp');
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereIn('institutions.status', InstitutionStatus::publiclyVisibleValues());
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function searchNameOrNickname(Builder $query, string $search): void
    {
        $normalizedSearch = preg_replace('/\s+/u', ' ', trim($search)) ?? '';

        if ($normalizedSearch === '') {
            return;
        }

        $phraseSearch = "%{$normalizedSearch}%";
        $wildcardSearch = '%'.str_replace(' ', '%', $normalizedSearch).'%';
        $query->where(function (Builder $innerQuery) use ($phraseSearch, $wildcardSearch): void {
            $innerQuery->whereLike('institutions.name', $phraseSearch);

            if ($wildcardSearch !== $phraseSearch) {
                $innerQuery->orWhereLike('institutions.name', $wildcardSearch);
            }

            $names = InstitutionName::query()
                ->select('institution_id')
                ->where(function (Builder $nameQuery) use ($phraseSearch, $wildcardSearch): void {
                    $nameQuery->whereLike('full_name', $phraseSearch);

                    if ($wildcardSearch !== $phraseSearch) {
                        $nameQuery->orWhereLike('full_name', $wildcardSearch);
                    }
                });

            $innerQuery->orWhereIn('institutions.id', $names);
        });
    }

    /**
     * Stable pseudo-random directory order that stays pagination-safe for a day.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function publicDirectoryOrder(Builder $query, ?string $directorySeed = null): void
    {
        DirectoryRotation::apply($query, 'institutions.id', $directorySeed);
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
}
