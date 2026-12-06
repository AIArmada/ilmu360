<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Services;

use App\Features\ShareTracking\Api\Data\ShareTrackingLinkData;
use App\Features\ShareTracking\Api\Data\ShareTrackingOutcomeData;
use App\Features\ShareTracking\Api\Data\ShareTrackingVisitData;
use App\Features\ShareTracking\Api\ShareTrackingAnalytics;
use App\Features\ShareTracking\Services\Analytics\AffiliatesShareTrackingAnalyticsService;
use App\Features\ShareTracking\Services\Analytics\ShareTrackingLinkReport;
use App\Models\User;
use App\Shared\Auth\AccountActor;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

final readonly class ShareTrackingAnalyticsService implements ShareTrackingAnalytics
{
    public function __construct(
        private AffiliatesShareTrackingAnalyticsService $affiliates,
    ) {}

    /**
     * @return array{
     *     outbound_shares: int,
     *     visits: int,
     *     distinct_browsers: int,
     *     signups: int,
     *     event_registrations: int,
     *     event_checkins: int,
     *     event_submissions: int,
     *     total_outcomes: int
     * }
     */
    public function summaryForAccount(AccountActor $account): array
    {
        $user = $account instanceof User
            ? $account
            : User::query()->findOrFail($account->actorId());

        return $this->affiliates->summaryForUser($user);
    }

    /**
     * @return Collection<int, array{
     *     provider: string,
     *     label: string,
     *     outbound_shares: int,
     *     visits: int,
     *     distinct_browsers: int,
     *     outcomes: int,
     *     signups: int,
     *     event_registrations: int,
     *     event_checkins: int,
     *     event_submissions: int
     * }>
     */
    public function providerBreakdownForUser(User $user): Collection
    {
        return $this->affiliates->providerBreakdownForUser($user);
    }

    /**
     * @param  Collection<int, ShareTrackingLinkData>|null  $links
     * @return Collection<int, array{
     *     subject_type: string,
     *     label: string,
     *     links: int,
     *     visits: int,
     *     signups: int,
     *     event_registrations: int,
     *     event_checkins: int,
     *     event_submissions: int,
     *     total_outcomes: int
     * }>
     */
    public function subjectSummariesForUser(User $user, ?Collection $links = null): Collection
    {
        return ($links ?? $this->linksForUser($user))
            ->groupBy(fn (ShareTrackingLinkData $link): string => $link->subjectType)
            ->map(fn (Collection $links, string $subjectType): array => [
                'subject_type' => $subjectType,
                'label' => $this->subjectTypeLabel($subjectType),
                'links' => $links->count(),
                'visits' => (int) $links->sum(fn (ShareTrackingLinkData $link): int => $link->visitsCount),
                'signups' => (int) $links->sum(fn (ShareTrackingLinkData $link): int => $link->signupsCount),
                'event_registrations' => (int) $links->sum(fn (ShareTrackingLinkData $link): int => $link->eventRegistrationsCount),
                'event_checkins' => (int) $links->sum(fn (ShareTrackingLinkData $link): int => $link->eventCheckinsCount),
                'event_submissions' => (int) $links->sum(fn (ShareTrackingLinkData $link): int => $link->eventSubmissionsCount),
                'total_outcomes' => (int) $links->sum(fn (ShareTrackingLinkData $link): int => $link->outcomesCount),
            ])
            ->sortByDesc('visits')
            ->values();
    }

    /**
     * @param  Collection<int, ShareTrackingLinkData>|null  $links
     * @return Collection<int, array{
     *     subject_type: string,
     *     subject_key: string,
     *     title_snapshot: string,
     *     type_label: string,
     *     links: int,
     *     visits: int,
     *     signups: int,
     *     event_registrations: int,
     *     event_checkins: int,
     *     event_submissions: int,
     *     total_outcomes: int
     * }>
     */
    public function topSubjectsForUser(User $user, int $limit = 5, ?Collection $links = null): Collection
    {
        return ($links ?? $this->linksForUser($user))
            ->groupBy(fn (ShareTrackingLinkData $link): string => $link->subjectKey)
            ->map(function (Collection $links, string $subjectKey): array {
                /** @var ShareTrackingLinkData $first */
                $first = $links->first();

                return [
                    'subject_type' => $first->subjectType,
                    'subject_key' => $subjectKey,
                    'title_snapshot' => $first->titleSnapshot,
                    'type_label' => $this->subjectTypeLabel($first->subjectType),
                    'links' => $links->count(),
                    'visits' => (int) $links->sum(fn (ShareTrackingLinkData $link): int => $link->visitsCount),
                    'signups' => (int) $links->sum(fn (ShareTrackingLinkData $link): int => $link->signupsCount),
                    'event_registrations' => (int) $links->sum(fn (ShareTrackingLinkData $link): int => $link->eventRegistrationsCount),
                    'event_checkins' => (int) $links->sum(fn (ShareTrackingLinkData $link): int => $link->eventCheckinsCount),
                    'event_submissions' => (int) $links->sum(fn (ShareTrackingLinkData $link): int => $link->eventSubmissionsCount),
                    'total_outcomes' => (int) $links->sum(fn (ShareTrackingLinkData $link): int => $link->outcomesCount),
                ];
            })
            ->sort(fn (array $left, array $right): int => [
                $right['total_outcomes'],
                $right['visits'],
                $right['event_checkins'],
                $right['event_registrations'],
            ] <=> [
                $left['total_outcomes'],
                $left['visits'],
                $left['event_checkins'],
                $left['event_registrations'],
            ])
            ->take($limit)
            ->values();
    }

    /**
     * @return Collection<int, ShareTrackingLinkData>
     */
    public function linksForUser(
        User $user,
        string $sort = 'recent',
        ?string $subjectType = null,
        string $status = 'all',
        string $outcomeType = 'all',
    ): Collection {
        return $this->affiliates->linksForUser($user, $sort, $subjectType, $status, $outcomeType);
    }

    /**
     * @return Collection<int, ShareTrackingOutcomeData>
     */
    public function recentOutcomesForUser(User $user, int $limit = 12): Collection
    {
        return $this->affiliates->recentOutcomesForUser($user, $limit);
    }

    public function trackedUrlForUser(User $user, string $linkId): ?string
    {
        return $this->affiliates->trackedUrlForUser($user, $linkId);
    }

    public function findLinkForUser(User $user, string $linkId): ?ShareTrackingLinkData
    {
        return $this->affiliates->findLinkForUser($user, $linkId);
    }

    /**
     * @return array{
     *     outbound_shares: int,
     *     visits: int,
     *     distinct_browsers: int,
     *     outcomes: int,
     *     signups: int,
     *     event_registrations: int,
     *     event_checkins: int,
     *     event_submissions: int
     * }
     */
    public function summaryForLink(User $user, ShareTrackingLinkData $link): array
    {
        return $this->affiliates->summaryForLink($user, $link);
    }

    /**
     * @return Collection<int, array{
     *     provider: string,
     *     label: string,
     *     outbound_shares: int,
     *     visits: int,
     *     distinct_browsers: int,
     *     outcomes: int,
     *     signups: int,
     *     event_registrations: int,
     *     event_checkins: int,
     *     event_submissions: int
     * }>
     */
    public function providerBreakdownForLink(User $user, ShareTrackingLinkData $link): Collection
    {
        return $this->affiliates->providerBreakdownForLink($user, $link);
    }

    /**
     * @return Collection<int, array{date: string, visits: int, outcomes: int, signups: int, event_registrations: int, event_checkins: int, event_submissions: int}>
     */
    public function dailyPerformanceForLink(User $user, ShareTrackingLinkData $link, int $days = 14, ?string $timezone = null): Collection
    {
        return $this->affiliates->dailyPerformanceForLink($user, $link, $days, $timezone);
    }

    /**
     * @return Collection<int, array{outcome_type: string, label: string, count: int}>
     */
    public function outcomeBreakdownForLink(User $user, ShareTrackingLinkData $link): Collection
    {
        return $this->affiliates->outcomeBreakdownForLink($user, $link);
    }

    /**
     * @return Collection<int, ShareTrackingVisitData>
     */
    public function recentVisitsForLink(User $user, ShareTrackingLinkData $link, int $limit = 20): Collection
    {
        return $this->affiliates->recentVisitsForLink($user, $link, $limit);
    }

    /**
     * @return Collection<int, ShareTrackingOutcomeData>
     */
    public function recentOutcomesForLink(User $user, ShareTrackingLinkData $link, int $limit = 20): Collection
    {
        return $this->affiliates->recentOutcomesForLink($user, $link, $limit);
    }

    /**
     * @return array{
     *     first_seen_at: CarbonInterface|null,
     *     last_visit_at: CarbonInterface|null,
     *     last_outcome_at: CarbonInterface|null,
     *     latest_activity_at: CarbonInterface|null
     * }
     */
    public function activityWindowForLink(User $user, ShareTrackingLinkData $link): array
    {
        return $this->affiliates->activityWindowForLink($user, $link);
    }

    public function linkDetailReport(User $user, ShareTrackingLinkData $link, int $days = 14, ?string $timezone = null, int $limit = 20): ShareTrackingLinkReport
    {
        return $this->affiliates->linkDetailReport($user, $link, $days, $timezone, $limit);
    }

    private function subjectTypeLabel(string $subjectType): string
    {
        return match ($subjectType) {
            'event' => __('Events'),
            'institution' => __('Institutions'),
            'person' => __('Speakers'),
            'series' => __('Series'),
            'reference' => __('References'),
            'search' => __('Search Results'),
            default => __('Pages'),
        };
    }
}
