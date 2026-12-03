<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use AIArmada\Persons\Enums\PersonNameType;
use AIArmada\Persons\Features\Identity\Actions\SavePersonName;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Models\PersonName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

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
        $personId = (string) $person->getKey();
        $existing = PersonName::query()
            ->where('person_id', $personId)
            ->get()
            ->keyBy(static fn (Model $name): string => (string) $name->getKey());
        $retainedIds = [];
        $primarySelected = false;

        foreach (is_array($namesPayload) ? $namesPayload : [] as $namePayload) {
            if (! is_array($namePayload)) {
                continue;
            }

            $fullName = trim((string) ($namePayload['full_name'] ?? ''));

            if ($fullName === '') {
                continue;
            }

            $nameType = $namePayload['name_type'] ?? PersonNameType::Display->value;
            $nameType = $nameType instanceof PersonNameType ? $nameType->value : (string) $nameType;
            $isPrimary = (bool) ($namePayload['is_primary'] ?? false) && ! $primarySelected;

            if ($isPrimary) {
                $primarySelected = true;
            }

            $nameId = is_string($namePayload['id'] ?? null) ? $namePayload['id'] : null;
            $name = $nameId !== null ? $existing->get($nameId) : null;
            $attributes = [
                'name_type' => $nameType,
                'full_name' => $fullName,
                'language_code' => trim((string) ($namePayload['language_code'] ?? 'ms')) ?: 'ms',
                'is_primary' => $isPrimary,
            ];

            $writer = app(SavePersonName::class);
            $saved = $name instanceof PersonName
                ? $writer->update($person, $name, $attributes)
                : $writer->create($person, $attributes);
            $retainedIds[] = (string) $saved->getKey();
        }

        $this->deleteMissing($person, $existing, $retainedIds);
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
        if ($nameIds === []) {
            return 0;
        }

        if (! $person instanceof Person) {
            throw new \InvalidArgumentException('A persisted person is required.');
        }

        return $person->getConnection()->transaction(function () use ($person, $nameIds): int {
            $locked = $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->firstOrFail();
            $names = PersonName::query()->where('person_id', (string) $locked->getKey())->whereKey($nameIds)->get();
            $writer = app(SavePersonName::class);

            foreach ($names as $name) {
                $writer->delete($locked, $name);
            }

            return $names->count();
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
