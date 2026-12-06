<?php

declare(strict_types=1);

namespace App\Features\Reports\Models;

use AIArmada\CommerceSupport\Features\Reporting\Models\Report as BaseReport;
use AIArmada\CommerceSupport\Persistence\CacheVersionStore;
use App\Platform\Auditing\AuditsModelChanges;
use App\Platform\Media\MediaEvidence;
use Database\Factories\ReportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Report extends BaseReport implements AuditableContract, HasMedia
{
    /** @use HasFactory<ReportFactory> */
    use AuditsModelChanges, HasFactory, InteractsWithMedia;

    public const string OPEN_COUNT_VERSION_KEY = 'nav_badge:reports:open:version:v1';

    #[\Override]
    protected $table = 'reports';

    protected static function newFactory(): ReportFactory
    {
        return ReportFactory::new();
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(MediaEvidence::COLLECTION)
            ->useDisk(MediaEvidence::publicDisk())
            ->acceptsMimeTypes(MediaEvidence::mimeTypes());
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion(MediaEvidence::THUMB_CONVERSION)
            ->performOnCollections(MediaEvidence::COLLECTION)
            ->fit(Fit::Max, 1080, 1080)
            ->format('webp');
    }

    #[\Override]
    protected static function booted(): void
    {
        parent::booted();

        static::saved(static fn () => app(CacheVersionStore::class)->bump(self::OPEN_COUNT_VERSION_KEY));
        static::deleted(static fn () => app(CacheVersionStore::class)->bump(self::OPEN_COUNT_VERSION_KEY));
    }
}
