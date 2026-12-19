<?php

declare(strict_types=1);

namespace App\Features\Organizations\Api;

/**
 * Membership-aware access boundary for organizations.
 *
 * The package organization tables remain canonical; this contract only exposes
 * scalar identity, discovery and authorization to other features.
 */
interface OrganizationAccess
{
    public function current(): ?OrganizationSummary;

    /**
     * Organization by primary key or public slug.
     */
    public function find(string $identifier): ?OrganizationSummary;

    /**
     * Organization by primary key or slug, only when the account is a member.
     */
    public function findForAccount(string $accountId, string $identifier): ?OrganizationSummary;

    /**
     * Organizations the account is a member of, ordered by name.
     *
     * @return list<OrganizationSummary>
     */
    public function accessibleFor(string $accountId): array;

    public function can(string $accountId, string $organizationId, string $ability): bool;

    public function canCreateEvent(string $accountId, string $organizationId): bool;

    /**
     * Authorize event creation for the organization.
     *
     * Implementations throw an authorization failure when the account is not
     * an active member of a non-suspended organization.
     */
    public function authorizeCreateEvent(string $accountId, string $organizationId): void;
}
