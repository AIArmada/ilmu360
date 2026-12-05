<?php

declare(strict_types=1);

namespace App\Features\Persons\Integrations;

use AIArmada\Persons\Features\Affiliations\Api\AffiliationSubjectValidator;
use App\Features\Institutions\Api\InstitutionLookup;
use Illuminate\Validation\ValidationException;

final readonly class InstitutionAffiliationValidator implements AffiliationSubjectValidator
{
    public function __construct(private InstitutionLookup $institutions) {}

    /** @param list<string> $institutionIds */
    public function assertValid(string $subjectType, string $subjectId, array $institutionIds): void
    {
        if ($subjectType !== 'person') {
            throw ValidationException::withMessages(['institutions' => __('The affiliation subject is invalid.')]);
        }

        if ($institutionIds !== [] && array_diff($institutionIds, array_keys($this->institutions->rawNamesByIds($institutionIds))) !== []) {
            throw ValidationException::withMessages(['institutions' => __('The selected institution is invalid.')]);
        }
    }
}
