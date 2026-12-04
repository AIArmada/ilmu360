<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use AIArmada\Persons\Enums\PersonNameType;
use AIArmada\Persons\Features\Identity\Actions\SavePersonName;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Models\PersonName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Synchronize a person's alternate names and their single-primary invariant.
 */
final readonly class SyncPersonNamesAction
{
    /**
     * @param  mixed  $namesPayload  List of name rows from a contribution/admin payload.
     */
    public function handle(Model $person, mixed $namesPayload): void
    {
        if (! $person instanceof Person) {
            throw new \InvalidArgumentException('A persisted person is required.');
        }

        $person->getConnection()->transaction(function () use ($person, $namesPayload): void {
            $locked = $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->firstOrFail();
            $this->syncLocked($locked, $namesPayload);
        });
    }

    private function syncLocked(Person $person, mixed $namesPayload): void
    {
        if (! is_array($namesPayload)) {
            throw ValidationException::withMessages(['names' => __('The names must be a list.')]);
        }

        $personId = (string) $person->getKey();
        $existing = PersonName::query()
            ->where('person_id', $personId)
            ->get()
            ->keyBy(static fn (Model $name): string => (string) $name->getKey());
        $retainedIds = [];
        $primarySelected = false;

        $writer = app(SavePersonName::class);

        foreach ($namesPayload as $index => $namePayload) {
            if (! is_array($namePayload)) {
                throw ValidationException::withMessages(["names.{$index}" => __('The name is invalid.')]);
            }

            $fullName = $namePayload['full_name'] ?? null;

            if (! is_string($fullName) || trim($fullName) === '' || mb_strlen(trim($fullName)) > 255) {
                throw ValidationException::withMessages(["names.{$index}.full_name" => __('The name is invalid.')]);
            }

            $fullName = trim($fullName);

            $nameType = $namePayload['name_type'] ?? PersonNameType::Display->value;
            $nameType = $nameType instanceof PersonNameType ? $nameType : (is_string($nameType) ? PersonNameType::tryFrom($nameType) : null);
            $language = $namePayload['language_code'] ?? 'ms';

            if ($nameType === null || ! is_string($language) || trim($language) === '' || mb_strlen(trim($language)) > 10) {
                throw ValidationException::withMessages(["names.{$index}" => __('The name type or language is invalid.')]);
            }
            $isPrimary = (bool) ($namePayload['is_primary'] ?? false) && ! $primarySelected;

            if ($isPrimary) {
                $primarySelected = true;
            }

            $nameId = $namePayload['id'] ?? null;

            if ($nameId !== null && (! is_string($nameId) || ! Str::isUuid($nameId) || ! $existing->has($nameId) || isset($retainedIds[$nameId]))) {
                throw ValidationException::withMessages(["names.{$index}.id" => __('The selected name is invalid or duplicated.')]);
            }

            $name = is_string($nameId) ? $existing->get($nameId) : null;
            $attributes = [
                'name_type' => $nameType->value,
                'full_name' => $fullName,
                'language_code' => trim($language),
                'is_primary' => $isPrimary,
            ];

            $saved = $name instanceof PersonName
                ? $writer->update($person, $name, $attributes)
                : $writer->create($person, $attributes);
            $retainedIds[(string) $saved->getKey()] = true;
        }

        $this->deleteMissing($person, $existing, array_keys($retainedIds));
    }

    /**
     * Save a single name row (Filament names relation manager).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function save(Model $person, array $attributes, ?string $nameId = null): string
    {
        if (! $person instanceof Person) {
            throw new \InvalidArgumentException('A persisted person is required.');
        }

        $personId = (string) $person->getKey();
        $existing = $nameId !== null
            ? PersonName::query()->where('person_id', $personId)->findOrFail($nameId)
            : null;

        $writer = app(SavePersonName::class);
        $saved = $existing instanceof PersonName
            ? $writer->update($person, $existing, $attributes)
            : $writer->create($person, $attributes);

        return (string) $saved->getKey();
    }

    /**
     * @param  list<string>  $nameIds
     */
    public function delete(Model $person, array $nameIds): int
    {
        $nameIds = array_values(array_unique(array_filter($nameIds, Str::isUuid(...))));

        if ($nameIds === []) {
            return 0;
        }

        if (! $person instanceof Person) {
            throw new \InvalidArgumentException('A persisted person is required.');
        }

        return $person->getConnection()->transaction(function () use ($person, $nameIds): int {
            $locked = $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->firstOrFail();
            $writer = app(SavePersonName::class);
            $count = 0;

            foreach (array_chunk($nameIds, 100) as $batch) {
                $names = PersonName::query()->where('person_id', (string) $locked->getKey())->whereKey($batch)->get();

                foreach ($names as $name) {
                    $writer->delete($locked, $name);
                    $count++;
                }
            }

            return $count;
        });
    }

    /**
     * @param  Collection<string, PersonName>  $existing
     * @param  list<string>  $retainedIds
     */
    private function deleteMissing(Person $person, Collection $existing, array $retainedIds): void
    {
        $existing
            ->reject(static fn (Model $name): bool => in_array((string) $name->getKey(), $retainedIds, true))
            ->each(static fn (PersonName $name): bool => app(SavePersonName::class)->delete($person, $name));
    }
}
