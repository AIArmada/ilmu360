<?php

declare(strict_types=1);

namespace App\Features\Events\Support;

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\VenueSpace;
use App\Features\Events\Api\PublicScheduleSlug;
use App\Features\Events\Models\Event;
use App\Features\Places\Api\SpaceLocation;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * One public majlis: an occurrence with its meaningful sessions attached.
 */
final readonly class PublicScheduleLeaf implements \App\Features\Discovery\Api\PublicScheduleLeaf
{
    /**
     * @param  Collection<int, EventSession>  $sessions
     */
    public function __construct(
        public Event $event,
        public EventOccurrence $occurrence,
        public Collection $sessions = new Collection,
        public ?float $distanceKm = null,
    ) {}

    public function entityType(): string
    {
        return 'occurrence';
    }

    public function id(): string
    {
        return (string) $this->occurrence->getKey();
    }

    public function eventId(): string
    {
        return (string) $this->event->getKey();
    }

    public function eventStatus(): string
    {
        return (string) $this->event->status;
    }

    /**
     * @return list<string>
     */
    public function sessionIds(): array
    {
        return array_values($this->sessions
            ->map(fn (EventSession $session): string => (string) $session->getKey())
            ->all());
    }

    public function event(): Event
    {
        return $this->event;
    }

    public function occurrence(): EventOccurrence
    {
        return $this->occurrence;
    }

    /**
     * @return iterable<int, EventSession>
     */
    public function sessions(): iterable
    {
        return $this->sessions;
    }

    /**
     * @param  list<string>  $sessionIds
     */
    public function withSessions(array $sessionIds): self
    {
        $wanted = array_flip($sessionIds);

        return new self(
            $this->event,
            $this->occurrence,
            $this->sessions
                ->filter(static fn (EventSession $session): bool => isset($wanted[(string) $session->getKey()]))
                ->values(),
            $this->distanceKm,
        );
    }

    public function occurrenceVenueLocation(): ?EventLocation
    {
        return $this->publicVenueLocation($this->occurrence->locations, null);
    }

    public function sessionVenueName(EventSession $session): ?string
    {
        if ($session->event_id !== $this->event->getKey() || $session->event_occurrence_id !== $this->occurrence->getKey()) {
            return null;
        }

        $location = $this->publicVenueLocation($session->locations, (string) $session->getKey());

        if (! $location instanceof EventLocation) {
            return null;
        }

        return $this->venueLabelWithSpace(
            app(VenueAddressResolver::class)->nameForVenueId($location->venue_id),
            $location,
        );
    }

    /** @param iterable<int, \Illuminate\Database\Eloquent\Model> $locations */
    private function publicVenueLocation(iterable $locations, ?string $sessionId): ?EventLocation
    {
        $selected = null;
        $selectedOrder = null;

        foreach ($locations as $location) {
            if (! $location instanceof EventLocation
                || $location->getRawOriginal('event_id') !== $this->event->getKey()
                || $location->getRawOriginal('event_occurrence_id') !== $this->occurrence->getKey()
                || $location->getRawOriginal('event_session_id') !== $sessionId
                || $location->getRawOriginal('status') !== 'active'
                || $location->getRawOriginal('visibility') !== 'public'
                || ! is_string($location->venue_id)
                || $location->venue_id === '') {
                continue;
            }

            $order = [
                $location->getRawOriginal('location_role') === 'primary' ? 0 : 1,
                (int) $location->sort_order,
                (string) $location->getRawOriginal('created_at'),
                (string) $location->getKey(),
            ];

            if ($selectedOrder === null || $order < $selectedOrder) {
                $selected = $location;
                $selectedOrder = $order;
            }
        }

        return $selected;
    }

    private function publicParentVenueId(): ?string
    {
        $location = $this->event->primaryLocation;

        return $location instanceof EventLocation
            && $location->getRawOriginal('status') === 'active'
            && $location->getRawOriginal('visibility') === 'public'
            && is_string($location->venue_id)
            && $location->venue_id !== ''
                ? $location->venue_id
                : null;
    }

    public function effectiveVenueId(): ?string
    {
        $location = $this->occurrenceVenueLocation();

        return $location->venue_id ?? $this->event->default_venue_id ?? $this->publicParentVenueId();
    }

    public function locationName(): ?string
    {
        $venueId = $this->effectiveVenueId();

        if ($venueId === null) {
            return $this->venueLabelWithSpace($this->event->institution?->name, $this->occurrenceVenueLocation());
        }

        $venueName = $venueId === $this->event->default_venue_id
            ? $this->event->resolvedLocationName()
            : app(VenueAddressResolver::class)->nameForVenueId($venueId);

        return $this->venueLabelWithSpace($venueName, $this->effectiveVenueLocation($venueId));
    }

    private function effectiveVenueLocation(string $venueId): ?EventLocation
    {
        $occurrenceLocation = $this->occurrenceVenueLocation();

        if ($occurrenceLocation instanceof EventLocation) {
            return $occurrenceLocation;
        }

        if (! $this->event->relationLoaded('primaryLocation')) {
            return null;
        }

        $primaryLocation = $this->event->getRelation('primaryLocation');

        if (! $primaryLocation instanceof EventLocation
            || (string) $primaryLocation->getRawOriginal('status') !== 'active'
            || (string) $primaryLocation->getRawOriginal('visibility') !== 'public'
            || (string) $primaryLocation->getRawOriginal('venue_id') !== $venueId) {
            return null;
        }

        return $primaryLocation;
    }

    private function venueLabelWithSpace(?string $venueName, ?EventLocation $location): ?string
    {
        $spaceName = null;

        if ($location instanceof EventLocation) {
            $venueSpace = $location->relationLoaded('venueSpace') ? $location->getRelation('venueSpace') : null;
            $spaceName = app(SpaceLocation::class)->name(
                (string) ($location->getAttribute('space_name_snapshot') ?? ''),
                $venueSpace instanceof VenueSpace ? $venueSpace->name : null,
            );
        }

        $parts = array_values(array_filter([$venueName, $spaceName], filled(...)));

        return $parts === [] ? null : implode(' · ', $parts);
    }

    public function locationAddress(): ?Address
    {
        $venueId = $this->effectiveVenueId();

        if ($venueId === null) {
            return $this->event->institution?->primaryAddress();
        }

        return $venueId === $this->event->default_venue_id
            ? $this->event->resolvedLocationAddress()
            : app(VenueAddressResolver::class)->forVenueId($venueId);
    }

    public function title(): string
    {
        return trim((string) (
            $this->occurrence->title
            ?: $this->event->title
        ));
    }

    public function startsAt(): ?CarbonImmutable
    {
        $value = $this->occurrence->getAttribute('starts_at');

        return $value instanceof CarbonInterface ? CarbonImmutable::instance($value) : null;
    }

    public function endsAt(): ?CarbonImmutable
    {
        $value = $this->occurrence->getAttribute('ends_at');

        return $value instanceof CarbonInterface ? CarbonImmutable::instance($value) : null;
    }

    public function timingText(string $format = 'g:i A'): string
    {
        $expressions = $this->scopedTimeExpressions();
        $prayer = $expressions->firstWhere('anchor_type', 'prayer');

        if ($prayer instanceof EventTimeExpression && filled($prayer->display_label)) {
            return __($prayer->display_label);
        }

        if ($expressions->isEmpty() && $this->event->isPrayerRelative()) {
            return (string) $this->event->timing_display;
        }

        $startsAt = $this->startsAt();

        return $startsAt instanceof CarbonInterface ? UserDateTimeFormatter::format($startsAt, $format) : __('TBC');
    }

    public function isPrayerRelative(): bool
    {
        $expressions = $this->scopedTimeExpressions();

        return $expressions->isNotEmpty()
            ? $expressions->contains(fn (EventTimeExpression $expression): bool => $expression->time_mode === 'prayer_relative')
            : $this->event->isPrayerRelative();
    }

    /** @return Collection<int, EventTimeExpression> */
    private function scopedTimeExpressions(): Collection
    {
        return $this->occurrence->timeExpressions->whereNull('event_session_id');
    }

    public function url(): string
    {
        return route('events.occurrence', [
            'event' => $this->event,
            'occurrenceSlug' => PublicScheduleSlug::occurrence(
                slug: (string) $this->occurrence->slug,
                title: $this->occurrence->title,
                id: (string) $this->occurrence->getKey(),
            ),
        ]);
    }
}
