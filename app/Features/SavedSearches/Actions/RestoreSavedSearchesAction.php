<?php

declare(strict_types=1);

namespace App\Features\SavedSearches\Actions;

use App\Features\SavedSearches\Models\SavedSearch;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class RestoreSavedSearchesAction
{
    use AsAction;

    /** @param list<array<string, mixed>> $records */
    public function handle(string $ownerType, string $ownerId, array $records): void
    {
        if (! Str::isUuid($ownerId)) {
            return;
        }

        $selected = [];

        foreach ($records as $attributes) {
            if (! is_array($attributes)
                || ($attributes['user_type'] ?? null) !== $ownerType
                || ($attributes['user_id'] ?? null) !== $ownerId
                || ! is_string($attributes['id'] ?? null)
                || ! Str::isUuid($attributes['id'])) {
                continue;
            }

            $selected[$attributes['id']] ??= $attributes;
        }

        (new SavedSearch)->getConnection()->transaction(function () use ($selected): void {
            foreach (array_chunk($selected, 500, true) as $batch) {
                $existing = array_fill_keys(SavedSearch::query()->whereKey(array_keys($batch))->pluck('id')->all(), true);

                foreach (array_diff_key($batch, $existing) as $attributes) {
                    $savedSearch = new SavedSearch;
                    $savedSearch->timestamps = false;
                    $savedSearch->forceFill($attributes);

                    if (! $savedSearch->saveQuietly()) {
                        throw new RuntimeException('Saved search restoration failed.');
                    }
                }
            }
        });
    }
}
