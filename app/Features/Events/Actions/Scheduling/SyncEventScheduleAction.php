<?php

namespace App\Features\Events\Actions\Scheduling;

use AIArmada\Events\Data\EventTimeExpressionWrite;
use AIArmada\Events\Data\ScheduleKind;
use AIArmada\Events\Features\Catalog\Actions\SyncEventTimeExpressionAction;
use AIArmada\Events\Features\Catalog\Actions\SyncPrimaryEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Support\AdminEventTimeMapper;
use App\Features\Prayer\Api\HardcodedPrayerFallback;
use Carbon\CarbonInterface;

/**
 * Prayer-expression adapter over the generic primary-occurrence writer.
 *
 * Occurrence persistence, lifecycle transitions, and owner guards live in
 * the events package; this action only maps the application prayer
 * TimingMode onto the event-level time expression.
 */
final readonly class SyncEventScheduleAction
{
    public function __construct(
        private SyncPrimaryEventOccurrenceAction $syncPrimaryOccurrence,
        private SyncEventTimeExpressionAction $timeExpressions,
    ) {}

    public function execute(
        PackageEvent $event,
        ScheduleKind $scheduleKind,
        ?CarbonInterface $startsAt = null,
        ?CarbonInterface $endsAt = null,
        ?string $timezone = null,
        ?TimingMode $timingMode = null,
        ?string $prayerReference = null,
        ?int $prayerOffset = null,
        ?string $prayerDisplayText = null,
        ?string $prayerSource = null,
        ?string $prayerFetchedAt = null,
        ?string $prayerZone = null,
        ?string $prayerDate = null,
        ?float $prayerLat = null,
        ?float $prayerLng = null,
        ?string $prayerVenueId = null,
        ?string $prayerInstitutionId = null,
        ?string $prayerCountry = null,
    ): void {
        $attributes = ['schedule_kind' => $scheduleKind];

        if ($startsAt instanceof CarbonInterface) {
            $attributes['starts_at'] = $startsAt;
            $attributes['ends_at'] = $endsAt;

            if ($timezone !== null) {
                $attributes['timezone'] = $timezone;
            }
        }
        $occurrence = $event->getConnection()->transaction(function () use ($event, $attributes, $startsAt, $timingMode, $prayerOffset, $prayerReference, $prayerDisplayText, $prayerSource, $prayerFetchedAt, $prayerZone, $prayerDate, $prayerLat, $prayerLng, $prayerVenueId, $prayerInstitutionId, $prayerCountry) {
            $synced = $this->syncPrimaryOccurrence->handle($event, $attributes);

            if ($timingMode === TimingMode::PrayerRelative) {
                $offsetMinutes = $prayerOffset ?? 5;

                $metadata = array_filter([
                    'source' => $prayerSource ?? HardcodedPrayerFallback::SOURCE,
                    'fetched_at' => $prayerFetchedAt ?? now()->toIso8601String(),
                    'country' => $prayerCountry,
                    'zone' => $prayerZone,
                    'prayer_date' => AdminEventTimeMapper::normalizePrayerDateString($prayerDate),
                    'lat' => $prayerLat,
                    'lng' => $prayerLng,
                    'venue_id' => $prayerVenueId,
                    'institution_id' => $prayerInstitutionId,
                ], static fn (mixed $value): bool => $value !== null);

                $this->timeExpressions->handle($event, 'prayer', new EventTimeExpressionWrite(
                    timeMode: 'prayer_relative',
                    anchorCode: $prayerReference,
                    relation: $offsetMinutes < 0 ? 'before' : 'after',
                    offsetMinutes: abs($offsetMinutes),
                    displayLabel: $prayerDisplayText,
                    resolverClass: (string) config('events.time_expressions.resolver'),
                    resolvedStartsAt: $startsAt,
                    metadata: ['prayer' => $metadata],
                ));
            } else {
                $this->timeExpressions->handle($event, 'prayer', null);
            }

            return $synced;
        });
        $event->schedule_kind = $scheduleKind;
        $event->unsetRelation('primaryOccurrence');

        if ($occurrence instanceof EventOccurrence) {
            $event->setRelation('primaryOccurrence', $occurrence);
        }
    }
}
