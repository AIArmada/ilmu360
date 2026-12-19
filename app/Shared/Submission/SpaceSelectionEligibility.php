<?php

declare(strict_types=1);

namespace App\Shared\Submission;

interface SpaceSelectionEligibility
{
    /** @param list<string> $spaceIds */
    public function validateInstitutionSelection(string $institutionId, array $spaceIds): void;

    /** @param list<string> $spaceIds */
    public function validateVenueSelection(string $venueId, array $spaceIds): void;
}
