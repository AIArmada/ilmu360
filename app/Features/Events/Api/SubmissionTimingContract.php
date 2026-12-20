<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

interface SubmissionTimingContract
{
    /**
     * @return array<string, list<string>>
     */
    public function countryTimezoneCatalog(): array;

    public function resolveSubmissionCountryId(mixed $countryId, ?string $fallbackCountryCode = null): ?string;
}
