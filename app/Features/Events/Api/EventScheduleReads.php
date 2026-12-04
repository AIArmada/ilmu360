<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

use App\Features\Events\Api\Data\AdminEventCard;
use App\Features\Events\Api\Data\InstitutionDashboardEventCard;
use App\Features\Events\Api\Data\OrganizationWorkspaceEvent;
use App\Features\Events\Api\Data\PersonDashboardEventPage;
use App\Features\Events\Api\Data\PlannerEventCard;
use Carbon\CarbonInterface;

/**
 * Scalar event-schedule reads owned by the Events feature.
 *
 * Ordinary cross-owner reads return immutable rows, counts and page metadata.
 * All inputs and outputs at this boundary are scalar or immutable values.
 */
interface EventScheduleReads
{
    /**
     * Public event candidates matching the owner-applied parent filters, with
     * immutable eligible schedule facts for Discovery's leaf-level filters.
     *
     * @param  array<string, mixed>  $filters
     */
    public function publicScheduleFactSet(?string $query, array $filters): EventScheduleFactSet;

    /**
     * Public schedule facts whose parent event and eagerly-loaded occurrences
     * both satisfy the occurrence window so expression filters never load
     * out-of-window occurrences into PHP.
     *
     * @param  array<string, mixed>  $parentFilters
     * @param  array<string, mixed>  $timeFilters
     */
    public function publicScheduleFactSetForWindow(?string $query, array $parentFilters, array $timeFilters): EventScheduleFactSet;

    /**
     * Page of public occurrence ids matching the owner-applied filters,
     * ordered like {@see \App\Features\Events\Services\PublicScheduleDiscoveryService::compareByTime()}.
     *
     * @param  array<string, mixed>  $filters
     * @return array{rows: list<array{event_id: string, occurrence_id: string}>, total: int, has_matching_events: bool}
     */
    public function paginatePublicScheduleOccurrences(
        ?string $query,
        array $filters,
        int $page,
        int $perPage,
        string $sort = 'time',
    ): array;

    /**
     * Featured public occurrences for the homepage.
     *
     * @return list<array{event_id: string, occurrence_id: string}>
     */
    public function homepageFeaturedOccurrences(int $limit = 9): array;

    /**
     * Upcoming public occurrences for events followed by the supplied ids.
     *
     * @param  list<string>  $personIds
     * @param  list<string>  $institutionIds
     * @param  list<string>  $referenceIds
     * @param  list<string>  $excludeOccurrenceIds
     * @return list<array{event_id: string, occurrence_id: string}>
     */
    public function homepageFollowedOccurrences(
        array $personIds,
        array $institutionIds,
        array $referenceIds,
        CarbonInterface $startsBeforeUtc,
        array $excludeOccurrenceIds = [],
        int $limit = 50,
    ): array;

    /**
     * Homepage candidate events: featured occurrences plus events followed by
     * the supplied person, institution or reference ids.
     *
     * @param  list<string>  $personIds
     * @param  list<string>  $institutionIds
     * @param  list<string>  $referenceIds
     */
    public function homepageScheduleFacts(
        array $personIds,
        array $institutionIds,
        array $referenceIds,
    ): EventScheduleFactSet;

    /**
     * Schedule facts for page-owned event ids. Discovery uses only ids from
     * its input models; Events owns the query and eligibility policy.
     *
     * @param  list<string>  $eventIds
     * @param  array<string, float>  $distanceByEventId
     */
    public function scheduleFactsForEventIds(array $eventIds, array $distanceByEventId = []): EventScheduleFactSet;

    /**
     * Event ids matched by the homepage follow predicates, used to order the
     * non-featured homepage selection.
     *
     * @param  list<string>  $personIds
     * @param  list<string>  $institutionIds
     * @param  list<string>  $referenceIds
     * @return list<string>
     */
    public function homepageFollowedEventIds(
        array $personIds,
        array $institutionIds,
        array $referenceIds,
    ): array;

    /**
     * Immutable event identity for share URL construction.
     *
     * @return array{id: string, slug: string, title: string}|null
     */
    public function shareIdentityBySlug(string $slug): ?array;

    /** @return array{id: string, title: string}|null */
    public function shareIdentityById(string $eventId): ?array;

    /**
     * Upcoming first, falling back to the institution's most recent events.
     *
     * @return list<InstitutionDashboardEventCard>
     */
    public function recentInstitutionEventCards(string $institutionId, int $limit): array;

    /**
     * Pending institution events matching dashboard filters.
     *
     * @return list<InstitutionDashboardEventCard>
     */
    public function pendingInstitutionEventCards(
        string $institutionId,
        string $search,
        string $status,
        string $visibility,
        int $limit,
    ): array;

