<?php

declare(strict_types=1);

namespace App\Features\Membership\Api;

interface MembershipDirectory
{
    /**
     * @return list<string>
     */
    public function subjectIdsFor(
        string $accountId,
        MemberSubjectType $subjectType,
        ?string $role = null,
    ): array;

    /**
     * @return list<MembershipRecord>
     */
    public function membershipsFor(
        string $accountId,
        ?MemberSubjectType $subjectType = null,
    ): array;

    /**
     * @return list<MembershipRecord>
     */
    public function members(MemberSubjectType $subjectType, string $subjectId): array;

    public function hasMembership(string $accountId, MemberSubjectType $subjectType, string $subjectId): bool;

    public function hasRole(
        string $accountId,
        MemberSubjectType $subjectType,
        string $subjectId,
        string $role,
    ): bool;

    /**
     * @param  list<string>  $roles
     */
    public function hasAnyRole(
        string $accountId,
        MemberSubjectType $subjectType,
        string $subjectId,
        array $roles,
    ): bool;

    /**
     * @param  list<string>  $roles
     */
    public function hasAnyMembershipRole(
        string $accountId,
        MemberSubjectType $subjectType,
        array $roles,
    ): bool;

    /**
     * @param  list<MemberSubjectType>  $subjectTypes
     * @return array<string, bool>
     */
    public function hasAnyMembershipForTypes(string $accountId, array $subjectTypes): array;
}
