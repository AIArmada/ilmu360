<?php

declare(strict_types=1);

namespace App\Features\References\Actions;

use App\Features\References\Models\Reference;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class RestoreReferenceVerifierAction
{
    use AsAction;

    /** @param list<string> $referenceIds */
    public function handle(string $accountId, array $referenceIds): void
    {
        if (! Str::isUuid($accountId)) {
            return;
        }

        $referenceIds = array_values(array_unique(array_filter($referenceIds, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));
        sort($referenceIds);

        foreach (array_chunk($referenceIds, 500) as $batch) {
            Reference::query()->withoutOwnerScope()
                ->whereKey($batch)
                ->whereNull('verified_by')
                ->update(['verified_by' => $accountId]);
        }
    }
}
