<?php

declare(strict_types=1);

namespace App\Features\Community\Persistence;

use Closure;
use Illuminate\Support\Facades\Cache;

final readonly class CommunityReleaseCacheStore
{
    /**
     * @template T of array<string, mixed>
     *
     * @param  Closure(): T  $resolver
     * @return T
     */
    public function remember(string $id, Closure $resolver): array
    {
        /** @var T $payload */
        $payload = Cache::remember('community-release:public:'.$id, now()->addDay(), $resolver);

        return $payload;
    }
}
