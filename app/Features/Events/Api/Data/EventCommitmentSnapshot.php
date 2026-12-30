<?php

declare(strict_types=1);

namespace App\Features\Events\Api\Data;

use Carbon\CarbonImmutable;
use DateTimeInterface;

final readonly class EventCommitmentSnapshot
{
    /**
     * @param  list<string>  $spaceIds
     * @param  list<string>  $principalPeople
     * @param  list<string>  $supportingPeople
     * @param  list<string>  $ageGroups
     * @param  list<string>  $languageIds
     * @param  list<string>  $eventCategoryIds
     * @param  list<string>  $domainTags
     * @param  array<string, string|null>  $links
     * @param  list<string>  $referenceIds
     * @param  array<string, string>  $ticketTypes
     */
    public function __construct(
        public string $eventId,
        public bool $protected = false,
        public ?string $status = null,
        public ?string $title = null,
        public ?string $summary = null,
        public ?string $description = null,
        public ?string $timezone = null,
        public ?CarbonImmutable $startsAt = null,
        public ?CarbonImmutable $endsAt = null,
        public ?string $localDate = null,
        public ?string $institutionId = null,
        public ?string $venueId = null,
        public array $spaceIds = [],
        public ?string $organizerType = null,
        public ?string $organizerId = null,
        public array $principalPeople = [],
        public array $supportingPeople = [],
        public ?string $deliveryMode = null,
        public ?string $gender = null,
        public array $ageGroups = [],
        public bool $childrenAllowed = false,
        public bool $isMuslimOnly = false,
        public ?string $registrationMode = null,
        public bool $registrationRequired = false,
        public ?string $pricingMode = null,
        public ?string $visibility = null,
        public array $languageIds = [],
        public ?int $capacity = null,
        public array $eventCategoryIds = [],
        public array $domainTags = [],
        public ?string $prayerAnchor = null,
        public ?int $prayerOffsetMinutes = null,
        public ?string $prayerDisplayText = null,
        public array $links = [],
        public array $referenceIds = [],
        public array $ticketTypes = [],
        public ?CarbonImmutable $baselineStartsAt = null,
        public ?CarbonImmutable $baselineEndsAt = null,
        public ?string $baselineLocalDate = null,
        public bool $hasOutgoingReplacement = false,
        public bool $started = false,
    ) {}

    public static function localDateOf(?CarbonImmutable $instant, ?string $timezone): ?string
    {
        if (! $instant instanceof CarbonImmutable) {
            return null;
        }

        return $instant->copy()->setTimezone($timezone ?: 'UTC')->toDateString();
    }

    public static function personKey(string $role, ?string $personId, ?string $displayName = null): string
    {
        $identity = is_string($personId) && trim($personId) !== ''
            ? 'id:'.trim($personId)
            : 'name:'.trim((string) $displayName);

        return $role.'|'.$identity;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            eventId: (string) ($data['event_id'] ?? ''),
            protected: (bool) ($data['protected'] ?? false),
            status: self::stringOrNull($data['status'] ?? null),
            title: self::stringOrNull($data['title'] ?? null),
            summary: self::stringOrNull($data['summary'] ?? null),
            description: self::stringOrNull($data['description'] ?? null),
            timezone: self::stringOrNull($data['timezone'] ?? null),
            startsAt: self::dateOrNull($data['starts_at'] ?? null),
            endsAt: self::dateOrNull($data['ends_at'] ?? null),
            localDate: self::stringOrNull($data['local_date'] ?? null),
            institutionId: self::stringOrNull($data['institution_id'] ?? null),
            venueId: self::stringOrNull($data['venue_id'] ?? null),
            spaceIds: self::stringList($data['space_ids'] ?? []),
            organizerType: self::stringOrNull($data['organizer_type'] ?? null),
            organizerId: self::stringOrNull($data['organizer_id'] ?? null),
            principalPeople: self::stringList($data['principal_people'] ?? []),
            supportingPeople: self::stringList($data['supporting_people'] ?? []),
            deliveryMode: self::stringOrNull($data['delivery_mode'] ?? null),
            gender: self::stringOrNull($data['gender'] ?? null),
            ageGroups: self::stringList($data['age_groups'] ?? []),
            childrenAllowed: (bool) ($data['children_allowed'] ?? false),
            isMuslimOnly: (bool) ($data['is_muslim_only'] ?? false),
            registrationMode: self::stringOrNull($data['registration_mode'] ?? null),
            registrationRequired: (bool) ($data['registration_required'] ?? false),
            pricingMode: self::stringOrNull($data['pricing_mode'] ?? null),
            visibility: self::stringOrNull($data['visibility'] ?? null),
            languageIds: self::stringList($data['language_ids'] ?? []),
            capacity: array_key_exists('capacity', $data) && $data['capacity'] !== null ? (int) $data['capacity'] : null,
            eventCategoryIds: self::stringList($data['event_category_ids'] ?? []),
            domainTags: self::stringList($data['domain_tags'] ?? []),
            prayerAnchor: self::stringOrNull($data['prayer_anchor'] ?? null),
            prayerOffsetMinutes: array_key_exists('prayer_offset_minutes', $data) && $data['prayer_offset_minutes'] !== null ? (int) $data['prayer_offset_minutes'] : null,
            prayerDisplayText: self::stringOrNull($data['prayer_display_text'] ?? null),
            links: self::stringMap($data['links'] ?? []),
            referenceIds: self::stringList($data['reference_ids'] ?? []),
            ticketTypes: self::stringMap($data['ticket_types'] ?? []),
            baselineStartsAt: self::dateOrNull($data['baseline_starts_at'] ?? null),
            baselineEndsAt: self::dateOrNull($data['baseline_ends_at'] ?? null),
            baselineLocalDate: self::stringOrNull($data['baseline_local_date'] ?? null),
            hasOutgoingReplacement: (bool) ($data['has_outgoing_replacement'] ?? false),
            started: (bool) ($data['started'] ?? false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'event_id' => $this->eventId,
            'protected' => $this->protected,
            'status' => $this->status,
            'title' => $this->title,
            'summary' => $this->summary,
            'description' => $this->description,
            'timezone' => $this->timezone,
            'starts_at' => $this->startsAt?->toIso8601String(),
            'ends_at' => $this->endsAt?->toIso8601String(),
            'local_date' => $this->localDate,
            'institution_id' => $this->institutionId,
            'venue_id' => $this->venueId,
            'space_ids' => $this->spaceIds,
            'organizer_type' => $this->organizerType,
            'organizer_id' => $this->organizerId,
            'principal_people' => $this->principalPeople,
            'supporting_people' => $this->supportingPeople,
            'delivery_mode' => $this->deliveryMode,
            'gender' => $this->gender,
            'age_groups' => $this->ageGroups,
            'children_allowed' => $this->childrenAllowed,
            'is_muslim_only' => $this->isMuslimOnly,
            'registration_mode' => $this->registrationMode,
            'registration_required' => $this->registrationRequired,
            'pricing_mode' => $this->pricingMode,
            'visibility' => $this->visibility,
            'language_ids' => $this->languageIds,
            'capacity' => $this->capacity,
            'event_category_ids' => $this->eventCategoryIds,
            'domain_tags' => $this->domainTags,
            'prayer_anchor' => $this->prayerAnchor,
            'prayer_offset_minutes' => $this->prayerOffsetMinutes,
            'prayer_display_text' => $this->prayerDisplayText,
            'links' => $this->links,
            'reference_ids' => $this->referenceIds,
            'ticket_types' => $this->ticketTypes,
            'baseline_starts_at' => $this->baselineStartsAt?->toIso8601String(),
            'baseline_ends_at' => $this->baselineEndsAt?->toIso8601String(),
            'baseline_local_date' => $this->baselineLocalDate,
            'has_outgoing_replacement' => $this->hasOutgoingReplacement,
            'started' => $this->started,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public function with(array $overrides): self
    {
        return self::fromArray(array_merge($this->toArray(), $overrides));
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_scalar($value) ? (string) $value : null;
    }

    private static function dateOrNull(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone('UTC');
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return CarbonImmutable::parse($value)->setTimezone('UTC');
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $list = [];

        foreach ($value as $item) {
            if (is_scalar($item)) {
                $list[] = (string) $item;
            }
        }

        sort($list);

        return array_values(array_unique($list));
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $map = [];

        foreach ($value as $key => $item) {
            if (is_scalar($item)) {
                $map[(string) $key] = (string) $item;
            }
        }

        ksort($map);

        return $map;
    }
}
