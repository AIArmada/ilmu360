<?php

declare(strict_types=1);

namespace App\Features\Contributions\Api;

use App\Shared\Auth\AccountActor;

interface SubmissionEntityAccess
{
    /**
     * @return array<string, string>
     */
    public function institutionOptions(?AccountActor $user, ?string $countryId = null): array;

    /**
     * @param  list<string>  $institutionIds
     * @return array<string, string>
     */
    public function institutionLabels(?AccountActor $user, array $institutionIds): array;

    /**
     * @return array<string, string>
     */
    public function memberInstitutionOptions(AccountActor $user): array;

    /**
     * @return array<string, string>
     */
    public function personOptions(?AccountActor $user): array;

    /**
     * @param  list<string>  $personIds
     * @return array<string, string>
     */
    public function personLabels(?AccountActor $user, array $personIds): array;

    public function personLabel(?AccountActor $user, string $personId): ?string;

    /**
     * @return array<string, string>
     */
    public function venueOptions(?string $countryId = null): array;

    public function canUseInstitution(?AccountActor $user, string $institutionId): bool;

    public function canUseMemberInstitution(AccountActor $user, string $institutionId): bool;

    public function canUsePerson(?AccountActor $user, string $personId): bool;

    /**
     * @param  list<string>  $personIds
     * @return list<string> The subset of IDs the submitter is not allowed to use.
     */
    public function unusablePersonIds(?AccountActor $user, array $personIds): array;

    /**
     * @param  array<string, mixed>  $validated
     */
    public function assertSubmissionEntitiesAreAccessible(
        array $validated,
        ?AccountActor $submitter,
        ?string $organizerKind,
        string $validationKeyPrefix = '',
    ): void;

    public function institutionBelongsToCountry(string $institutionId, string $countryId): bool;

    public function venueBelongsToCountry(string $venueId, string $countryId): bool;

    /**
     * @param  array<string, mixed>  $validated
     */
    public function assertSubmissionEntitiesMatchCountryFor(
        array $validated,
        ?string $organizerKind,
        string $submissionCountryId,
        ?string $scopedInstitutionId,
        string $validationKeyPrefix = '',
    ): void;
}
