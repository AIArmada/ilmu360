<?php

declare(strict_types=1);

namespace App\Features\Events\Queries\Postgres;

use AIArmada\Events\Data\EventVisibility;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use App\Features\Discovery\Api\ProjectionScheduleReader;
use App\Features\Events\Api\EventScheduleFact;
use App\Features\Events\Api\EventScheduleFactSet;
use App\Features\Events\Api\EventScheduleTimeFact;
use App\Features\Events\Models\Event;
use App\Features\Events\Policies\PublicSchedulePolicy;
use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

final readonly class EventScheduleOccurrencePaginator
{
    public function __construct(
        private EventScheduleHydrator $scheduleHydrator,
        private ProjectionScheduleReader $projectionReader,
    ) {}

    /**
     * @param  list<string>  $eventIds
     */
    public function scheduleFactsForEventIds(array $eventIds): EventScheduleFactSet
    {
        $eventIds = array_values(array_unique($eventIds));

        if ($eventIds === []) {
            return new EventScheduleFactSet([], []);
        }

        /** @var EloquentCollection<string, Event> $eventsById */
        $eventsById = $this->scheduleHydrator->constrainCurrentPublicEventState(
            Event::query()
                ->with($this->scheduleHydrator->scheduleFactRelations())
                ->whereKey($eventIds),
        )
            ->get()
            ->keyBy(static fn (Event $event): string => (string) $event->getKey());

        $events = collect($eventIds)
            ->map(static fn (string $eventId): ?Event => $eventsById->get($eventId))
            ->filter(static fn (mixed $event): bool => $event instanceof Event)
            ->values();

        /** @var EloquentCollection<int, Event> $orderedEvents */
        $orderedEvents = new EloquentCollection($events->all());

        return $this->scheduleFactSet($orderedEvents);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: list<array{event_id: string, occurrence_id: string, distance_km?: float}>, total: int, valid_until: ?int}
     */
    public function paginatePublicScheduleOccurrences(
        ?string $query,
        array $filters,
        int $page,
        int $perPage,
        string $sort = 'time',
        ?float $latitude = null,
        ?float $longitude = null,
        ?float $radiusKm = null,
    ): array {
        $projected = $this->projectionReader->paginate($query, $filters, $page, $perPage, $sort, $latitude, $longitude, $radiusKm);

        return [
            'rows' => array_map(static fn ($row): array => [
                'event_id' => $row->eventId,
                'occurrence_id' => $row->occurrenceId,
                ...($row->distanceKm !== null ? ['distance_km' => $row->distanceKm] : []),
            ], $projected->rows),
            'total' => $projected->total,
            'valid_until' => $projected->validUntil,
        ];
    }

    /**
     * @param  EloquentCollection<int, Event>  $events
     */
    public function scheduleFactSet(EloquentCollection $events): EventScheduleFactSet
    {
        $eventIds = [];
        $leaves = [];

        foreach ($events as $event) {
            if (! $this->isCurrentlyPublicParentEvent($event)) {
                continue;
            }

            $eventId = (string) $event->getKey();
            $eventIds[] = $eventId;

            $eventTimeFacts = $this->scheduleTimeFacts($event->timeExpressions);

            foreach ($event->occurrences as $occurrence) {
                if (! PublicSchedulePolicy::isPublicOccurrence($occurrence)) {
                    continue;
                }

                $startsAt = $occurrence->getAttribute('starts_at');

                if (! $startsAt instanceof CarbonInterface) {
                    continue;
                }

                $endsAt = $occurrence->getAttribute('ends_at');
                $sessionIds = [];

                foreach ($occurrence->sessions as $session) {
                    if (PublicSchedulePolicy::isMeaningfulSession($session)) {
                        $sessionIds[] = (string) $session->getKey();
                    }
                }

                $leaves[] = new EventScheduleFact(
                    eventId: $eventId,
                    eventTitle: (string) $event->title,
                    eventStatus: (string) $event->status,
                    occurrenceId: (string) $occurrence->getKey(),
                    occurrenceTitle: (string) $occurrence->title,
                    startsAt: CarbonImmutable::instance($startsAt),
                    endsAt: $endsAt instanceof CarbonInterface ? CarbonImmutable::instance($endsAt) : null,
                    occurrenceTimeExpressions: $this->scheduleTimeFacts($occurrence->timeExpressions),
                    eventTimeExpressions: $eventTimeFacts,
                    sessionIds: $sessionIds,
                    isFeatured: (bool) $occurrence->is_featured,
                );
            }
        }

        return new EventScheduleFactSet($eventIds, $leaves);
    }

    private function isCurrentlyPublicParentEvent(Event $event): bool
    {
        $visibility = $event->visibility;

        return $event->published_at !== null
            && in_array((string) $event->status, Event::PUBLIC_STATUSES, true)
            && ($visibility instanceof BackedEnum ? $visibility->value : (string) $visibility) === EventVisibility::Public->value;
    }

    /**
     * @param  iterable<EventTimeExpression>  $expressions
     * @return list<EventScheduleTimeFact>
     */
    private function scheduleTimeFacts(iterable $expressions): array
    {
        $facts = [];

        foreach ($expressions as $expression) {
            $facts[] = new EventScheduleTimeFact(
                timeMode: (string) $expression->time_mode,
                displayLabel: (string) $expression->display_label,
                anchorCode: (string) $expression->anchor_code,
                relation: (string) $expression->relation,
            );
        }

        return $facts;
    }
}
