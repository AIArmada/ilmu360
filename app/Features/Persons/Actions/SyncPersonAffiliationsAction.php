<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use AIArmada\Persons\Enums\AffiliationType;
use AIArmada\Persons\Features\Affiliations\Actions\SyncPersonAffiliationsAction as PackageSync;
use AIArmada\Persons\Features\Affiliations\Data\AffiliationPatchData;
use AIArmada\Persons\Features\Affiliations\Data\InstitutionAffiliationData;
use AIArmada\Persons\Features\Affiliations\Models\Affiliation;
use App\Features\Institutions\Api\InstitutionLookup;
use App\Features\Persons\Integrations\InstitutionAffiliationValidator;
use App\Features\Persons\Models\Person;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class SyncPersonAffiliationsAction
{
    public function __construct(
        private InstitutionLookup $institutions,
        private InstitutionAffiliationValidator $validator,
        private PackageSync $sync,
    ) {}

    public function handle(Person $person, mixed $institutionsPayload): void
    {
        if (! is_array($institutionsPayload)) {
            throw ValidationException::withMessages(['institutions' => __('The institution affiliations must be a list.')]);
        }

        $rows = [];
        $primaryId = null;

        foreach ($institutionsPayload as $index => $row) {
            $institutionId = is_array($row) && is_string($row['institution_id'] ?? null) ? trim($row['institution_id']) : '';

            if (! Str::isUuid($institutionId) || array_key_exists($institutionId, $rows)) {
                throw ValidationException::withMessages(["institutions.{$index}.institution_id" => __('The selected institution is invalid or duplicated.')]);
            }

            $rows[$institutionId] = $this->normalizeOptionalString($row['position'] ?? null);

            if ($primaryId === null && (bool) ($row['is_primary'] ?? false)) {
                $primaryId = $institutionId;
            }
        }

        $primaryId ??= array_key_first($rows);

        try {
            $selection = [];

            foreach ($rows as $institutionId => $position) {
                $selection[] = new InstitutionAffiliationData($institutionId, AffiliationType::Member, $position, $institutionId === $primaryId);
            }

            $person->getConnection()->transaction(function () use ($person, $selection): void {
                $locked = $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->firstOrFail();
                $before = $this->auditState($locked);
                $this->sync->handle($locked, $selection, $this->validator);
                $this->recordAudit($locked, $before);
            });
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['institutions' => $exception->getMessage()]);
        }
    }

    /** @param array<string, mixed> $attributes */
    public function attach(Person $person, string $institutionId, array $attributes): string
    {
        try {
            $data = $this->patch($attributes, AffiliationType::Member);

            return (string) $this->sync->attach($person, $institutionId, $data, $this->validator)->getKey();
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['institution_id' => $exception->getMessage()]);
        }
    }

    /** @param array<string, mixed> $attributes */
    public function update(Person $person, string $affiliationId, array $attributes): void
    {
        try {
            $this->sync->update($person, $affiliationId, $this->patch($attributes));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['institutions' => $exception->getMessage()]);
        }
    }

    /** @param array<string, mixed> $attributes */
    public function updateForInstitution(Person $person, string $institutionId, array $attributes): void
    {
        try {
            $this->sync->updateForInstitution($person, $institutionId, $this->patch($attributes));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['institutions' => $exception->getMessage()]);
        }
    }

    /** @param list<string> $institutionIds */
    public function detach(Person $person, array $institutionIds): int
    {
        return $this->sync->detach($person, $institutionIds);
    }

    /** @param list<string> $affiliationIds */
    public function deleteRecords(Person $person, array $affiliationIds): int
    {
        return $this->sync->deleteRecords($person, $affiliationIds);
    }

    /** @param array<string, mixed> $attributes */
    private function patch(array $attributes, ?AffiliationType $defaultType = null): AffiliationPatchData
    {
        $rawType = $attributes['affiliation_type'] ?? $defaultType;
        $type = $rawType instanceof AffiliationType ? $rawType : (is_string($rawType) ? AffiliationType::tryFrom($rawType) : null);

        if ($rawType !== null && $type === null) {
            throw new InvalidArgumentException('The affiliation type is invalid.');
        }

        $position = $this->normalizeOptionalString($attributes['position'] ?? null);
        $joinedAt = $this->date($attributes['joined_at'] ?? null);
        $leftAt = $this->date($attributes['left_at'] ?? null);

        return new AffiliationPatchData(
            type: $type,
            position: $position,
            joinedAt: $joinedAt,
            leftAt: $leftAt,
            isPrimary: isset($attributes['is_primary']) ? (bool) $attributes['is_primary'] : null,
            clearPosition: array_key_exists('position', $attributes) && $position === null,
            clearJoinedAt: array_key_exists('joined_at', $attributes) && $joinedAt === null,
            clearLeftAt: array_key_exists('left_at', $attributes) && $leftAt === null,
        );
    }

    private function date(mixed $value): DateTimeInterface|string|null
    {
        if ($value !== null && ! is_string($value) && ! $value instanceof DateTimeInterface) {
            throw new InvalidArgumentException('The affiliation date is invalid.');
        }

        return $value;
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
