<?php

declare(strict_types=1);

namespace App\Platform\ApiDocumentation;

use Dedoc\Scramble\Generator;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

class ApiDocumentationDocumentResolver
{
    public function __construct(
        private readonly Generator $generator,
        private readonly ReconnectCachedDatabaseConnections $reconnectCachedDatabaseConnections,
        private readonly ApiDocumentationConfigFactory $configFactory,
        private readonly ApiDocumentationUrlResolver $urlResolver,
        private readonly ApiDocumentationVersionResolver $versionResolver,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function resolve(): array
    {
        return $this->resolveArtifact()['document'];
    }

    /** @return array{document: array<string, mixed>, etag: string} */
    public function resolveArtifact(): array
    {
        $cacheScope = sha1(implode('|', [
            app()->environment(),
            $this->urlResolver->apiBaseUrl(),
            (string) config('scramble.api_domain', ''),
            (string) config('scramble.api_path', 'api/v1'),
        ]));

        $cacheKey = 'api-documentation:openapi-artifact:'.$cacheScope.':'.$this->versionResolver->current();
        $latestCacheKeyPointer = 'api-documentation:openapi-artifact:latest-key:'.$cacheScope;
        $cachedArtifact = $this->cachedArtifact($cacheKey);
        $previousCacheKey = Cache::get($latestCacheKeyPointer);

        if ($cachedArtifact !== null && $previousCacheKey === $cacheKey) {
            return $cachedArtifact;
        }

        $artifact = $cachedArtifact ?? $this->resolveUncachedArtifact($cacheKey, $previousCacheKey);

        if ($previousCacheKey !== $cacheKey && $this->cachedArtifact($cacheKey) !== null) {
            if (is_string($previousCacheKey) && $previousCacheKey !== '') {
                Cache::forget($previousCacheKey);
            }

            Cache::forever($latestCacheKeyPointer, $cacheKey);
        }

        return $artifact;
    }

    /** @return array{document: array<string, mixed>, etag: string}|null */
    private function cachedArtifact(string $cacheKey): ?array
    {
        $artifact = Cache::get($cacheKey);

        if (! is_array($artifact) || ! is_array($artifact['document'] ?? null) || ! is_string($artifact['etag'] ?? null)) {
            return null;
        }

        /** @var array{document: array<string, mixed>, etag: string} $artifact */
        return $artifact;
    }

    /** @return array{document: array<string, mixed>, etag: string} */
    private function resolveUncachedArtifact(string $cacheKey, mixed $previousCacheKey): array
    {
        $hasPreviousDocument = is_string($previousCacheKey)
            && $previousCacheKey !== ''
            && $this->cachedArtifact($previousCacheKey) !== null;

        try {
            $lockWaitSeconds = $hasPreviousDocument ? 0 : 10;

            return Cache::lock($cacheKey.':lock', 120)->block($lockWaitSeconds, fn (): array => $this->cachedArtifact($cacheKey) ?? $this->generateArtifact($cacheKey));
        } catch (LockTimeoutException) {
        }

        $cachedArtifact = $this->cachedArtifact($cacheKey);

        if ($cachedArtifact !== null) {
            return $cachedArtifact;
        }

        if (is_string($previousCacheKey) && $previousCacheKey !== '') {
            $previousArtifact = $this->cachedArtifact($previousCacheKey);

            if ($previousArtifact !== null) {
                return $previousArtifact;
            }
        }

        return $this->generateArtifact($cacheKey);
    }

    /** @return array{document: array<string, mixed>, etag: string} */
    private function generateArtifact(string $cacheKey): array
    {
        if (function_exists('set_time_limit') && ! app()->runningInConsole()) {
            @set_time_limit(120);
        }

        ($this->reconnectCachedDatabaseConnections)();

        /** @var array<string, mixed> $document */
        $document = ($this->generator)($this->configFactory->make());
        $artifact = [
            'document' => $document,
            'etag' => hash('sha256', json_encode($document, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)),
        ];
        Cache::forever($cacheKey, $artifact);

        return $artifact;
    }
}
