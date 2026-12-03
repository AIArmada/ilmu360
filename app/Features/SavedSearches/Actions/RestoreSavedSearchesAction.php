<?php

declare(strict_types=1);

namespace App\Features\SavedSearches\Actions;

use App\Features\SavedSearches\Models\SavedSearch;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final class RestoreSavedSearchesAction
{
    use AsAction;

    /** @param list<array<string, mixed>> $records */
    public function handle(string $ownerType, string $ownerId, array $records): void
    {
        foreach ($records as $attributes) {
            if (! is_array($attributes)
                || ($attributes['user_type'] ?? null) !== $ownerType
                || ($attributes['user_id'] ?? null) !== $ownerId
                || ! is_string($attributes['id'] ?? null)
                || ! Str::isUuid($attributes['id'])
                || SavedSearch::query()->whereKey($attributes['id'])->exists()) {
                continue;
            }

            $savedSearch = new SavedSearch;
            $savedSearch->timestamps = false;
            $savedSearch->forceFill($attributes);
            $savedSearch->saveQuietly();
        }
    }
}
