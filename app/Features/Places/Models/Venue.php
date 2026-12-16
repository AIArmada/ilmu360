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
use App\Features\Institutions\Api\Enums\InstitutionVenueRole;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Models\InstitutionVenue;
use App\Features\Places\Actions\Venues\StampVenueStatusTransitionAction;
use App\Features\Places\Api\Enums\VenueType;
use App\Models\User;
use App\Platform\Auditing\AuditsModelChanges;
use App\Shared\Contracts\HasAddressRelatedEvents;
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
class Venue extends PackageVenue implements AuditableContract, Followable, HasAddressRelatedEvents
{
    /** @use HasFactory<VenueFactory> */
    use AuditsModelChanges, HasAddresses, HasContactMethods, HasFactory, HasSocialProfiles, KeepsDeletedModels;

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
