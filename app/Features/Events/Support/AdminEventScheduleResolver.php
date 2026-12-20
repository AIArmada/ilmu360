<?php

namespace App\Features\Events\Support;

use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\ScheduleKind;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\Prayer\Api\PrayerLocationData;
use App\Features\Prayer\Api\PrayerLocationResolver;
use App\Features\Prayer\Api\PrayerTargetSelector;
use App\Features\Prayer\Api\ResolvePrayerStartClockAction;
use BackedEnum;
use Carbon\Carbon;
use Illuminate\Support\Carbon as IlluminateCarbon;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-import-type PreparedAdminEventInput from AdminEventInputPreparer
 */
final readonly class AdminEventScheduleResolver
{
    public function __construct(
        private ResolvePrayerStartClockAction $resolveStartClock,
        private SubmissionTimingPolicy $timing,
        private PrayerLocationResolver $prayerLocation,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  PreparedAdminEventInput  $input
     * @param  \App\Features\Events\Models\Event  $event
     * @return array{
     *     schedule: array<string, mixed>,
     *     schedule_kind: ScheduleKind,
     *     prayer_institution_id: string|null,
     *     prayer_venue_id: string|null
     * }
     */
    public function resolve(array $data, array $input, PackageEvent $event, bool $creating): array
    {
        $state = $input['state'];
        $recordState = $input['record_state'];
        $institutionId = $input['institution_id'];
        $venueId = $input['venue_id'];
        $primaryOrganizerKind = $input['primary_organizer_kind'];
        $primaryOrganizerId = $input['organizer_id'];

        [$prayerInstitutionId, $prayerVenueId] = PrayerTargetSelector::forSave(
            $state['event_format'] ?? EventFormat::InPerson->value,
            $primaryOrganizerKind,
            $primaryOrganizerId,
            $institutionId,
            $venueId,
        );

        $prayerLocationData = $this->prayerLocation->forTargets($prayerVenueId, $prayerInstitutionId);
        $recordCountryId = $creating ? null : $this->normalizeOptionalString($recordState['submission_country_id'] ?? null);
        $stateCountryId = $this->normalizeOptionalString($state['submission_country_id'] ?? null);
        $explicitCountry = $creating
            ? array_key_exists('submission_country_id', $data)
            : $stateCountryId !== $recordCountryId;
        $explicitCountryIso = $explicitCountry
            ? $this->timing->countryIso2ForId($state['submission_country_id'] ?? null)
            : null;
        $targetsChanged = $creating || $this->prayerTargetsChanged($state, $recordState);
        $prayerCountryIso = $this->prayerCountryIso(
            $prayerLocationData,
            $explicitCountryIso,
            $targetsChanged,
            $creating ? null : $this->pinnedPrayerCountry($event),
        );

        $timezone = $this->normalizeRequiredString($state['timezone'] ?? $event->timezone, 'Asia/Kuala_Lumpur');

        $preserveTiming = ! $creating
            && $event->starts_at !== null
            && $this->timingInputsUnchanged($state, $recordState, $timezone);

        $this->assertCalendarEligibility($state, $timezone, $prayerCountryIso);

        $resolvedStart = $preserveTiming
            ? $this->persistedStartClock($event, $timezone)
            : $this->resolveProviderStartClock($state, $prayerLocationData, $prayerCountryIso);

        $persistence = AdminEventTimeMapper::normalizeForPersistence(array_merge($state, [
            'resolved_start_clock' => $resolvedStart['clock'] ?? null,
            'resolved_start_date' => $resolvedStart['date'] ?? null,
            'resolved_start_instant' => $resolvedStart['starts_at'] ?? null,
            'prayer_source' => $resolvedStart['source'] ?? null,
            'prayer_fetched_at' => $resolvedStart['fetched_at'] ?? null,
            'prayer_zone' => $resolvedStart['zone'] ?? null,
            'prayer_lat' => $resolvedStart['lat'] ?? null,
            'prayer_lng' => $resolvedStart['lng'] ?? null,
        ]));
        $schedule = [
            'starts_at' => $persistence['starts_at'] ?? null,
            'ends_at' => $persistence['ends_at'] ?? null,
            'timezone' => $timezone,
            'timing_mode' => $persistence['timing_mode'] ?? null,
            'prayer_reference' => $persistence['prayer_reference'] ?? null,
            'prayer_offset' => $persistence['prayer_offset'] ?? null,
            'prayer_display_text' => $persistence['prayer_display_text'] ?? null,
            'prayer_source' => $persistence['prayer_source'] ?? null,
            'prayer_fetched_at' => $persistence['prayer_fetched_at'] ?? null,
            'prayer_zone' => $persistence['prayer_zone'] ?? null,
            'prayer_lat' => $persistence['prayer_lat'] ?? null,
            'prayer_lng' => $persistence['prayer_lng'] ?? null,
            'prayer_country' => $resolvedStart['country'] ?? $prayerCountryIso,
        ];

        if ($preserveTiming) {
            $schedule['starts_at'] = $event->starts_at;
            $schedule['ends_at'] = $event->ends_at;

            $schedule['prayer_reference'] = $event->prayer_reference;
            $schedule['prayer_offset'] = $event->prayer_offset;
            $schedule['prayer_display_text'] = $event->prayer_display_text;

            $prayerMeta = $event->timeExpressions
                ->first(fn ($expression): bool => $expression->anchor_type === 'prayer')
                ?->metadata['prayer'] ?? null;

            if (is_array($prayerMeta)) {
                $schedule['prayer_source'] = $prayerMeta['source'] ?? $schedule['prayer_source'];
                $schedule['prayer_fetched_at'] = $prayerMeta['fetched_at'] ?? $schedule['prayer_fetched_at'];
                $schedule['prayer_zone'] = $prayerMeta['zone'] ?? $schedule['prayer_zone'];
                $schedule['prayer_lat'] = $prayerMeta['lat'] ?? $schedule['prayer_lat'];
                $schedule['prayer_lng'] = $prayerMeta['lng'] ?? $schedule['prayer_lng'];
                $schedule['prayer_country'] = $prayerMeta['country'] ?? $schedule['prayer_country'];
            }
        }
        $scheduleKind = ScheduleKind::tryFrom((string) ($state['schedule_kind'] ?? $event->schedule_kind)) ?? ScheduleKind::Single;

        return [
            'schedule' => $schedule,
            'schedule_kind' => $scheduleKind,
            'prayer_institution_id' => $prayerInstitutionId,
            'prayer_venue_id' => $prayerVenueId,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $recordState
     */
    private function timingInputsUnchanged(array $state, array $recordState, string $timezone): bool
    {
        $left = AdminEventTimeMapper::normalizeEventDateString($state['event_date'] ?? null, $timezone);
        $right = AdminEventTimeMapper::normalizeEventDateString($recordState['event_date'] ?? null, $timezone);

        if ($left !== $right) {
            return false;
        }

        return array_all(['prayer_time', 'custom_time', 'end_time', 'end_date', 'timezone', 'institution_id', 'venue_id', 'event_format', 'primary_organizer_id', 'submission_country_id'], fn ($key) => $this->normalizeTimingScalar($state[$key] ?? null) === $this->normalizeTimingScalar($recordState[$key] ?? null));
    }

    private function normalizeTimingScalar(mixed $value): ?string
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  \App\Features\Events\Models\Event  $event
     * @return array{clock: string, date: string, starts_at: string}
     */
    private function persistedStartClock(PackageEvent $event, string $timezone): array
    {
        $startsAt = Carbon::parse($event->starts_at)->setTimezone($timezone);

        return [
            'clock' => $startsAt->format('H:i'),
            'date' => $startsAt->toDateString(),
            'starts_at' => Carbon::parse($event->starts_at)->utc()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{clock: string, date: string, starts_at: string, source: string, fetched_at: string, zone: string|null, lat: float|null, lng: float|null, country: string}|null
     */
    private function resolveProviderStartClock(array $state, PrayerLocationData $location, string $countryIso): ?array
    {
        $prayerTime = EventPrayerTime::tryFrom((string) ($state['prayer_time'] ?? ''));
        $timezone = (string) ($state['timezone'] ?? 'Asia/Kuala_Lumpur');
        $eventDate = AdminEventTimeMapper::normalizeEventDateString($state['event_date'] ?? null, $timezone);

        if (! $prayerTime instanceof EventPrayerTime || $eventDate === null) {
            return null;
        }

        return $this->resolveStartClock->handle(
            countryCode: $countryIso,
            date: $eventDate,
            timezone: $timezone,
            prayerTime: $prayerTime,
            latitude: $location->latitude,
            longitude: $location->longitude,
            stateCode: $location->stateCode,
            districtCandidates: $location->districtCandidates,
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function assertCalendarEligibility(array $state, string $timezone, string $countryIso): void
    {
        $prayerTime = EventPrayerTime::tryFrom((string) ($state['prayer_time'] ?? ''));

        if (! $prayerTime instanceof EventPrayerTime) {
            return;
        }

        $eventDate = AdminEventTimeMapper::normalizeEventDateString($state['event_date'] ?? null, $timezone);

        if ($eventDate === null) {
            return;
        }

        $this->timing->assertPrayerDateIsAllowed(
            $prayerTime,
            IlluminateCarbon::parse($eventDate, $timezone),
            $timezone,
            '',
            $countryIso,
        );
    }

    private function prayerCountryIso(PrayerLocationData $location, ?string $explicitCountryIso, bool $targetsChanged, ?string $pinnedCountryIso): string
    {
        $addressCountry = $location->countryCode;
        $addressCountry = is_string($addressCountry) && trim($addressCountry) !== '' ? $addressCountry : null;

        if ($explicitCountryIso !== null) {
            if ($addressCountry !== null && strtoupper($addressCountry) !== strtoupper($explicitCountryIso)) {
                throw ValidationException::withMessages([
                    'submission_country_id' => __('Negara yang dipilih tidak sepadan dengan lokasi yang dipilih.'),
                ]);
            }

            return $explicitCountryIso;
        }

        if ($targetsChanged) {
            return $addressCountry ?? $pinnedCountryIso ?? 'MY';
        }

        return $pinnedCountryIso ?? $addressCountry ?? 'MY';
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $recordState
     */
    private function prayerTargetsChanged(array $state, array $recordState): bool
    {
        return array_any(['event_format', 'primary_organizer_id', 'institution_id', 'venue_id'], fn ($key) => $this->normalizeTimingScalar($state[$key] ?? null) !== $this->normalizeTimingScalar($recordState[$key] ?? null));
    }

    /** @param  \App\Features\Events\Models\Event  $event */
    private function pinnedPrayerCountry(PackageEvent $event): ?string
    {
        $event->loadMissing('timeExpressions');

        $country = $event->timeExpressions
            ->first(fn ($expression): bool => $expression->anchor_type === 'prayer'
                && $expression->event_occurrence_id === null
                && $expression->event_session_id === null)
            ?->metadata['prayer']['country'] ?? null;

        return is_string($country) && trim($country) !== '' ? $country : null;
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function normalizeRequiredString(mixed $value, string $fallback): string
    {
        return $this->normalizeOptionalString($value) ?? $fallback;
    }
}
