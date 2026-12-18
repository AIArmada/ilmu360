<?php

namespace App\Features\Places\Models;

use AIArmada\Addressing\Features\AddressLifecycle\Traits\HasAddresses;
use AIArmada\Contacting\Features\ContactMethods\Concerns\HasContactMethods;
use AIArmada\Contacting\Features\SocialProfiles\Concerns\HasSocialProfiles;
use AIArmada\Engagement\Contracts\Followable;
use AIArmada\Events\Features\Venues\Models\Venue as PackageVenue;
use AIArmada\Events\Features\Venues\Models\VenueFacility;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Api\Enums\InstitutionVenueRole;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Models\InstitutionVenue;
use App\Features\Places\Actions\Venues\StampVenueStatusTransitionAction;
use App\Features\Places\Api\Enums\VenueType;
use App\Models\User;
use App\Platform\Auditing\AuditsModelChanges;
use App\Shared\Contracts\HasAddressRelatedEvents;
use App\Shared\Contracts\PublicSearchIndexable;
use Carbon\CarbonImmutable;
use Database\Factories\VenueFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Laravel\Scout\Searchable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\DeletedModels\Models\Concerns\KeepsDeletedModels;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property VenueType|string|null $venue_type
 * @property-read Collection<int, VenueFacility> $facilities
 * @property string|null $status
 * @property string|null $verified_by
 * @property string|null $visibility
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable|null $rejected_at
 * @property CarbonImmutable|null $last_state_change_at
 * @property array<string, mixed>|null $metadata
 *
 * @extends PackageVenue<Space>
 */
class Venue extends PackageVenue implements AuditableContract, Followable, HasAddressRelatedEvents, PublicSearchIndexable
{
    /** @use HasFactory<VenueFactory> */
    use AuditsModelChanges, HasAddresses, HasContactMethods, HasFactory, HasSocialProfiles, KeepsDeletedModels;

    use Searchable {
        searchable as searchableViaScout;
        unsearchable as unsearchableViaScout;
        searchableSync as searchableSyncViaScout;
        unsearchableSync as unsearchableSyncViaScout;
    }

