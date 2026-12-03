<?php

declare(strict_types=1);

namespace App\Platform\Documentation;

use Closure;
use Illuminate\Support\Facades\Cache;

final readonly class DocumentationSearchCacheStore
{
    /** @param Closure(): ?string $resolver */
    public function remember(string $key, Closure $resolver): ?string
    {
        $body = Cache::remember($key, 3600, $resolver);

        return is_string($body) ? $body : null;
    }
}
