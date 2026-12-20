<?php

declare(strict_types=1);

namespace App\Features\Institutions\Api;

use App\Features\Institutions\Api\Enums\InstitutionVenueRole;

interface InstitutionVenueLinks
{
    /**
     * @param  list<array{venue_id: string, role: InstitutionVenueRole|string, is_primary?: bool}>  $links
     */
    public function sync(string $institutionId, array $links): void;

    public function add(
        string $institutionId,
        string $venueId,
        InstitutionVenueRole|string $role,
        bool $isPrimary = false,
    ): void;

    public function remove(string $institutionId, string $venueId): void;

    public function setPrimary(string $institutionId, string $venueId): void;

    public function demotePrimary(
        string $institutionId,
        InstitutionVenueRole|string $role,
        ?string $exceptVenueId = null,
    ): void;

    public function deleteForInstitution(string $institutionId): void;

    public function deleteForVenue(string $venueId): void;
}
