<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions;

use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Models\Institution;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class VerifyPendingInstitutionsAction
{
    /**
     * @param  list<string>  $institutionIds
     */
    public function handle(array $institutionIds): void
    {
        $institutionIds = array_values(array_unique(array_filter($institutionIds, static fn (mixed $id): bool => Str::isUuid($id))));
        sort($institutionIds);

        foreach (array_chunk($institutionIds, 100) as $batch) {
            (new Institution)->getConnection()->transaction(function () use ($batch): void {
                $institutions = Institution::query()
                    ->whereKey($batch)
                    ->where('status', InstitutionStatus::Pending->value)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($institutions as $institution) {
                    $now = now();
                    if (! $institution->forceFill([
                        'status' => InstitutionStatus::Verified,
                        'verified_at' => $now,
                        'last_state_change_at' => $now,
                    ])->save()) {
                        throw new RuntimeException('Institution status was not saved.');
                    }
                }
            });
        }
    }
}
