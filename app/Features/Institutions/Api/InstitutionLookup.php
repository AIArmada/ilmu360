<?php

declare(strict_types=1);

namespace App\Features\Institutions\Api;

use App\Features\Reports\Api\ReportSubject;
use App\Shared\Directory\FollowableSubject;
use App\Shared\Discovery\PublicSearchIdsSql;

interface InstitutionLookup
{
    public function findFollowableSubject(string $identifier): ?FollowableSubject;

    public function findDirectoryFollowableSubject(string $identifier): ?FollowableSubject;

    /**
     * @return array<string, string>
     */
    public function allNameOptions(): array;

    public function primaryAddressId(string $institutionId): ?string;

    /**
     * @return array{found: bool, capacity: int|null}
     */
    public function institutionSpaceCapacity(string $institutionId, string $venueSpaceId): array;

    /**
     * @return array{id: string, slug: string, title: string}|null
     */
    public function shareIdentityBySlug(string $slug): ?array;

    /**
     * @return array{id: string, slug: string, name: string, status: string}|null
     */
    public function contributionResponseById(string $institutionId): ?array;

    public function findMemberInstitution(string $institutionId, string $accountId): ?InstitutionDirectoryRecord;

    /**
     * @param  list<string>  $institutionIds
     * @return list<InstitutionDirectoryRecord>
     */
    public function institutionsByIds(array $institutionIds): array;

    /**
     * @return list<InstitutionDirectoryRecord>
     */
    public function institutionsForMember(string $accountId): array;

    /**
     * @return array<string, string>
     */
    public function visibleDisplayNameOptions(): array;

    /**
     * @return array<string, string>
     */
    public function searchDisplayNameOptions(string $search, int $limit = 50): array;

    /**
     * @param  list<string>  $institutionIds
     * @return array<string, string>
     */
    public function displayNamesByIds(array $institutionIds): array;

    /**
     * @return array<string, string>
     */
    public function membershipApplicationOptions(string $search = ''): array;

    public function membershipApplicationLabel(string $institutionId): ?string;

    /**
     * @return list<array{id: string, slug: string, title: string, subtitle: ?string}>
     */
    public function searchPublicContributionTargets(string $search = '', int $limit = 12): array;

    /**
     * @param  list<string>  $institutionIds
     * @return list<InstitutionDirectoryRecord>
     */
    public function followedInstitutions(array $institutionIds): array;

    public function resolveIdentifier(string $identifier): ?string;

    public function find(string $identifier): ?InstitutionSummary;

    /**
     * @param  list<string>  $ids
     * @return array<string, InstitutionSummary>
     */
    public function summariesByIds(array $ids): array;

    /** @return list<\App\Shared\Directory\DirectoryOption> */
    public function searchPrayerInstitutions(string $search, int $limit = 50): array;

    /**
     * @param  list<string>  $institutionIds
     * @return array<string, string>
     */
    public function prayerInstitutionLabels(array $institutionIds): array;

    /**
     * @param  list<string>  $institutionIds
     * @return list<string>
     */
    public function selectablePrayerInstitutionIds(array $institutionIds): array;

    /**
     * @param  list<string>  $institutionIds
     * @return array<string, string|null>
     */
    public function rawNamesByIds(array $institutionIds): array;

    public function findReportSubject(string $id): ?ReportSubject;

    /**
     * @param  list<string>  $ids
     * @return array<string, ReportSubject>
     */
    public function findReportSubjects(array $ids): array;

    public function resolveReportSubject(string $identifier): ?ReportSubject;

    public function publicSearchIdsSql(string $search): PublicSearchIdsSql;

    public function institutionMorphType(): string;

    public function exists(string $institutionId): bool;

    public function assertExists(string $institutionId): void;

    public function displayName(string $institutionId): ?string;

    public function visibleDisplayName(string $institutionId): ?string;

    /**
     * @param  array<string, string>  $areaAssignments
     * @return array<string, string>
     */
    public function locationOptions(
        ?string $countryId,
        ?string $stateId,
        array $areaAssignments,
        string $search = '',
        int $limit = 50,
    ): array;

    /**
     * @param  array<string, string>  $areaAssignments
     */
    public function locationContains(
        string $institutionId,
        ?string $countryId,
        ?string $stateId,
        array $areaAssignments,
    ): bool;

    /** @return array<string, string> */
    public function nameOptions(string $search = '', int $limit = 50): array;

    /**
     * @param  list<string>  $institutionIds
     * @return array<string, string>
     */
    public function namesByIds(array $institutionIds): array;
}
