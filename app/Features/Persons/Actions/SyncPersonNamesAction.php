<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use AIArmada\Persons\Enums\PersonNameType;
use AIArmada\Persons\Features\Identity\Actions\SyncPersonNamesAction as PackageSync;
use AIArmada\Persons\Features\Identity\Data\PersonNameData;
use App\Features\Persons\Models\Person;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class SyncPersonNamesAction
{
    private const string DEFAULT_NAME_LOCALE = 'ms';

    public function __construct(
        private PackageSync $sync,
    ) {}

    public function handle(Person $person, mixed $namesPayload): void
    {
        if (! is_array($namesPayload)) {
            throw ValidationException::withMessages(['names' => __('The names must be a list.')]);
        }

        $rows = [];
        $primarySelected = false;

        foreach ($namesPayload as $index => $payload) {
            if (! is_array($payload)) {
                throw ValidationException::withMessages(["names.{$index}" => __('The name is invalid.')]);
            }

            $fullName = $payload['full_name'] ?? null;

            if (! is_string($fullName) || trim($fullName) === '' || mb_strlen(trim($fullName)) > 255) {
                throw ValidationException::withMessages(["names.{$index}.full_name" => __('The name is invalid.')]);
            }

            $nameType = $payload['name_type'] ?? PersonNameType::Display;
            $nameType = $nameType instanceof PersonNameType ? $nameType : (is_string($nameType) ? PersonNameType::tryFrom($nameType) : null);
            $language = $payload['language_code'] ?? self::DEFAULT_NAME_LOCALE;

            if ($nameType === null || ! is_string($language) || trim($language) === '' || mb_strlen(trim($language)) > 10) {
                throw ValidationException::withMessages(["names.{$index}" => __('The name type or language is invalid.')]);
            }

            $nameId = $payload['id'] ?? null;

            if ($nameId !== null && (! is_string($nameId) || ! Str::isUuid($nameId))) {
                throw ValidationException::withMessages(["names.{$index}.id" => __('The selected name is invalid or duplicated.')]);
            }

            $isPrimary = (bool) ($payload['is_primary'] ?? false) && ! $primarySelected;
            $primarySelected = $primarySelected || $isPrimary;

            $rows[] = new PersonNameData($nameId, $nameType, $fullName, $language, $isPrimary);
        }

        try {
            $this->sync->handle($person, $rows, self::DEFAULT_NAME_LOCALE);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['names' => $exception->getMessage()]);
        }
    }

    /** @param array<string, mixed> $attributes */
    public function save(Person $person, array $attributes, ?string $nameId = null): string
    {
        $nameType = $attributes['name_type'] ?? null;
        $type = $nameType instanceof PersonNameType ? $nameType : (is_string($nameType) ? PersonNameType::tryFrom($nameType) : null);
        $fullName = $attributes['full_name'] ?? null;
        $language = $attributes['language_code'] ?? null;

        if (($nameType !== null && $type === null) || ($fullName !== null && ! is_string($fullName)) || ($language !== null && ! is_string($language))) {
            throw ValidationException::withMessages(['names' => __('The name is invalid.')]);
        }

        if ($nameId === null && ($type === null || $fullName === null || $language === null)) {
            throw ValidationException::withMessages(['names' => __('The name type or language is invalid.')]);
        }

        try {
            $data = new PersonNameData(
                id: $nameId,
                nameType: $type,
                fullName: $fullName,
                languageCode: $language,
                isPrimary: array_key_exists('is_primary', $attributes) ? (bool) $attributes['is_primary'] : null,
            );

            return (string) $this->sync->save($person, $data, self::DEFAULT_NAME_LOCALE)->getKey();
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['names' => $exception->getMessage()]);
        }
    }

    /** @param list<string> $nameIds */
    public function delete(Person $person, array $nameIds): int
    {
        return $this->sync->delete($person, $nameIds);
    }
}
