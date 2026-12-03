<?php

declare(strict_types=1);

namespace App\Features\Places\Actions\Spaces;

use App\Features\Places\Models\Space;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reconcile a space's institution links and per-institution capacity
 * overrides.
 *
 * The space row is locked for the whole reconciliation. Institution list
 * changes are recorded as the same custom `sync` audit shape the previous
 * relationship sync emitted; capacity-only edits stay silent, matching the
 * prior behavior.
 */
final readonly class SyncInstitutionSpacesAction
{
    public function __construct(private AttachInstitutionSpaceAction $attachLink) {}

    /**
     * @param  array<string, int|null>  $links  Institution id => capacity override.
     */
    public function handle(Model $space, array $links, bool $detaching = true): void
    {
        MorphModelResolver::assert($space, 'space');

        $spaceId = (string) $space->getKey();
        $normalized = $this->normalizeLinks($links);

        DB::transaction(function () use ($spaceId, $normalized, $detaching): void {
            $locked = Space::query()
                ->whereKey($spaceId)
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof Model) {
                throw ValidationException::withMessages([
                    'space_id' => __('The selected space is invalid.'),
                ]);
            }

            $before = $locked->institutions()
                ->get(['institutions.id', 'institutions.name']);

            if ($detaching) {
                $removed = array_values(array_diff($before->modelKeys(), array_keys($normalized)));

                foreach (array_chunk($removed, 500) as $batch) {
                    DB::table('institution_space')
                        ->where('space_id', $spaceId)
                        ->whereIn('institution_id', $batch)
                        ->delete();
                }
            }

            $this->attachLink->handleMany($spaceId, $normalized);

            $locked->unsetRelation('institutions');
            $after = $locked->institutions()
                ->get(['institutions.id', 'institutions.name']);

            $this->recordInstitutionAudit($locked, $before, $after);
        });
    }

    /**
     * @param  array<string, int|null>  $links
     * @return array<string, int|null>
     */
    private function normalizeLinks(array $links): array
    {
        $normalized = [];

        foreach ($links as $institutionId => $capacity) {
            $id = trim((string) $institutionId);

            if (! Str::isUuid($id)) {
                throw ValidationException::withMessages(['institution_id' => __('The selected institution is invalid.')]);
            }

            if ($capacity !== null) {
                if (! is_int($capacity) || $capacity < 1) {
                    throw ValidationException::withMessages([
                        'capacity' => __('The capacity must be at least 1.'),
                    ]);
                }
            }

            $normalized[$id] = $capacity;
        }

        return $normalized;
    }

    /**
     * @param  Collection<int, \App\Features\Institutions\Models\Institution>  $before
     * @param  Collection<int, \App\Features\Institutions\Models\Institution>  $after
     */
    private function recordInstitutionAudit(Space $space, Collection $before, Collection $after): void
    {
        $space = MorphModelResolver::assert($space, 'space');
        $beforeIds = $before->modelKeys();
        $afterIds = $after->modelKeys();
        $removedIds = array_values(array_diff($beforeIds, $afterIds));
        $addedIds = array_values(array_diff($afterIds, $beforeIds));

        if ($removedIds === [] && $addedIds === []) {
            return;
        }

        $space->recordCustomAudit(
            'sync',
            ['institutions' => $before->whereIn('id', $removedIds)->values()->toArray()],
            ['institutions' => $after->whereIn('id', $addedIds)->values()->toArray()],
        );
    }
}
