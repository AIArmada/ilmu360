<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Changes;

use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use App\Features\Events\Api\Data\EventChangeAssessment;
use App\Features\Events\Api\Data\EventCommitmentSnapshot;
use App\Features\Events\Models\Event;
use App\Features\Events\Services\CaptureEventCommitmentSnapshot;
use App\Features\Events\Services\EventChangePolicy;
use App\Features\Events\Services\EventExposureProtection;
use App\Features\Events\Services\ProjectEventCommitmentChanges;
use App\Features\Events\Services\ResolveEventChangeAudience;
use Carbon\CarbonImmutable;

final readonly class PreviewEventChangeAction
{
    public function __construct(
        private CaptureEventCommitmentSnapshot $capture,
        private EventExposureProtection $protection,
        private ProjectEventCommitmentChanges $projector,
        private EventChangePolicy $policy,
        private ResolveEventChangeAudience $audience,
    ) {}

    /**
     * @param  array<string, mixed>  $changes
     */
    public function handle(Event $event, array $changes): EventChangeAssessment
    {
        $baseline = $this->protection->baseline($event);
        $protected = $baseline instanceof EventCommitmentSnapshot || $this->protection->isProtected($event);
        $before = $this->capture->capture($event, $baseline, $protected);
        $after = $this->projector->project($before, $changes);

        return $this->policy->assess($before, $after, $this->audience->resolve($event));
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function handleScheduleScope(
        Event $event,
        EventOccurrence|EventSession $scope,
        array $changes,
    ): EventChangeAssessment {
        $baseline = $this->protection->baseline($event);
        $captured = $this->capture->capture($event, $baseline);
        $timezone = $scope->timezone ?: $captured->timezone;
        $startsAt = $scope->starts_at?->utc();
        $endsAt = $scope->ends_at?->utc();
        $localDate = EventCommitmentSnapshot::localDateOf($startsAt, $timezone);
        $primary = $scope instanceof EventOccurrence && $scope->is($event->primaryOccurrence);

        $before = $captured->with([
            'title' => $scope->title,
            'timezone' => $timezone,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'local_date' => $localDate,
            'baseline_starts_at' => $primary ? $captured->baselineStartsAt : $startsAt,
            'baseline_ends_at' => $primary ? $captured->baselineEndsAt : $endsAt,
            'baseline_local_date' => $primary ? $captured->baselineLocalDate : $localDate,
            'started' => ($startsAt !== null && $startsAt->lessThanOrEqualTo(CarbonImmutable::now()))
                || in_array((string) $scope->status, ['live', 'completed', 'archived', 'cancelled'], true),
            'visibility' => $scope->visibility,
            'capacity' => $scope->capacity,
            'delivery_mode' => $scope->delivery_mode,
            'pricing_mode' => $scope->getRawOriginal('pricing_mode'),
            'registration_mode' => $scope->getRawOriginal('registration_mode'),
        ]);
        $after = $this->projector->project($before, $changes);

        return $this->policy->assess($before, $after, $this->audience->resolve($event));
    }
}
