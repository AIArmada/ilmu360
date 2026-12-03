<?php

declare(strict_types=1);

namespace App\Features\Contributions\Actions;

use App\Features\Contributions\Support\ContributionModel;
use Illuminate\Support\Str;
use Throwable;

/**
 * Delete contribution requests one row at a time.
 *
 * Row-by-row deletes keep model events, auditing and the deleted-model copy
 * for every request; a mass query delete would bypass them. Failures are
 * isolated per row so the Filament bulk action can report partial success,
 * matching the vendor delete behaviour.
 */
final readonly class DeleteContributionRequestsAction
{
    /**
     * @param  list<string>  $requestIds
     */
    public function handle(array $requestIds): int
    {
        $deleted = 0;
        $reported = false;

        foreach (array_chunk(array_unique(array_filter($requestIds, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))), 500) as $ids) {
            foreach (ContributionModel::query('contribution_request')->whereKey($ids)->get() as $request) {
                try {
                    if ($request->delete()) {
                        $deleted++;
                    }
                } catch (Throwable $exception) {
                    if (! $reported) {
                        report($exception);
                        $reported = true;
                    }
                }
            }
        }

        return $deleted;
    }
}
