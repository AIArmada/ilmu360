<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions;

use App\Features\Institutions\Api\Enums\InstitutionType;
use App\Features\Institutions\Models\Institution;
use App\Platform\Directory\EntityRelationSync;
use BackedEnum;
use RuntimeException;

/**
 * Apply an approved contribution update to an existing institution.
 */
final readonly class ApplyInstitutionContributionAction
{
    public function __construct(
        private GenerateInstitutionSlugAction $generateInstitutionSlugAction,
        private SyncInstitutionNamesAction $syncInstitutionNames,
        private SyncInstitutionRelationsAction $syncInstitutionRelations,
        private EntityRelationSync $entityRelations,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> Changed attributes.
     */
    public function handle(Institution $institution, array $payload): array
    {
        return $institution->getConnection()->transaction(function () use ($institution, $payload): array {
            $institution = $institution->newQuery()->whereKey($institution->getKey())->lockForUpdate()->firstOrFail();

            if (array_key_exists('address', $payload)) {
                $this->entityRelations->lockExistingPrimaryAddress($institution);
            }

            $institution->fill([
                'name' => $payload['name'] ?? $institution->getAttribute('name'),
                'type' => array_key_exists('type', $payload)
                    ? $this->normalizeType($payload['type'])
                    : ($institution->getAttribute('type') instanceof BackedEnum ? $institution->getAttribute('type')->value : $institution->getAttribute('type')),
                'description' => array_key_exists('description', $payload) ? $payload['description'] : $institution->getAttribute('description'),
            ]);

            $dirty = $institution->getDirty();
            if (! $institution->save()) {
                throw new RuntimeException('Institution contribution save was vetoed.');
            }

            if (array_key_exists('names', $payload) && is_array($payload['names'])) {
                $this->syncInstitutionNames->handle($institution, $payload['names']);
            }

            $this->syncInstitutionRelations->handle($institution, $payload);
            $this->generateInstitutionSlugAction->syncInstitutionSlug($institution);

            return $dirty;
        });
    }

    private function normalizeType(mixed $value): string
    {
        if ($value instanceof InstitutionType) {
            return $value->value;
        }

        if (is_string($value) && InstitutionType::tryFrom($value) instanceof InstitutionType) {
            return $value;
        }

        return InstitutionType::Masjid->value;
    }
}
