<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use AIArmada\Persons\Enums\AffiliationType;
use App\Features\Institutions\Api\InstitutionLookup;
use App\Features\Persons\Models\Affiliation;
use App\Features\Persons\Models\Person;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Synchronize a person's institution affiliations and the primary invariant.
 *
 * Also serves the Filament relation-manager attach/edit/detach operations so
 * affiliation pivot writes never run outside owning featureship.
 */
final readonly class SyncPersonAffiliationsAction
{
    public function __construct(private InstitutionLookup $institutions) {}

    /**
     * @param  mixed  $institutionsPayload  List of affiliation rows.
     */
    public function handle(Person $person, mixed $institutionsPayload): void
    {
        if (! is_array($institutionsPayload)) {
            throw ValidationException::withMessages(['institutions' => __('The institution affiliations must be a list.')]);
        }

        $person->getConnection()->transaction(function () use ($person, $institutionsPayload): void {
            $locked = $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->firstOrFail();
            $this->syncLocked($locked, $institutionsPayload);
        });
    }

    /** @param array<array-key, mixed> $institutionsPayload */
    private function syncLocked(Person $person, array $institutionsPayload): void
    {
        $beforeAffiliations = $this->auditState($person);
        $current = $this->affiliationsQuery($person)->get();
        $currentIds = $current
            ->pluck('institution_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();
        $currentIds = array_fill_keys($currentIds, true);
        $rows = [];
        foreach ($institutionsPayload as $index => $row) {
            $institutionId = is_array($row) && is_string($row['institution_id'] ?? null) ? trim($row['institution_id']) : '';
            if (! Str::isUuid($institutionId) || isset($rows[$institutionId])) {
                throw ValidationException::withMessages(["institutions.{$index}.institution_id" => __('The selected institution is invalid or duplicated.')]);
            }

            $rows[$institutionId] = $row;
        }

        $knownInstitutions = $this->institutions->rawNamesByIds(array_keys($rows));

        foreach (array_keys($rows) as $institutionId) {
            if (! array_key_exists($institutionId, $knownInstitutions)) {
                throw ValidationException::withMessages(['institutions' => __('The selected institution is invalid.')]);
            }
        }

        $retainedIds = [];
        $primaryId = null;

        $this->affiliationsQuery($person)->update(['is_primary' => false, 'updated_at' => now()]);

        foreach ($rows as $institutionId => $row) {
            $retainedIds[] = $institutionId;

            if ($primaryId === null && (bool) ($row['is_primary'] ?? false)) {
                $primaryId = $institutionId;
            }

            $position = $this->normalizeOptionalString($row['position'] ?? null);

            if (isset($currentIds[$institutionId])) {
                $this->affiliationsQuery($person)
                    ->where('institution_id', $institutionId)
                    ->update(['position' => $position, 'updated_at' => now()]);

                continue;
            }

            $this->affiliationsQuery($person)->create($this->affiliationAttributes($person, $institutionId, [
                'position' => $position,
                'is_primary' => false,
            ]));
        }

        if ($primaryId === null && $retainedIds !== []) {
            $primaryId = $retainedIds[0];
        }

        if ($primaryId !== null) {
            $this->affiliationsQuery($person)
                ->where('institution_id', $primaryId)
                ->update(['is_primary' => true, 'updated_at' => now()]);
        }

        foreach (array_chunk(array_keys(array_diff_key($currentIds, $rows)), 500) as $batch) {
            $this->affiliationsQuery($person)->whereIn('institution_id', $batch)->delete();
        }

        $this->recordAudit($person, $beforeAffiliations);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function attach(Person $person, string $institutionId, array $attributes): string
    {
        return $person->getConnection()->transaction(function () use ($person, $institutionId, $attributes): string {
            $locked = $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->firstOrFail();

            if (! Str::isUuid($institutionId) || ! $this->institutions->exists($institutionId)) {
                throw ValidationException::withMessages(['institution_id' => __('The selected institution is invalid.')]);
            }

            if ((bool) ($attributes['is_primary'] ?? false)) {
                $this->affiliationsQuery($locked)->update(['is_primary' => false, 'updated_at' => now()]);
            }

            $affiliation = $this->affiliationsQuery($locked)->create($this->affiliationAttributes($locked, $institutionId, $attributes));

            return (string) $affiliation->getKey();
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Person $person, string $affiliationId, array $attributes): void
    {
        $person->getConnection()->transaction(function () use ($person, $affiliationId, $attributes): void {
            $locked = $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->firstOrFail();
            $affiliation = $this->affiliationsQuery($locked)->findOrFail($affiliationId);

            $this->updateRecord($locked, $affiliation, $attributes);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateForInstitution(Person $person, string $institutionId, array $attributes): void
    {
        $person->getConnection()->transaction(function () use ($person, $institutionId, $attributes): void {
            $locked = $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->firstOrFail();
            $affiliation = $this->affiliationsQuery($locked)->where('institution_id', $institutionId)->firstOrFail();

            $this->updateRecord($locked, $affiliation, $attributes);
        });
    }

    /**
     * @param  list<string>  $institutionIds
     */
    public function detach(Person $person, array $institutionIds): int
    {
        return $this->deleteByIds($person, 'institution_id', $institutionIds);
    }

    /**
     * @param  list<string>  $affiliationIds
     */
    public function deleteRecords(Person $person, array $affiliationIds): int
    {
        return $this->deleteByIds($person, 'id', $affiliationIds);
    }

    /** @param list<string> $ids */
    private function deleteByIds(Person $person, string $column, array $ids): int
    {
        $ids = array_values(array_unique(array_filter($ids, Str::isUuid(...))));

        if ($ids === []) {
            return 0;
        }

        return $person->getConnection()->transaction(function () use ($person, $column, $ids): int {
            $locked = $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->firstOrFail();
            $count = 0;

            foreach (array_chunk($ids, 500) as $batch) {
                $count += $this->affiliationsQuery($locked)->whereIn($column, $batch)->delete();
            }

            return $count;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function updateRecord(Person $person, Affiliation $affiliation, array $attributes): void
    {
        if ((bool) ($attributes['is_primary'] ?? false)) {
            $this->affiliationsQuery($person)
                ->whereKeyNot($affiliation->getKey())
                ->update(['is_primary' => false, 'updated_at' => now()]);
        }

        $affiliation->update($this->affiliationAttributes(
            $person,
            (string) $affiliation->getAttribute('institution_id'),
            $attributes,
            $affiliation,
        ));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function affiliationAttributes(Person $person, string $institutionId, array $attributes, ?Affiliation $existing = null): array
    {
        $type = $attributes['affiliation_type'] ?? $existing?->getAttribute('affiliation_type') ?? AffiliationType::Member;

        return [
            'affiliatable_type' => $existing?->getAttribute('affiliatable_type') ?? $person->getMorphClass(),
            'affiliatable_id' => $existing?->getAttribute('affiliatable_id') ?? $person->getKey(),
            'institution_id' => $institutionId,
            'affiliation_type' => $type instanceof AffiliationType ? $type->value : (string) $type,
            'position' => array_key_exists('position', $attributes)
                ? $this->normalizeOptionalString($attributes['position'])
                : $existing?->getAttribute('position'),
            'joined_at' => array_key_exists('joined_at', $attributes) ? $attributes['joined_at'] : $existing?->getAttribute('joined_at'),
            'left_at' => array_key_exists('left_at', $attributes) ? $attributes['left_at'] : $existing?->getAttribute('left_at'),
            'is_primary' => (bool) ($attributes['is_primary'] ?? $existing?->getAttribute('is_primary') ?? false),
        ];
    }

    /**
     * @return Builder<Affiliation>
     */
    private function affiliationsQuery(Person $person): Builder
    {
        return Affiliation::query()
            ->where('affiliatable_id', $person->getKey())
            ->where('affiliatable_type', $person->getMorphClass());
    }

    /**
     * @return list<array{id: string, name: string, position: ?string, is_primary: bool}>
     */
    private function auditState(Person $person): array
    {
        $institutionNames = $this->institutions->rawNamesByIds(
            array_values($this->affiliationsQuery($person)
                ->pluck('institution_id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all()),
        );

        /** @var Collection<int, array{id: string, name: string, position: ?string, is_primary: bool}> $state */
        $state = $this->affiliationsQuery($person)
            ->orderByDesc('is_primary')
            ->get()
            ->map(static function (Model $affiliation) use ($institutionNames): array {
                $institutionId = (string) $affiliation->getAttribute('institution_id');

                return [
                    'id' => $institutionId,
                    'name' => (string) ($institutionNames[$institutionId] ?? ''),
                    'position' => $affiliation->getAttribute('position'),
                    'is_primary' => (bool) $affiliation->getAttribute('is_primary'),
                ];
            })
            ->sortBy([
                ['is_primary', 'desc'],
                ['name', 'asc'],
            ])
            ->values();

        return array_values($state->all());
    }

    /**
     * @param  list<array{id: string, name: string, position: ?string, is_primary: bool}>  $beforeAffiliations
     */
    private function recordAudit(Person $person, array $beforeAffiliations): void
    {
        $afterAffiliations = $this->auditState($person);

        if ($beforeAffiliations === $afterAffiliations) {
            return;
        }

        $person->recordCustomAuditDifferences(
            'sync',
            ['institutions' => $beforeAffiliations],
            ['institutions' => $afterAffiliations],
        );
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
