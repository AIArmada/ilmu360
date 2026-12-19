<?php

declare(strict_types=1);

namespace App\Features\Contributions\Actions;

use App\Features\Contributions\Support\ContributionModel;
use Illuminate\Support\Str;
use Throwable;

final readonly class DeleteContributionRequestsAction
{
    /**
     * @param  list<string>  $requestIds
     */
    public function handle(array $requestIds): int
    {
        $deleted = 0;
        $reported = false;

        foreach (array_chunk(array_unique(array_filter($requestIds, static fn (mixed $id): bool => Str::isUuid($id))), 500) as $ids) {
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
