<?php

declare(strict_types=1);

namespace App\Features\Places\Api;

use App\Shared\Submission\SpaceSelectionEligibility;

interface SpaceEligibility extends SpaceSelectionEligibility
{
    /** @return array<string, string> */
    public function catalogOptions(bool $activeOnly = false): array;

    /** @return array<string, string> */
    public function institutionOptions(string $institutionId, bool $activeOnly = false): array;

    /** @return array<string, string> */
    public function venueOptions(string $venueId, bool $activeOnly = false): array;
}
