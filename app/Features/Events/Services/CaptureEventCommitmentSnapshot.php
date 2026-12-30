<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use App\Features\Events\Api\Data\EventCommitmentSnapshot;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Api\EventTaxonomyCode;
use App\Features\Events\Models\Event;
use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

final readonly class CaptureEventCommitmentSnapshot
{
    public function __construct(
        private EventExposureProtection $protection,
    ) {}

    public function capture(
        Event $event,
        ?EventCommitmentSnapshot $baseline = null,
        ?bool $protected = null,
    ): EventCommitmentSnapshot {
        $event->loadMissing([
            'primaryOccurrence',
            'institution',
            'venue',
            'primaryLocation',
            'locations',
            'timeExpressions',
            'primaryOrganizerInvolvement',
            'keyPeople',
            'accessPolicy',
            'languageRecords',
            'references',
            'ticketTypes',
            'classifications',
        ]);

        $isProtected = $protected ?? $this->protection->isProtected($event);
        $timezone = $this->stringOrNull($event->timezone);
        $startsAt = $this->dateOrNull($event->getAttribute('starts_at'));
        $endsAt = $this->dateOrNull($event->getAttribute('ends_at'));
        $localDate = EventCommitmentSnapshot::localDateOf($startsAt, $timezone);

        $prayerExpression = $event->timeExpressions->first(
            static fn (Model $expression): bool => $expression->getAttribute('anchor_type') === 'prayer',
        );
        $prayerOffset = null;

        if ($prayerExpression instanceof Model) {
            $minutes = $prayerExpression->getAttribute('offset_minutes');

            if ($minutes !== null) {
                $prayerOffset = $prayerExpression->getAttribute('relation') === 'before'
                    ? -(int) $minutes
                    : (int) $minutes;
            }
        }

        $principalRoles = [
            EventKeyPersonRole::Speaker->value,
            EventKeyPersonRole::Imam->value,
            EventKeyPersonRole::Khatib->value,
        ];
        $principalPeople = [];
        $supportingPeople = [];

        foreach ($event->keyPeople as $keyPerson) {
            if ($keyPerson->getAttribute('visibility') !== 'public' || $keyPerson->getAttribute('status') !== 'active') {
                continue;
            }

            $role = (string) $keyPerson->getAttribute('role_code');
            $key = EventCommitmentSnapshot::personKey(
                $role,
                $this->stringOrNull($keyPerson->getAttribute('involveable_id')),
                $this->stringOrNull($keyPerson->getAttribute('display_name')),
            );

            if (in_array($role, $principalRoles, true)) {
                $principalPeople[] = $key;
            } else {
                $supportingPeople[] = $key;
            }
        }

        sort($principalPeople);
        sort($supportingPeople);

        $organizer = $event->primaryOrganizerInvolvement;
        $accessPolicy = $event->accessPolicy;
        $registrationMode = $event->resolvedRegistrationMode();
        $spaceIds = $event->locations
            ->pluck('venue_space_id')
            ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
            ->map(strval(...))
            ->unique()
            ->sort()
            ->values()
            ->all();
        /** @var list<string> $spaceIds */
        $languageIds = $event->languageRecords
            ->pluck('language_code')
            ->filter(static fn (mixed $code): bool => is_string($code) && $code !== '')
            ->map(strval(...))
            ->sort()
            ->values()
            ->all();
        /** @var list<string> $languageIds */
        $referenceIds = $event->references
            ->pluck('id')
            ->filter(static fn (mixed $id): bool => is_scalar($id))
            ->map(strval(...))
            ->unique()
            ->sort()
            ->values()
            ->all();
        /** @var list<string> $referenceIds */
        $ticketTypes = [];

        foreach ($event->ticketTypes as $ticketType) {
            $ticketTypes[(string) $ticketType->getKey()] = implode('|', [
                (string) $ticketType->getAttribute('price'),
                strtoupper((string) $ticketType->getAttribute('currency')),
                $this->enumValue($ticketType->getAttribute('status')) ?? '',
                $this->enumValue($ticketType->getAttribute('visibility')) ?? '',
            ]);
        }

        ksort($ticketTypes);

        $status = $this->enumValue($event->getAttribute('status'));
        $started = ($startsAt instanceof CarbonImmutable && $startsAt->lessThanOrEqualTo(CarbonImmutable::now()))
            || in_array($status, ['live', 'completed', 'archived'], true);

        return new EventCommitmentSnapshot(
            eventId: (string) $event->getKey(),
            protected: $isProtected,
            status: $status,
            title: $this->stringOrNull($event->title),
            summary: $this->stringOrNull($event->summary),
            description: $this->contentValue($event->description),
            timezone: $timezone,
            startsAt: $startsAt,
            endsAt: $endsAt,
            localDate: $localDate,
            institutionId: $this->stringOrNull($event->institution_id),
            venueId: $this->stringOrNull($event->default_venue_id),
            spaceIds: $spaceIds,
            organizerType: $organizer instanceof Model ? $this->stringOrNull($organizer->getAttribute('involveable_type')) : null,
            organizerId: $organizer instanceof Model ? $this->stringOrNull($organizer->getAttribute('involveable_id')) : null,
            principalPeople: array_values(array_unique($principalPeople)),
            supportingPeople: array_values(array_unique($supportingPeople)),
            deliveryMode: $this->enumValue($event->getAttribute('delivery_mode')),
            gender: $this->enumValue($event->getAttribute('gender')),
            ageGroups: $this->normalizeAgeGroups($event->getAttribute('age_group')),
            childrenAllowed: (bool) ($event->children_allowed ?? false),
            isMuslimOnly: (bool) ($event->is_muslim_only ?? false),
            registrationMode: $registrationMode->value,
            registrationRequired: (bool) $accessPolicy?->registration_required,
            pricingMode: $this->enumValue($event->getAttribute('pricing_mode')),
            visibility: $this->enumValue($event->getAttribute('visibility')),
            languageIds: $languageIds,
            capacity: $accessPolicy?->capacity !== null ? (int) $accessPolicy->capacity : null,
            eventCategoryIds: $this->normalizeStringList($event->getAttribute('event_category_ids')),
            domainTags: $this->normalizeStringList($event->classifications
                ->where('taxonomy_code', EventTaxonomyCode::Domain->value)
                ->pluck('event_term_id')->all()),
            prayerAnchor: $this->enumValue($event->getAttribute('prayer_reference')),
            prayerOffsetMinutes: $prayerOffset,
            prayerDisplayText: $prayerExpression instanceof Model
                ? $this->stringOrNull($prayerExpression->getAttribute('display_label'))
                : null,
            links: array_filter([
                'event_url' => $this->stringOrNull($event->getAttribute('event_url')),
                'live_url' => $this->stringOrNull($event->getAttribute('live_url')),
                'recording_url' => $this->stringOrNull($event->getAttribute('recording_url')),
            ], static fn (?string $value): bool => $value !== null),
            referenceIds: $referenceIds,
            ticketTypes: $ticketTypes,
            baselineStartsAt: $baseline instanceof EventCommitmentSnapshot ? $baseline->startsAt : ($isProtected ? $startsAt : null),
            baselineEndsAt: $baseline instanceof EventCommitmentSnapshot ? $baseline->endsAt : ($isProtected ? $endsAt : null),
            baselineLocalDate: $baseline instanceof EventCommitmentSnapshot ? $baseline->localDate : ($isProtected ? $localDate : null),
            hasOutgoingReplacement: $event->hasFinalizedReplacement(),
            started: $started,
        );
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    private function contentValue(mixed $value): ?string
    {
        if (is_array($value)) {
            $encoded = json_encode($value);

            return is_string($encoded) ? $encoded : null;
        }

        return $this->contentStringValue($value);
    }

    private function contentStringValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return null;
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
    private function normalizeAgeGroups(mixed $value): array
    {
        if (! is_array($value)) {
            return $value instanceof BackedEnum ? [(string) $value->value] : [];
        }

        $groups = [];

        foreach ($value as $item) {
            $normalized = $this->enumValue($item);

            if ($normalized !== null) {
                $groups[] = $normalized;
            }
        }

        sort($groups);

        return array_values(array_unique($groups));
    }

    /**
     * @return list<string>
     */
    private function normalizeStringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $items = [];

        foreach ($value as $item) {
            if (is_scalar($item)) {
                $items[] = (string) $item;
            }
        }

        sort($items);

        return array_values(array_unique($items));
    }
}
