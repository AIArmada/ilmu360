<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

use App\Features\Events\Api\Data\PublicScheduleRenderedCard;
use Carbon\CarbonInterface;

/** Schedule sections return immutable rendered card values, never Eloquent models. */
interface EventSchedulePageData
{
    /**
     * @return array{upcoming: list<PublicScheduleRenderedCard>, past: list<PublicScheduleRenderedCard>, upcoming_total: int, past_total: int, upcoming_overall_total: int, past_overall_total: int}
     */
    public function forInstitution(
        string $institutionId, int $upcomingLimit, int $pastLimit,
        ?CarbonInterface $rangeFrom = null, ?CarbonInterface $rangeTo = null,
        ?string $viewerId = null,
    ): array;

    /**
     * Speaker-specific public schedule, filtered to visible involvements.
     *
     * @return array{upcoming: list<PublicScheduleRenderedCard>, past: list<PublicScheduleRenderedCard>, upcoming_total: int, past_total: int, upcoming_overall_total: int, past_overall_total: int}
     */
    public function forPerson(
        string $personId,
        int $upcomingLimit,
        int $pastLimit,
        ?CarbonInterface $rangeFrom = null,
        ?CarbonInterface $rangeTo = null,
        ?string $viewerId = null,
    ): array;

    /**
     * @param  list<string>  $referenceIds
     * @return array{upcoming: list<PublicScheduleRenderedCard>, past: list<PublicScheduleRenderedCard>, upcoming_total: int, past_total: int, upcoming_overall_total: int, past_overall_total: int}
     */
    public function forReferenceFamily(
        array $referenceIds, int $upcomingLimit, int $pastLimit,
        ?CarbonInterface $rangeFrom = null, ?CarbonInterface $rangeTo = null,
        ?string $viewerId = null,
    ): array;
}
