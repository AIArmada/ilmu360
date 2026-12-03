<?php

declare(strict_types=1);

namespace App\Features\Places\Actions\Spaces;

use App\Features\Places\Models\Space;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class AttachInstitutionSpaceAction
{
    public function handle(string $institutionId, string $spaceId, ?int $capacity = null): void
    {
        $this->handleMany($spaceId, [$institutionId => $capacity]);
    }

    /** @param array<string, int|null> $links */
    public function handleMany(string $spaceId, array $links): void
    {
        if ($links === []) {
            return;
        }

        if (! Str::isUuid($spaceId)) {
            throw ValidationException::withMessages([
                'space_id' => __('The selected space is invalid.'),
            ]);
        }

        foreach ($links as $institutionId => $capacity) {
            if (! is_string($institutionId) || ! Str::isUuid($institutionId)) {
                throw ValidationException::withMessages([
                    'institution_id' => __('The selected institution is invalid.'),
                ]);
            }

            if ($capacity !== null && (! is_int($capacity) || $capacity < 1)) {
                throw ValidationException::withMessages([
                    'capacity' => __('The capacity must be at least 1.'),
                ]);
            }
        }

        ksort($links);

        DB::transaction(function () use ($spaceId, $links): void {
            $space = Space::query()
                ->whereKey($spaceId)
                ->lockForUpdate()
                ->first();

            if (! $space instanceof Model) {
                throw ValidationException::withMessages([
                    'space_id' => __('The selected space is invalid.'),
                ]);
            }

            if ($space->getAttribute('venue_id') !== null) {
                throw ValidationException::withMessages([
                    'institutions' => __('Venue-owned spaces cannot be linked to institutions.'),
                ]);
            }

            $institutionModel = MorphModelResolver::resolve('institution');
            $key = (new $institutionModel)->getQualifiedKeyName();
            $now = now();

            foreach (array_chunk($links, 100, true) as $batch) {
                $institutions = $institutionModel::query()
                    ->whereKey(array_keys($batch))
                    ->orderBy($key)
                    ->lockForUpdate()
                    ->get([$key]);

                if ($institutions->count() !== count($batch)) {
                    throw ValidationException::withMessages([
                        'institution_id' => __('The selected institution is invalid.'),
                    ]);
                }

                $rows = [];

                foreach ($batch as $institutionId => $capacity) {
                    $rows[] = [
                        'institution_id' => $institutionId,
                        'space_id' => $spaceId,
                        'capacity' => $capacity,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                DB::table('institution_space')->upsert($rows, ['institution_id', 'space_id'], ['capacity', 'updated_at']);
            }
        });
    }
}
