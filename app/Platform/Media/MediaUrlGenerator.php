<?php

namespace App\Platform\Media;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Spatie\MediaLibrary\Support\UrlGenerator\DefaultUrlGenerator;
use Throwable;

class MediaUrlGenerator extends DefaultUrlGenerator
{
    #[\Override]
    public function getUrl(): string
    {
        if ($this->media?->model_type === 'membership_application' && $this->media->collection_name === MediaEvidence::COLLECTION) {
            return route('membership-applications.evidence.download', [
                'applicationId' => $this->media->model_id,
                'mediaId' => $this->media->getKey(),
                'preview' => $this->conversion instanceof \Spatie\MediaLibrary\Conversions\Conversion ? 1 : 0,
            ]);
        }

        $lifetimeMinutes = max(1, (int) config('media-library.temporary_url_default_lifetime', 5));

        if (! $this->shouldUseTemporaryUrl()) {
            return $this->resolveUrl($lifetimeMinutes);
        }

        $mediaKey = $this->media?->getKey();

        if ($mediaKey === null) {
            return $this->resolveUrl($lifetimeMinutes);
        }

        $cacheKey = sprintf(
            'media-library:url:%s:%s:%s:%s:%d',
            $mediaKey,
            $this->conversion?->getName() ?? 'original',
            $this->getDiskName(),
            $this->media?->updated_at?->getTimestamp() ?? 0,
            $lifetimeMinutes,
        );

        return Cache::remember(
            $cacheKey,
            now()->addMinutes($lifetimeMinutes)->subSeconds(30),
            fn (): string => $this->resolveUrl($lifetimeMinutes),
        );
    }

    private function resolveUrl(int $lifetimeMinutes): string
    {
        if ($this->mediaFileIsMissing()) {
            return $this->resolveFallbackUrl();
        }

        if (! $this->shouldUseTemporaryUrl()) {
            $url = parent::getUrl();
        } else {
            try {
                $url = $this->getTemporaryUrl(
                    now()->addMinutes($lifetimeMinutes),
                );
            } catch (Throwable) {
                $url = parent::getUrl();
            }
        }

        return $this->normalizeUrl($url);
    }

    private function normalizeUrl(string $url): string
    {
        if ($this->isS3Disk()) {
            return $url;
        }

        $request = request();

        if (! $request instanceof Request) {
            return $url;
        }

        $parsed = parse_url($url);

        if (! isset($parsed['host'])) {
            return $url;
        }

        $currentHost = $request->getHttpHost();

        if ($parsed['host'] === $currentHost) {
            return $url;
        }

        $scheme = $request->getScheme();
        $path = $parsed['path'] ?? '/';
        $query = isset($parsed['query']) ? '?'.$parsed['query'] : '';

        return "{$scheme}://{$currentHost}{$path}{$query}";
    }

    protected function shouldUseTemporaryUrl(): bool
    {
        if (! $this->isS3Disk()) {
            return false;
        }

        $diskName = $this->getDiskName();

        if (config("filesystems.disks.{$diskName}.visibility") === 'private') {
            return true;
        }

        $override = config('media-library.s3_use_temporary_urls');

        if ($override !== null && $override !== '') {
            return filter_var($override, FILTER_VALIDATE_BOOLEAN);
        }

        return blank(config("filesystems.disks.{$diskName}.url"));
    }

    protected function isS3Disk(): bool
    {
        $diskName = $this->getDiskName();

        return $diskName === 's3' || config("filesystems.disks.{$diskName}.driver") === 's3';
    }

    protected function mediaFileIsMissing(): bool
    {
        try {
            if (! $this->isS3Disk() || $this->media?->getKey() === null) {
                return ! $this->getDisk()->exists($this->getPathRelativeToRoot());
            }

            $cacheKey = sprintf(
                'media-library:exists:%s:%s:%s',
                $this->media->getKey(),
                $this->getPathRelativeToRoot(),
                $this->media->updated_at?->getTimestamp() ?? 0,
            );

            $cached = Cache::get($cacheKey);

            if ($cached === true) {
                return false;
            }

            if ($cached === false) {
                return true;
            }

            $exists = $this->getDisk()->exists($this->getPathRelativeToRoot());

            Cache::put(
                $cacheKey,
                $exists,
                $exists ? now()->addHours(6) : now()->addMinutes(5),
            );

            return ! $exists;
        } catch (Throwable) {
            return false;
        }
    }

    protected function resolveFallbackUrl(): string
    {
        $model = $this->media?->model;

        if (! is_object($model) || ! method_exists($model, 'getFallbackMediaUrl')) {
            return '';
        }

        $collectionName = (string) $this->media->collection_name;
        $conversionName = $this->conversion?->getName() ?? '';
        $fallbackUrl = $model->getFallbackMediaUrl($collectionName, $conversionName);

        if (is_string($fallbackUrl) && $fallbackUrl !== '') {
            return $fallbackUrl;
        }

        $defaultFallbackUrl = $model->getFallbackMediaUrl($collectionName);

        return is_string($defaultFallbackUrl) ? $defaultFallbackUrl : '';
    }
}
