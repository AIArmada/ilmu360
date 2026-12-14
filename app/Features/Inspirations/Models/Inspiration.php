<?php

namespace App\Features\Inspirations\Models;

use App\Features\Inspirations\Enums\InspirationCategory;
use App\Platform\Auditing\AuditsModelChanges;
use App\Shared\Cache\DiscoveryCache;
use Database\Factories\InspirationFactory;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @property-read InspirationCategory $category
 * @property-write InspirationCategory|string $category
 */
#[\Illuminate\Database\Eloquent\Attributes\UseFactory(InspirationFactory::class)]
class Inspiration extends Model implements AuditableContract, HasMedia
{
    /** @property array<string, mixed> $content */
    /** @use HasFactory<InspirationFactory> */
    use AuditsModelChanges, HasFactory, HasUuids, InteractsWithMedia;

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    #[\Override]
    protected $table = 'inspirations';

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'category',
        'locale',
        'title',
        'content',
        'source',
        'status',
        'last_state_change_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'category' => InspirationCategory::class,
            'last_state_change_at' => 'immutable_datetime',
        ];
    }

    #[\Override]
    protected static function booted(): void
    {
        parent::booted();

        $bump = static function (): void {
            $versionKey = config('discovery.cache.versions.inspirations', 'discovery:v:inspirations');
            app(DiscoveryCache::class)->bump(is_string($versionKey) && $versionKey !== '' ? $versionKey : 'discovery:v:inspirations');
        };

        static::saved($bump);
        static::deleted($bump);
    }

    /**
     * @return Attribute<array<string, mixed>, mixed>
     */
    protected function content(): Attribute
    {
        return Attribute::make(
            get: function (mixed $value): array {
                if (is_array($value)) {
                    return $value;
                }

                if (is_string($value)) {
                    /** @var mixed $decoded */
                    $decoded = json_decode($value, true);

                    if (is_array($decoded)) {
                        return $decoded;
                    }

                    return self::plainTextToRichContent($value);
                }

                return self::plainTextToRichContent('');
            },
            set: function (mixed $value): string {
                $normalized = self::normalizeRichContent($value);

                return json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
            },
        );
    }

    public function renderContentHtml(): string
    {
        return RichContentRenderer::make($this->content)->toHtml();
    }

    public function contentPreviewText(int $limit = 120): string
    {
        return Str::limit(trim(strip_tags($this->renderContentHtml())), $limit);
    }

    /**
     * @return array<string, mixed>
     */
    public static function plainTextToRichContent(string $text): array
    {
        return [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'content' => [[
                    'type' => 'text',
                    'text' => $text,
                ]],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function normalizeRichContent(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value)) {
            /** @var mixed $decoded */
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                return $decoded;
            }

            return self::plainTextToRichContent($value);
        }

        return self::plainTextToRichContent('');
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
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function forLocale(Builder $query, ?string $locale = null): void
    {
        $query->where('locale', $locale ?? app()->getLocale());
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('main')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->withResponsiveImages()
            ->singleFile();
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->performOnCollections('main')
            ->fit(Fit::Crop, 1920, 1080)
            ->sharpen(10)
            ->format('webp');
    }
}
