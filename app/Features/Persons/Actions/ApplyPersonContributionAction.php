<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use AIArmada\Persons\Enums\Gender;
use App\Features\Persons\Models\Person;
use App\Platform\Directory\EntityRelationSync;
use RuntimeException;

/**
 * Apply an approved contribution update to an existing person.
 */
final readonly class ApplyPersonContributionAction
{
    public function __construct(
        private GeneratePersonSlugAction $generatePersonSlugAction,
        private SyncPersonRelationsAction $syncPersonRelations,
        private EntityRelationSync $entityRelations,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> Changed attributes.
     */
    public function handle(Person $person, array $payload): array
    {
        return $person->getConnection()->transaction(function () use ($person, $payload): array {
            $person = $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->firstOrFail();

            if (array_key_exists('address', $payload)) {
                $this->entityRelations->lockExistingPrimaryAddress($person);
            }

            $person->fill([
                'name' => $payload['name'] ?? $person->getAttribute('name'),
                'middle_name' => array_key_exists('middle_name', $payload) ? $payload['middle_name'] : $person->getAttribute('middle_name'),
                'family_name' => array_key_exists('family_name', $payload) ? $payload['family_name'] : $person->getAttribute('family_name'),
                'gender' => array_key_exists('gender', $payload)
                    ? $this->normalizeGender($payload['gender'])
                    : $person->getAttribute('gender'),
                'bio' => array_key_exists('bio', $payload) ? $payload['bio'] : $person->getAttribute('bio'),
            ]);

            $dirty = $person->getDirty();
            if (! $person->save()) {
                throw new RuntimeException('Person contribution save was vetoed.');
            }

            $this->syncPersonRelations->handle($person, $payload);
            $this->generatePersonSlugAction->syncPersonSlug($person);

            return $dirty;
        });
    }

    private function normalizeGender(mixed $value): string
    {
        if ($value instanceof Gender) {
            return $value->value;
        }

        if (is_string($value) && Gender::tryFrom($value) instanceof Gender) {
            return $value;
        }

        return Gender::Male->value;
    }
}
