<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use App\Features\Events\Api\Data\EventCommitmentSnapshot;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\PrayerOffset;
use App\Platform\Language\Models\Language;
use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Str;

final readonly class ProjectEventCommitmentChanges
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function project(EventCommitmentSnapshot $current, array $payload): EventCommitmentSnapshot
    {
        $timezone = array_key_exists('timezone', $payload) && is_string($payload['timezone']) && trim($payload['timezone']) !== ''
            ? trim($payload['timezone'])
            : $current->timezone;
        $startsAt = array_key_exists('starts_at', $payload)
            ? $this->dateOrNull($payload['starts_at'])
            : $current->startsAt;
        $endsAt = array_key_exists('ends_at', $payload)
            ? $this->dateOrNull($payload['ends_at'])
            : $current->endsAt;
        $localDate = EventCommitmentSnapshot::localDateOf($startsAt, $timezone);

        $overrides = [
            'timezone' => $timezone,
            'starts_at' => $startsAt?->toIso8601String(),
            'ends_at' => $endsAt?->toIso8601String(),
            'local_date' => $localDate,
        ];

        $this->applyContentOverrides($overrides, $payload, $current);
        $this->applyLocationOverrides($overrides, $payload);
        $this->applyOrganizerOverrides($overrides, $payload, $current);
        $this->applyPeopleOverrides($overrides, $payload, $current);
        $this->applyScheduleOverrides($overrides, $payload);
        $this->applyAudienceOverrides($overrides, $payload);
        $this->applyAdmissionOverrides($overrides, $payload);

        return $current->with($overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $payload
     */
    private function applyContentOverrides(array &$overrides, array $payload, EventCommitmentSnapshot $current): void
    {
        foreach (['title', 'summary'] as $field) {
            if (array_key_exists($field, $payload)) {
                $overrides[$field] = $this->stringOrNull($payload[$field]);
            }
        }

        if (array_key_exists('description', $payload)) {
            $overrides['description'] = $this->contentValue($payload['description']);
        }

        foreach (['visibility', 'gender'] as $field) {
            if (array_key_exists($field, $payload)) {
                $overrides[$field] = $this->enumValue($payload[$field]);
            }
        }

        if (array_key_exists('event_format', $payload)) {
            $overrides['delivery_mode'] = $this->enumValue($payload['event_format']);
        } elseif (array_key_exists('delivery_mode', $payload)) {
            $overrides['delivery_mode'] = $this->enumValue($payload['delivery_mode']);
        }

        if (array_key_exists('event_url', $payload) || array_key_exists('live_url', $payload) || array_key_exists('recording_url', $payload)) {
            $links = $current->links;
            foreach (['event_url', 'live_url', 'recording_url'] as $field) {
                if (! array_key_exists($field, $payload)) {
                    continue;
                }

                $value = $this->stringOrNull($payload[$field]);

                if ($value === null) {
                    unset($links[$field]);
                } else {
                    $links[$field] = $value;
                }
            }

            $overrides['links'] = $links;
        }

        foreach (['event_category_ids', 'domain_tags'] as $field) {
            if (array_key_exists($field, $payload)) {
                $overrides[$field] = $this->stringList($payload[$field]);
            }
        }

        if (array_key_exists('language_ids', $payload) || array_key_exists('languages', $payload)) {
            $values = $payload['language_ids'] ?? $payload['languages'] ?? [];
            $overrides['language_ids'] = $this->languageCodes(is_array($values) ? array_values($values) : []);
        }

        if (array_key_exists('reference_ids', $payload) || array_key_exists('references', $payload)) {
            $overrides['reference_ids'] = $this->stringList($payload['reference_ids'] ?? $payload['references'] ?? []);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $payload
     */
    private function applyLocationOverrides(array &$overrides, array $payload): void
    {
        $institutionKey = array_key_exists('institution_id', $payload) ? 'institution_id' : (array_key_exists('location_institution_id', $payload) ? 'location_institution_id' : null);

        if ($institutionKey !== null) {
            $overrides['institution_id'] = $this->stringOrNull($payload[$institutionKey]);
        }

        $venueKey = array_key_exists('venue_id', $payload) ? 'venue_id' : (array_key_exists('location_venue_id', $payload) ? 'location_venue_id' : null);

        if ($venueKey !== null) {
            $overrides['venue_id'] = $this->stringOrNull($payload[$venueKey]);
        }

        if (isset($overrides['venue_id'])) {
            $overrides['institution_id'] = null;
        }

        if (array_key_exists('space_ids', $payload)) {
            $overrides['space_ids'] = $this->stringList($payload['space_ids']);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $payload
     */
    private function applyOrganizerOverrides(array &$overrides, array $payload, EventCommitmentSnapshot $current): void
    {
        if (! array_key_exists('primary_organizer_id', $payload)) {
            return;
        }

        $organizerId = $this->stringOrNull($payload['primary_organizer_id']);
        $organizerType = $this->enumValue($payload['primary_organizer_kind'] ?? null);

        if ($organizerId === null) {
            $overrides['organizer_id'] = null;
            $overrides['organizer_type'] = null;

            return;
        }

        $overrides['organizer_id'] = $organizerId;
        $overrides['organizer_type'] = $organizerType
            ?? ($current->organizerId === $organizerId ? $current->organizerType : $this->resolveOrganizerType($organizerId));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $payload
     */
    private function applyPeopleOverrides(array &$overrides, array $payload, EventCommitmentSnapshot $current): void
    {
        $hasSpeakers = array_key_exists('person_ids', $payload) || array_key_exists('persons', $payload);
        $hasSupporting = array_key_exists('other_key_people', $payload);

        if (! $hasSpeakers && ! $hasSupporting) {
            return;
        }

        $principalRoles = [
            EventKeyPersonRole::Speaker->value,
            EventKeyPersonRole::Imam->value,
            EventKeyPersonRole::Khatib->value,
        ];
        $principal = array_filter($current->principalPeople, static fn (string $key): bool => str_starts_with($key, EventKeyPersonRole::Speaker->value.'|')
            ? ! $hasSpeakers
            : ! $hasSupporting);
        $supporting = $hasSupporting ? [] : $current->supportingPeople;

        if ($hasSpeakers) {
            $speakerIds = $payload['person_ids'] ?? $payload['persons'] ?? [];

            if (is_array($speakerIds)) {
                foreach ($speakerIds as $speakerId) {
                    if (is_scalar($speakerId) && trim((string) $speakerId) !== '') {
                        $principal[] = EventCommitmentSnapshot::personKey(
                            EventKeyPersonRole::Speaker->value,
                            trim((string) $speakerId),
                        );
                    }
                }
            }
        }

        if ($hasSupporting && is_array($payload['other_key_people'])) {
            foreach ($payload['other_key_people'] as $row) {
                if (! is_array($row) || ($row['visibility'] ?? 'public') !== 'public') {
                    continue;
                }

                $role = $this->stringOrNull($row['role_code'] ?? null);

                if ($role === null) {
                    continue;
                }

                $personId = $this->stringOrNull($row['involveable_id'] ?? null);
                $displayName = $this->stringOrNull($row['display_name'] ?? null);

                if ($personId === null && $displayName === null) {
                    continue;
                }

                $key = EventCommitmentSnapshot::personKey($role, $personId, $displayName);

                if (in_array($role, $principalRoles, true)) {
                    $principal[] = $key;
                } else {
                    $supporting[] = $key;
                }
            }
        }

        sort($principal);
        sort($supporting);

        $overrides['principal_people'] = array_values(array_unique($principal));
        $overrides['supporting_people'] = array_values(array_unique($supporting));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $payload
     */
    private function applyScheduleOverrides(array &$overrides, array $payload): void
    {
        if (array_key_exists('prayer_reference', $payload)) {
            $overrides['prayer_anchor'] = $this->enumValue($payload['prayer_reference']);
        }

        if (array_key_exists('prayer_offset', $payload)) {
            $overrides['prayer_offset_minutes'] = $this->prayerOffsetMinutes($payload['prayer_offset']);
        }

        if (array_key_exists('prayer_display_text', $payload)) {
            $overrides['prayer_display_text'] = $this->stringOrNull($payload['prayer_display_text']);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $payload
     */
    private function applyAudienceOverrides(array &$overrides, array $payload): void
    {
        if (array_key_exists('age_group', $payload)) {
            $overrides['age_groups'] = $this->stringList($payload['age_group']);
        }

        if (array_key_exists('children_allowed', $payload)) {
            $overrides['children_allowed'] = (bool) $payload['children_allowed'];
        }

        if (array_key_exists('is_muslim_only', $payload)) {
            $overrides['is_muslim_only'] = (bool) $payload['is_muslim_only'];
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $payload
     */
    private function applyAdmissionOverrides(array &$overrides, array $payload): void
    {
        foreach (['registration_mode', 'pricing_mode'] as $field) {
            if (array_key_exists($field, $payload)) {
                $overrides[$field] = $this->enumValue($payload[$field]);
            }
        }

        if (array_key_exists('registration_required', $payload)) {
            $overrides['registration_required'] = filter_var($payload['registration_required'], FILTER_VALIDATE_BOOL);
        }

        if (array_key_exists('capacity', $payload)) {
            $overrides['capacity'] = $payload['capacity'] === null || $payload['capacity'] === '' ? null : (int) $payload['capacity'];
        }
    }

    private function contentValue(mixed $value): ?string
    {
        if (is_array($value)) {
            $encoded = json_encode($value);

            return is_string($encoded) ? $encoded : null;
        }

        return $value === null ? null : (is_scalar($value) ? trim((string) $value) : null);
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    private function enumValue(mixed $value): ?string
    {
        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        if (is_object($value) && method_exists($value, 'getValue')) {
            return (string) $value->getValue();
        }

        return $this->stringOrNull($value);
    }

    private function dateOrNull(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone('UTC');
        }

        if (! is_string($value)) {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')->setTimezone('UTC');
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return $value instanceof BackedEnum ? [(string) $value->value] : [];
        }

        $items = [];
        foreach ($value as $item) {
            $normalized = $this->enumValue($item);
            if ($normalized !== null) {
                $items[] = $normalized;
            }
        }
        sort($items);

        return array_values(array_unique($items));
    }

    /**
     * @param  list<mixed>  $values
     * @return list<string>
     */
    private function languageCodes(array $values): array
    {
        $ids = [];

        foreach ($values as $value) {
            if (is_scalar($value) && Str::isUuid((string) $value)) {
                $ids[] = (string) $value;
            }
        }

        $codes = [];

        if ($ids !== []) {
            $codes = Language::query()->whereIn('id', $ids)->pluck('code')->filter()->map(strval(...))->all();
        }

        foreach ($values as $value) {
            if (is_scalar($value) && ! Str::isUuid((string) $value) && trim((string) $value) !== '') {
                $codes[] = trim((string) $value);
            }
        }

        sort($codes);

        return array_values(array_unique($codes));
    }

    private function prayerOffsetMinutes(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        if ($value instanceof PrayerOffset) {
            return $value->minutes();
        }

        if (is_string($value) && ($offset = PrayerOffset::tryFrom($value)) instanceof PrayerOffset) {
            return $offset->minutes();
        }

        return null;
    }

    private function resolveOrganizerType(string $organizerId): ?string
    {
        if (Institution::query()->whereKey($organizerId)->exists()) {
            return 'institution';
        }

        if (Person::query()->whereKey($organizerId)->exists()) {
            return 'person';
        }

        return null;
    }
}
