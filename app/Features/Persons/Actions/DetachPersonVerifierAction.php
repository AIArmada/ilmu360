<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use App\Features\Persons\Models\Person;
use Illuminate\Support\Str;

final readonly class DetachPersonVerifierAction
{
    public function handle(string $accountId): void
    {
        if (! Str::isUuid($accountId)) {
            return;
        }

        Person::query()
            ->where('verified_by', $accountId)
            ->update(['verified_by' => null]);
    }
}
