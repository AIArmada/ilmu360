<?php

declare(strict_types=1);

namespace App\Features\Contributions\Support;

use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

final class ContributionEntityMetadata
{
    /**
     * @return array{
     *     subject_type: ContributionSubjectType,
     *     entity_type: string,
     *     entity_id: string
     * }
     */
    public static function for(Model $entity): array
    {
        foreach (ContributionSubjectType::cases() as $subjectType) {
            if (is_a($entity, ContributionSubjectModels::modelClass($subjectType))) {
                return [
                    'subject_type' => $subjectType,
                    'entity_type' => $entity->getMorphClass(),
                    'entity_id' => (string) $entity->getKey(),
                ];
            }
        }

        throw new RuntimeException('Unsupported contribution entity type.');
    }
}
