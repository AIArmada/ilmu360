<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions;

use App\Features\Institutions\Actions\Projection\InvalidateInstitutionNameDiscoveryAction;
use App\Features\Institutions\Api\Enums\InstitutionNameType;
use App\Features\Institutions\Models\InstitutionName;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class SyncInstitutionNamesAction
{
    public function __construct(private InvalidateInstitutionNameDiscoveryAction $effects) {}

    /**
     * @param  array<array-key, mixed>  $names
     */
    public function handle(Model $institution, array $names): void
    {
        MorphModelResolver::assert($institution, 'institution');

        $rows = [];

        foreach ($names as $index => $name) {
            if (! is_array($name)) {
                throw new \InvalidArgumentException('Institution names must be structured rows.');
            }

            $fullName = $name['full_name'] ?? null;
            $type = $name['name_type'] ?? InstitutionNameType::Nickname;
            $language = $name['language_code'] ?? 'ms';

            if (! is_string($fullName) || trim($fullName) === '' || mb_strlen(trim($fullName)) > 255
                || (! $type instanceof InstitutionNameType && (! is_string($type) || InstitutionNameType::tryFrom($type) === null))
                || ! is_string($language) || trim($language) === '' || mb_strlen(trim($language)) > 10) {
                throw ValidationException::withMessages(["names.{$index}" => __('The institution name is invalid.')]);
            }

            $rows[] = [
                ...$name,
                'full_name' => trim($fullName),
                'name_type' => $type,
                'language_code' => trim($language),
            ];
        }

        $institution->getConnection()->transaction(function () use ($institution, $rows): void {
            $locked = $institution->newQuery()->whereKey($institution->getKey())->lockForUpdate()->firstOrFail();
            $institutionId = (string) $locked->getKey();

            $deleted = InstitutionName::query()
                ->where('institution_id', $institutionId)
                ->delete();

            if ($rows === [] && $deleted > 0) {
                $this->effects->handle();
            }

            $primarySelected = false;

            foreach ($rows as $i => $name) {
                $isPrimary = (bool) ($name['is_primary'] ?? $i === 0) && ! $primarySelected;

                if ($isPrimary) {
                    $primarySelected = true;
                }

                $created = InstitutionName::query()->create([
                    'institution_id' => $institutionId,
                    'name_type' => $name['name_type'] ?? InstitutionNameType::Nickname,
                    'full_name' => $name['full_name'],
                    'language_code' => $name['language_code'] ?? 'ms',
                    'is_primary' => $isPrimary,
                ]);

                if (! $created->exists) {
                    throw new RuntimeException('Institution name was not saved.');
                }
            }

        });

        $institution->unsetRelation('names');
    }
}
