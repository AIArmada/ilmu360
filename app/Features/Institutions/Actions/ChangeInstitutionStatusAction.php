<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions;

use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Models\Institution;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Apply an explicit institution status transition for contribution review.
 */
final readonly class ChangeInstitutionStatusAction
{
    public function handle(string $institutionId, string $status): void
    {
        $resolved = InstitutionStatus::tryFrom($status);

        if (! $resolved instanceof InstitutionStatus) {
            throw new InvalidArgumentException("Unknown institution status [{$status}].");
        }

        if (! Str::isUuid($institutionId)) {
            throw new InvalidArgumentException('Invalid institution identifier.');
        }

        (new Institution)->getConnection()->transaction(function () use ($institutionId, $resolved): void {
            $institution = Institution::query()->whereKey($institutionId)->lockForUpdate()->first();

            if (! $institution instanceof Model) {
                throw new InvalidArgumentException("Institution [{$institutionId}] was not found.");
            }

            if ($institution->getAttribute('status') === $resolved) {
                return;
            }

            $now = now();

            if (! $institution->forceFill([
                'status' => $resolved,
                'verified_at' => $resolved === InstitutionStatus::Verified ? $now : $institution->getAttribute('verified_at'),
                'rejected_at' => $resolved === InstitutionStatus::Rejected ? $now : $institution->getAttribute('rejected_at'),
                'last_state_change_at' => $now,
            ])->save()) {
                throw new RuntimeException('Institution status was not saved.');
            }
        });
    }
}