    /** @return list<OrganizationWorkspaceEvent> */
    public function organizationWorkspaceEvents(string $ownerType, string $ownerId, int $limit): array;

    public function personDashboardEventsPage(
        string $personId,
        string $search,
        string $status,
        int $perPage,
        int $page,
    ): PersonDashboardEventPage;

    /**
     * Counts for a person's event workspace, including private and draft rows.
     *
     * @return array{total: int, upcoming: int, needs_attention: int}
     */
    public function personDashboardEventStats(string $personId): array;

    /** @param list<string> $eventIds
     * @return list<PlannerEventCard>
     */
    public function plannerEventCardsForIds(array $eventIds, bool $activeOnly): array;

    /**
     * @param  list<string>  $savedIds
     * @param  list<string>  $goingIds
     * @return array{items: list<array{event: PlannerEventCard, roles: list<string>}>, total: int}
     */
    public function plannerMajlisPage(array $savedIds, array $goingIds, int $page, int $perPage, ?string $upcomingFromUtc = null, bool $upcomingFirst = false, int $skip = 0): array;

    /**
     * @param  list<string>  $savedIds
     * @param  list<string>  $goingIds
     */
    public function plannerMajlisCount(array $savedIds, array $goingIds, ?string $upcomingFromUtc = null): int;

    /** @param list<string> $excludedEventIds */
    public function recommendedPlannerEventCard(array $excludedEventIds, string $fromUtc): ?PlannerEventCard;

    /** @param list<string> $eventIds
     * @return list<AdminEventCard>
     */
    public function adminEventCardsForIds(array $eventIds): array;

    /**
     * Active events for the supplied ids, in starts_at order.
     *
     * @param  list<string>  $eventIds
     * @return array{
     *     items: list<array<string, mixed>>,
     *     page: int,
     *     per_page: int,
     *     has_more: bool,
     *     next_page: int|null
     * }
     */
    public function activeEventsForIds(array $eventIds, int $page, int $perPage): array;

    /**
     * @param  list<string>  $institutionIds
     * @return array<string, array{total: int, public: int}>
     */
    public function institutionEventCounts(array $institutionIds): array;

    /**
     * @return array{
     *     items: list<array<string, mixed>>,
     *     page: int,
     *     per_page: int,
     *     total: int,
     *     last_page: int
     * }
     */
    public function institutionEventsPage(
        string $institutionId,
        string $search,
        string $status,
        string $visibility,
        string $sort,
        int $perPage,
        int $page,
    ): array;

    /**
     * @param  list<string>  $institutionIds
     * @return array<string, array{
     *     events_count: int,
     *     next_event: array{slug: string, title: string, starts_at: string}|null
     * }>
     */
    public function institutionDirectoryFacts(array $institutionIds): array;

    public function eventStatus(string $eventId): ?string;

    public function isPubliclyReachable(string $eventId): bool;

    public function eventTable(): string;

    public function keyPersonTable(): string;

    public function seriesTable(): string;

    public function institutionRegistrationCount(string $institutionId): int;

    /**
     * Distinct speakers on the institution's upcoming public events.
     */
    public function institutionSpeakerCount(string $institutionId): int;

    /**
     * Institution event counts by category, keyed by institution id.
     *
     * @param  list<string>  $institutionIds
     * @return array<string, array{total: int, public: int, upcoming: int, draft: int, pending: int}>
     */
    public function institutionEventStats(array $institutionIds): array;

    /**
     * Public event counts for reference directory families.
     *
     * @param  array<string, list<string>>  $referenceFamilies  Family reference ids keyed by directory root id.
     * @return array<string, int>
     */
    public function publicEventCountsForReferenceFamilies(array $referenceFamilies): array;

    /**
     * Next upcoming event identity and upcoming-occurrence count per reference family.
     *
     * @param  array<string, list<string>>  $referenceFamilies  Family reference ids keyed by directory root id.
     * @return array<string, array{next_event_id: ?string, next_event_slug: ?string, next_event_title: ?string, next_event_starts_at: ?string, upcoming_events_count: int}>
     */
    public function referenceDirectoryFacts(array $referenceFamilies): array;

    /**
     * Upcoming event counts and next speaker event per person id.
     *
     * @param  list<string>  $personIds
     * @return array<string, array{
     *     events_count: int,
     *     next_event_slug: ?string,
     *     next_event_title: ?string,
     *     next_event_starts_at: ?string
     * }>
     */
    public function personDirectoryFacts(array $personIds): array;

    /**
     * Person ids with at least one upcoming public speaker occurrence.
     *
     * @return list<string>
     */
    public function upcomingSpeakerPersonIds(): array;

    /**
     * Active public event counts keyed by default venue id.
     *
     * @param  list<string>  $venueIds
     * @return array<string, int>
     */
    public function venueEventCounts(array $venueIds): array;
}
