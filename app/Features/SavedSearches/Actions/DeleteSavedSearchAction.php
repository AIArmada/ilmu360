<?php

declare(strict_types=1);

namespace App\Features\SavedSearches\Actions;

use App\Features\SavedSearches\Models\SavedSearch;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class DeleteSavedSearchAction
{
    use AsAction;

    public function handle(SavedSearch $savedSearch): void
    {
        DB::transaction(function () use ($savedSearch): void {
            $current = SavedSearch::query()
                ->where('user_type', $savedSearch->user_type)
                ->where('user_id', $savedSearch->user_id)
                ->whereKey($savedSearch->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($current->delete() !== true) {
                throw new RuntimeException('Saved search deletion failed.');
            }
        });
    }
}
