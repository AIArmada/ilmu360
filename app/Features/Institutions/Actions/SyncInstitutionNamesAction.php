<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions;

use App\Features\Institutions\Api\Enums\InstitutionNameType;
use App\Features\Institutions\Models\InstitutionName;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Model;

final readonly class SyncInstitutionNamesAction
{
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

            $rows[$index] = $name;
        }

        $institution->getConnection()->transaction(function () use ($institution, $rows): void {
            $locked = $institution->newQuery()->whereKey($institution->getKey())->lockForUpdate()->firstOrFail();
            $institutionId = (string) $locked->getKey();

            InstitutionName::query()
                ->where('institution_id', $institutionId)
                ->delete();

            $primarySelected = false;

            foreach ($rows as $i => $name) {
                $isPrimary = (bool) ($name['is_primary'] ?? $i === 0) && ! $primarySelected;

                if ($isPrimary) {
                    $primarySelected = true;
                }

                InstitutionName::query()->create([
                    'institution_id' => $institutionId,
                    'name_type' => $name['name_type'] ?? InstitutionNameType::Nickname,
                    'full_name' => trim((string) ($name['full_name'] ?? '')),
                    'language_code' => $name['language_code'] ?? 'ms',
                    'is_primary' => $isPrimary,
                ]);
            }

        });

        $institution->unsetRelation('names');
    }
}
