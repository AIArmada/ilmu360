<?php

declare(strict_types=1);

namespace App\Features\Events\Support;

use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressFormState;
use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Prayer\Api\EventPrayerTime;
use Carbon\CarbonInterface;
use Throwable;

final class EventListingFilterState
{
    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'search' => null,
            'saved_only' => null,
            'going_only' => null,
            'country_id' => null,
            'state_id' => null,
            'area_assignments' => [],
            'language_codes' => [],
            'event_category_ids' => [],
            'gender' => null,
            'age_group' => [],
            'children_allowed' => null,
            'is_muslim_only' => null,
            'institution_id' => null,
            'person_ids' => [],
            'key_person_roles' => [],
            'person_in_charge_ids' => [],
            'person_in_charge_search' => null,
            'person_name_search' => null,
            'moderator_ids' => [],
            'imam_ids' => [],
            'khatib_ids' => [],
            'bilal_ids' => [],
            'discipline_tag_ids' => [],
            'domain_tag_ids' => [],
            'source_tag_ids' => [],
            'issue_tag_ids' => [],
            'reference_ids' => [],
            'starts_after' => null,
            'starts_before' => null,
            'date_shortcut' => 'all',
            'time_scope' => 'upcoming',
            'prayer_time' => [],
            'timing_mode' => null,
            'starts_time_from' => null,
            'starts_time_until' => null,
            'event_format' => [],
            'has_event_url' => null,
            'has_live_url' => null,
            'has_end_time' => null,
            'lat' => null,
            'lng' => null,
            'radius_km' => 15,
            'sort' => 'time',
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function fromUrl(array $raw): array
    {
        return self::normalize($raw, false);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function fromControls(array $raw): array
    {
        return self::normalize($raw, true);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private static function normalize(array $raw, bool $fromControls): array
    {
        $defaults = self::defaults();

        $normalized = array_replace($defaults, $raw);

        $languageCodes = self::normalizeStringArray($normalized['language_codes'] ?? []);

        $timeScope = (string) ($normalized['time_scope'] ?? $defaults['time_scope']);

        if (! in_array($timeScope, ['upcoming', 'past', 'all'], true)) {
            $timeScope = (string) $defaults['time_scope'];
        }

        $sort = (string) ($normalized['sort'] ?? $defaults['sort']);

        if (! in_array($sort, ['time', 'relevance', 'popular', 'distance'], true)) {
            $sort = (string) $defaults['sort'];
        }

        $timingMode = (string) ($normalized['timing_mode'] ?? '');

        if (! in_array($timingMode, [TimingMode::Absolute->value, TimingMode::PrayerRelative->value], true)) {
            $timingMode = '';
        }

        $startsTimeFrom = self::normalizeTimeString($normalized['starts_time_from'] ?? null);
        $startsTimeUntil = self::normalizeTimeString($normalized['starts_time_until'] ?? null);
        $prayerTime = self::normalizePrayerTimeSelections($normalized['prayer_time'] ?? []);

        if ($fromControls && $timingMode !== TimingMode::Absolute->value) {
            $startsTimeFrom = null;
            $startsTimeUntil = null;
        }

        if ($timingMode === TimingMode::Absolute->value) {
            $prayerTime = [];
        }

        $dateShortcut = self::effectiveDateShortcut($normalized['date_shortcut'] ?? null, $normalized['starts_after'] ?? null, $normalized['starts_before'] ?? null);
        $dateRange = self::dateRangeForShortcut($dateShortcut, $normalized['starts_after'] ?? null, $normalized['starts_before'] ?? null);

        return [
            'search' => filled($normalized['search']) ? trim((string) $normalized['search']) : null,
            'saved_only' => self::normalizeNullableBoolean($normalized['saved_only'] ?? null),
            'going_only' => self::normalizeNullableBoolean($normalized['going_only'] ?? null),
            'country_id' => filled($normalized['country_id']) ? (string) $normalized['country_id'] : null,
            'state_id' => filled($normalized['state_id'] ?? null) ? (string) $normalized['state_id'] : null,
            'area_assignments' => self::normalizeAreaAssignments($normalized['area_assignments'] ?? []),
            'language_codes' => $languageCodes,
            'event_category_ids' => self::normalizeStringArray($normalized['event_category_ids'] ?? []),
            'gender' => filled($normalized['gender']) ? (string) $normalized['gender'] : null,
            'age_group' => self::normalizeStringArray($normalized['age_group'] ?? []),
            'children_allowed' => self::normalizeNullableBoolean($normalized['children_allowed'] ?? null),
            'is_muslim_only' => self::normalizeNullableBoolean($normalized['is_muslim_only'] ?? null),
            'institution_id' => filled($normalized['institution_id']) ? (string) $normalized['institution_id'] : null,
            'person_ids' => self::normalizeStringArray($normalized['person_ids'] ?? []),
            'key_person_roles' => self::normalizeStringArray($normalized['key_person_roles'] ?? []),
            'person_in_charge_ids' => self::normalizeStringArray($normalized['person_in_charge_ids'] ?? []),
            'person_in_charge_search' => filled($normalized['person_in_charge_search'] ?? null) ? trim((string) $normalized['person_in_charge_search']) : null,
            'person_name_search' => filled($normalized['person_name_search'] ?? null) ? trim((string) $normalized['person_name_search']) : null,
            'moderator_ids' => self::normalizeStringArray($normalized['moderator_ids'] ?? []),
            'imam_ids' => self::normalizeStringArray($normalized['imam_ids'] ?? []),
            'khatib_ids' => self::normalizeStringArray($normalized['khatib_ids'] ?? []),
            'bilal_ids' => self::normalizeStringArray($normalized['bilal_ids'] ?? []),
            'discipline_tag_ids' => self::normalizeStringArray($normalized['discipline_tag_ids'] ?? []),
            'domain_tag_ids' => self::normalizeStringArray($normalized['domain_tag_ids'] ?? []),
            'source_tag_ids' => self::normalizeStringArray($normalized['source_tag_ids'] ?? []),
            'issue_tag_ids' => self::normalizeStringArray($normalized['issue_tag_ids'] ?? []),
            'reference_ids' => self::normalizeStringArray($normalized['reference_ids'] ?? []),
            'date_shortcut' => $dateShortcut,
            'starts_after' => $dateRange['starts_after'],
            'starts_before' => $dateRange['starts_before'],
            'time_scope' => $timeScope,
            'prayer_time' => $prayerTime,
            'timing_mode' => $timingMode !== '' ? $timingMode : null,
            'starts_time_from' => $startsTimeFrom,
            'starts_time_until' => $startsTimeUntil,
            'event_format' => self::normalizeStringArray($normalized['event_format'] ?? []),
            'has_event_url' => self::normalizeNullableBoolean($normalized['has_event_url'] ?? null),
            'has_live_url' => self::normalizeNullableBoolean($normalized['has_live_url'] ?? null),
            'has_end_time' => self::normalizeNullableBoolean($normalized['has_end_time'] ?? null),
            'lat' => filled($normalized['lat']) ? (string) $normalized['lat'] : null,
            'lng' => filled($normalized['lng']) ? (string) $normalized['lng'] : null,
            'radius_km' => clamp((int) ($normalized['radius_km'] ?? $defaults['radius_km']), 1, 1000),
            'sort' => $sort,
        ];
    }

    private static function effectiveDateShortcut(mixed $shortcut, mixed $rawAfter, mixed $rawBefore): string
    {
        $allowed = ['all', 'today', 'tomorrow', 'this_week', 'this_weekend', 'this_month', 'next_week', 'next_month', 'custom'];
        $value = is_string($shortcut) ? $shortcut : '';

        if (! in_array($value, $allowed, true)) {
            $value = '';
        }

        if ($value === '' || $value === 'all') {
            $value = (filled($rawAfter) || filled($rawBefore)) ? 'custom' : 'all';
        }

        return $value;
    }

    /** @return array{starts_after: ?string, starts_before: ?string} */
    private static function dateRangeForShortcut(string $shortcut, ?string $rawAfter, ?string $rawBefore): array
    {
        if ($shortcut === 'custom') {
            return [
                'starts_after' => filled($rawAfter) ? $rawAfter : null,
                'starts_before' => filled($rawBefore) ? $rawBefore : null,
            ];
        }

        if ($shortcut === 'all' || $shortcut === '') {
            return ['starts_after' => null, 'starts_before' => null];
        }

        $today = UserDateTimeFormatter::userNow()->startOfDay();
        $nextMonthStart = $today->copy()->startOfMonth()->addMonth();

        [$after, $before] = match ($shortcut) {
            'today' => [$today, $today],
            'tomorrow' => [$today->copy()->addDay(), $today->copy()->addDay()],
            'this_week' => [$today->copy()->startOfWeek(), $today->copy()->endOfWeek()],
            'this_weekend' => self::weekendDateRange($today),
            'this_month' => [$today->copy()->startOfMonth(), $today->copy()->endOfMonth()],
            'next_week' => [$today->copy()->startOfWeek()->addWeek(), $today->copy()->endOfWeek()->addWeek()],
            'next_month' => [$nextMonthStart, $nextMonthStart->copy()->endOfMonth()],
            default => [null, null],
        };

        if ($after === null || $before === null) {
            return ['starts_after' => null, 'starts_before' => null];
        }

        return [
            'starts_after' => $after->toDateString(),
            'starts_before' => $before->toDateString(),
        ];
    }

    /** @return array{0: CarbonInterface, 1: CarbonInterface} */
    private static function weekendDateRange(CarbonInterface $today): array
    {
        $weekendStart = $today->isSunday()
            ? $today->copy()->subDay()
            : ($today->isSaturday() ? $today->copy() : $today->copy()->next(CarbonInterface::SATURDAY));

        return [$weekendStart, $weekendStart->copy()->addDay()];
    }

    /** @return list<string> */
    public static function normalizeStringArray(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $values = is_array($value) ? $value : [$value];

        return array_values(array_filter(array_map(strval(...), array_filter($values, is_scalar(...))), static fn (string $item): bool => $item !== ''));
    }

    /** @return list<string> */
    private static function normalizePrayerTimeSelections(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];
        $prayerTimes = [];

        foreach ($values as $prayerTime) {
            if (! is_string($prayerTime)) {
                continue;
            }

            $normalizedPrayerTime = mb_strtolower(trim($prayerTime));

            if ($normalizedPrayerTime === '') {
                continue;
            }

            $prayerTimeEnum = EventPrayerTime::tryFrom($normalizedPrayerTime);
            $normalizedValue = $prayerTimeEnum->value ?? trim($prayerTime);
            $prayerTimes[$normalizedPrayerTime] = $normalizedValue;
        }

        return array_values(array_unique($prayerTimes));
    }

    /** @return array<string, string> */
    public static function normalizeAreaAssignments(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $assignments = [];

        foreach ($value as $role => $areaId) {
            if (! is_string($role) || ! is_scalar($areaId)) {
                continue;
            }

            $role = trim($role);
            $areaId = AddressFormState::normalizeLocationId($areaId);

            if ($role !== '' && $areaId !== null) {
                $assignments[$role] = $areaId;
            }
        }

        return $assignments;
    }

    public static function normalizeNullableString(mixed $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }

    private static function normalizeTimeString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = trim($value);

        if ($normalized === '') {
            return null;
        }

        try {
            return UserDateTimeFormatter::userNow()->setTimeFromTimeString($normalized)->format('H:i');
        } catch (Throwable) {
            return null;
        }
    }

    private static function normalizeNullableBoolean(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (in_array($value, [1, '1', 'true', 'on', 'yes'], true)) {
            return true;
        }

        if (in_array($value, [0, '0', 'false', 'off', 'no'], true)) {
            return false;
        }

        return null;
    }
}
