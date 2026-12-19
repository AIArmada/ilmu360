<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions;

use App\Features\Institutions\Api\Enums\InstitutionVenueRole;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class DemoteInstitutionVenuePrimaryAction
{
    public function handle(
        string $institutionId,
        InstitutionVenueRole|string $role,
        ?string $exceptVenueId = null,
    ): void {
        $roleValue = $role instanceof InstitutionVenueRole
            ? $role->value
            : InstitutionVenueRole::tryFrom($role)?->value;

        if ($roleValue === null) {
            throw new InvalidArgumentException('The institution venue role is invalid.');
        }

        DB::table('institution_venue')
            ->where('institution_id', $institutionId)
            ->where('role', $roleValue)
            ->where('is_primary', true)
            ->when(
                $exceptVenueId !== null,
                static fn ($query) => $query->where('venue_id', '!=', $exceptVenueId),
            )
            ->update([
                'is_primary' => false,
                'updated_at' => now(),
            ]);
    }
}
