<?php

namespace App\Features\Events\Models;

use AIArmada\Engagement\Contracts\Followable;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Events\Features\Catalog\Models\EventSeries as PackageEventSeries;
use AIArmada\Events\Features\Catalog\Models\EventSeriesItem;
use AIArmada\Events\Features\Catalog\Models\EventSeriesItemPivot;
use AIArmada\Events\Features\Catalog\Models\EventSeriesRule;
use App\Models\User;
use App\Platform\Auditing\AuditsModelChanges;
use App\Platform\Models\Concerns\HasLanguages;
use Database\Factories\SeriesFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $title
 * @property string $slug
 * @property string|null $description
 * @property string|null $series_type
 * @property string|null $status
 * @property string|null $visibility
 * @property bool|null $is_dynamic
 * @property array<string, mixed>|null $dynamic_rule_json
 * @property array<string, mixed>|null $metadata
 */
class Series extends PackageEventSeries implements AuditableContract, Followable, HasMedia
{
    #[\Override]
    protected $table = 'event_series';

    protected static bool $ownerScopeEnabled = false;

    /** @use HasFactory<SeriesFactory> */
    use AuditsModelChanges, HasFactory, HasLanguages, InteractsWithMedia;

    /**
     * The inherited item/rule relations resolve their foreign key from the
     * parent class name (series_id), which does not exist. Pin the real key.
     *
     * @return HasMany<EventSeriesItem, $this>
     */
    #[\Override]
    public function items(): HasMany
    {
        return $this->hasMany(EventSeriesItem::class, 'event_series_id');
    }

    /**
     * @return HasMany<EventSeriesRule, $this>
     */
    #[\Override]
    public function rules(): HasMany
    {
        return $this->hasMany(EventSeriesRule::class, 'event_series_id');
    }

    public function followableName(): string
    {
        return (string) $this->title;
    }

    public function followableUrl(): ?string
    {
        return route('series.show', ['series' => $this->slug]);
    }

    public function followableImage(): ?string
    {
        return null;
    }

    public function defaultFollowNotificationLevel(): ?string
    {
        return null;
    }

    #[\Override]
    protected static function newFactory(): SeriesFactory
    {
        return SeriesFactory::new();
    }

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'owner_type',
        'owner_id',
        'title',
        'slug',
        'description',
        'series_type',
        'status',
        'visibility',
        'is_dynamic',
        'dynamic_rule_json',
        'metadata',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'is_dynamic' => 'boolean',
            'dynamic_rule_json' => 'array',
            'metadata' => 'array',
        ];
    }

    #[\Override]
    public function getTable(): string
    {
        return config('events.database.tables.event_series', 'event_series');
    }

    /**
     * @return BelongsToMany<Event, $this, EventSeriesItemPivot, 'pivot'>
     */
    public function events(): BelongsToMany
    {
        return $this->belongsToMany(
            Event::class,
            config('events.database.tables.event_series_items', 'event_series_items'),
            'event_series_id',
            'event_id',
        )
            ->using(EventSeriesItemPivot::class)
            ->withPivot('id', 'seriesable_type', 'seriesable_id', 'sort_order')
            ->wherePivot('seriesable_type', Event::class)
            ->withPivotValue('seriesable_type', Event::class)
            ->withTimestamps()
            ->orderByPivot('sort_order');
    }

    /**
     * Register media collections for Spatie Media Library.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('cover')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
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
            ->performOnCollections('cover', 'gallery')
            ->fit(Fit::Max, 1600, 1600)
            ->format('webp');

        $this->addMediaConversion('thumb')
            ->performOnCollections('cover')
            ->fit(Fit::Max, 1920, 1080)
            ->sharpen(10)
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
        $query->where('status', 'active');
    }

    /**
     * @return MorphMany<Follow, $this>
     */
    public function follows(): MorphMany
    {
        return $this->morphMany(Follow::class, 'followable');
    }

    /**
     * @return MorphToMany<User, $this>
     */
    public function followers(): MorphToMany
    {
        $table = (new Follow)->getTable();

        return $this->morphToMany(User::class, 'followable', $table, 'followable_id', 'follower_id')
            ->where("{$table}.status", 'active');
    }

    public function followersCount(): int
    {
        return $this->follows()->active()->count();
    }

    public function isFollowedBy(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        return $this->follows()->active()->where('follower_id', $user->getKey())->exists();
    }
}
