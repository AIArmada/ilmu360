<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions;

use App\Features\Institutions\Models\Institution;
use Illuminate\Support\Str;

final readonly class RestoreInstitutionVerifierAction
{
    /**
     * @param  list<string>  $institutionIds
     */
    public function handle(string $accountId, array $institutionIds): void
    {
        if (! Str::isUuid($accountId)) {
            return;
        }

        $institutionIds = array_values(array_unique(array_filter($institutionIds, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));
        sort($institutionIds);

        foreach (array_chunk($institutionIds, 500) as $batch) {
            Institution::query()
                ->whereKey($batch)
                ->whereNull('verified_by')
                ->update(['verified_by' => $accountId]);
        }
    }
}
