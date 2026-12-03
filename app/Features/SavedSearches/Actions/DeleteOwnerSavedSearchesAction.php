<?php

declare(strict_types=1);

namespace App\Features\SavedSearches\Actions;

use App\Features\SavedSearches\Models\SavedSearch;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class DeleteOwnerSavedSearchesAction
{
    use AsAction;

    public function handle(string $ownerType, string $ownerId): void
    {
        if (! Str::isUuid($ownerId)) {
            return;
        }

        (new SavedSearch)->getConnection()->transaction(function () use ($ownerType, $ownerId): void {
            SavedSearch::query()
                ->where('user_type', $ownerType)
                ->where('user_id', $ownerId)
                ->lockForUpdate()
                ->eachById(static function (SavedSearch $savedSearch): void {
                    if ($savedSearch->delete() !== true) {
                        throw new RuntimeException('Saved search deletion failed.');
                    }
                }, 100);
        });
    }
}
