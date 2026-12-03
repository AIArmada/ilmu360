<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use App\Features\Persons\Models\Person;
use Illuminate\Support\Str;

final readonly class RestorePersonVerifierAction
{
    /**
     * @param  list<string>  $personIds
     */
    public function handle(string $accountId, array $personIds): void
    {
        if (! Str::isUuid($accountId)) {
            return;
        }

        $personIds = array_values(array_unique(array_filter($personIds, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));
        sort($personIds);

        foreach (array_chunk($personIds, 500) as $batch) {
            Person::query()
                ->whereKey($batch)
                ->whereNull('verified_by')
                ->update(['verified_by' => $accountId]);
        }
    }
}