    #[\Override]
    protected $table = 'venues';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'id',
        'parent_venue_id',
        'name',
        'slug',
        'description',
        'venue_type',
        'status',
        'verified_at',
        'verified_by',
        'rejected_at',
        'last_state_change_at',
        'visibility',
    ];

    #[\Override]
    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'venue_type' => VenueType::class,
        ]);
    }

    #[\Override]
    protected static function newFactory(): VenueFactory
    {
        return VenueFactory::new();
    }

    #[\Override]
    protected static function booted(): void
    {
        parent::booted();

        static::saving(static function (self $venue): void {
            app(StampVenueStatusTransitionAction::class)->handle($venue);
        });

    }

    /** @param array<string, mixed> $options */
    #[\Override]
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::save($options));
    }

    /** @return MorphMany<ContributionRequest, $this> */
    public function contributionRequests(): MorphMany
    {
        return $this->morphMany(ContributionRequest::class, 'entity');
    }

    /**
     * @return HasMany<Event, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class, 'default_venue_id');
    }

    /**
     * @return BelongsToMany<Institution, $this, InstitutionVenue, 'pivot'>
     */
    public function institutions(): BelongsToMany
    {
        return $this->belongsToMany(Institution::class, 'institution_venue')
            ->using(InstitutionVenue::class)
            ->withPivot(['id', 'role', 'is_primary'])
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<Institution, $this, InstitutionVenue, 'pivot'>
     */
    public function operatedByInstitutions(): BelongsToMany
    {
        return $this->institutions()->wherePivot('role', InstitutionVenueRole::Operated->value);
    }

    /**
     * @return BelongsToMany<Institution, $this, InstitutionVenue, 'pivot'>
     */
    public function preferredByInstitutions(): BelongsToMany
    {
        return $this->institutions()->wherePivot('role', InstitutionVenueRole::Preferred->value);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereIn('status', ['verified', 'pending']);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function publiclyVisible(Builder $query): void
    {
        $query->active()->where('venues.visibility', 'public');
    }

    public function shouldBeSearchable(): bool
    {
        $visibility = $this->getAttributes()['visibility'] ?? null;

        return in_array((string) $this->status, ['verified', 'pending'], true) && is_string($visibility) && $visibility === 'public';
    }

    public function searchIndexShouldBeUpdated(): bool
    {
        return $this->wasRecentlyCreated || $this->wasChanged([
            'name',
            'slug',
            'description',
            'venue_type',
            'status',
            'visibility',
        ]);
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

    /** @var list<string> */
    private const array SEARCH_INDEX_RELATIONS = ['addresses.areaAssignments.area', 'facilities.facilityType', 'institutions'];

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    protected function makeAllSearchableUsing(Builder $query): Builder
    {
        return $query
            ->with(self::SEARCH_INDEX_RELATIONS)
            ->whereIn('venues.status', ['verified', 'pending'])
            ->where('venues.visibility', 'public');
    }

    /**
     * @param  Collection<int, self>  $models
     * @return Collection<int, self>
     */
    public function makeSearchableUsing(Collection $models): Collection
    {
        $models->loadMissing(self::SEARCH_INDEX_RELATIONS);

        return $models;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        if ((string) config('scout.driver') === 'database') {
            return array_filter([
                'name' => (string) $this->name,
                'description' => filled($this->description) ? (string) $this->description : null,
                'slug' => (string) $this->slug,
            ], static fn (mixed $value): bool => is_string($value) && $value !== '');
        }

        $this->loadMissing(self::SEARCH_INDEX_RELATIONS);
        $address = $this->primaryAddress();
        $updatedAt = $this->updated_at ?? now();
        $venueType = $this->getAttributes()['venue_type'] ?? null;
        $visibility = $this->getAttributes()['visibility'] ?? null;

        $institutionNames = $this->institutions
            ->filter(static fn (Institution $institution): bool => in_array($institution->status->value, InstitutionStatus::publiclyVisibleValues(), true))
            ->map(static fn (Institution $institution): string => $institution->name)
            ->values()
            ->all();

        $facilityNames = $this->facilities
            ->map(static function (VenueFacility $facility): string {
                $facilityType = $facility->getRelationValue('facilityType');

                return $facilityType instanceof \Illuminate\Database\Eloquent\Model
                    ? (string) ($facilityType->getAttribute('name') ?? '')
                    : (string) $facility->facility_type_id;
            })
            ->filter(static fn (string $name): bool => $name !== '')
            ->values()
            ->all();

        $description = filled($this->description) ? trim(strip_tags((string) $this->description)) : null;
        $searchText = trim(implode(' ', array_filter([
            (string) $this->name,
            $description ?? '',
            (string) (data_get($address, 'city') ?? ''),
            (string) (data_get($address, 'state') ?? ''),
            implode(' ', $institutionNames),
            implode(' ', $facilityNames),
        ])));

        return [
            'id' => (string) $this->getKey(),
            'name' => (string) $this->name,
            'slug' => (string) $this->slug,
            'description' => $description !== '' ? $description : null,
            'venue_type' => is_string($venueType) && $venueType !== '' ? $venueType : null,
            'status' => (string) $this->status,
            'visibility' => is_string($visibility) ? $visibility : '',
            'search_text' => $searchText,
            'institution_names' => $institutionNames,
            'facility_names' => $facilityNames,
            'country_code' => data_get($address, 'country_code'),
            'city' => data_get($address, 'city'),
            'state' => data_get($address, 'state'),
            'postcode' => data_get($address, 'postcode'),
            'updated_at' => $updatedAt->timestamp,
        ];
    }

    public function followableName(): string
    {
        return $this->name;
    }

    public function followableUrl(): ?string
    {
        return route('venues.show', ['venue' => $this->slug]);
    }

    public function followableImage(): ?string
    {
        return $this->public_main_url ?: null;
    }

    public function defaultFollowNotificationLevel(): ?string
    {
        return null;
    }

    public function getPublicMainUrlAttribute(): string
    {
        if ($this->hasMedia('main')) {
            $mainMedia = $this->getFirstMedia('main');

            if ($mainMedia instanceof Media) {
                return $mainMedia->getAvailableUrl(['thumb']) ?: $mainMedia->getUrl();
            }
        }

        return asset('images/placeholders/venue.png');
    }

    /**
     * Register media collections for Spatie Media Library.
     */
    #[\Override]
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('main')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->useFallbackUrl(asset('images/placeholders/venue.png'))
            ->withResponsiveImages()
            ->singleFile();

        $this->addMediaCollection('cover')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->useFallbackUrl(asset('images/placeholders/venue.png'))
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
            ->performOnCollections('main', 'cover', 'gallery')
            ->fit(Fit::Max, 1600, 1600)
            ->format('webp');

        $this->addMediaConversion('thumb')
            ->performOnCollections('main')
            ->fit(Fit::Max, 1920, 1080)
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
     * @return BelongsTo<User, $this>
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
