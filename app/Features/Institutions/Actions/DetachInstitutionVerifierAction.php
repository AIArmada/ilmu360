<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions;

use App\Features\Institutions\Models\Institution;
use Illuminate\Support\Str;

final readonly class DetachInstitutionVerifierAction
{
    public function handle(string $accountId): void
    {
        if (! Str::isUuid($accountId)) {
            return;
        }

        Institution::query()
            ->where('verified_by', $accountId)
            ->update(['verified_by' => null]);
    }
}
