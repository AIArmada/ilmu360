<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

final class DiscoverySearchOutboxObserver
{
    public function __construct(
        private readonly DiscoverySearchEnqueuer $enqueuer,
        private readonly DiscoveryDocumentProvider $provider,
    ) {}

    public function saved(Model $model): void
    {
        $this->enqueuer->enqueueModel($model);
    }

    public function deleted(Model $model): void
    {
        $surface = $this->provider->surfaceForModel($model);
        $id = $model->getKey();

        if ($surface !== null && is_scalar($id) && (string) $id !== '') {
            $this->enqueuer->enqueueDeletion($surface, (string) $id, $model->getConnectionName());
        }
    }

    public function handleEventChild(Model $model): void
    {
        $eventId = $model->getAttribute('event_id');

        if (is_string($eventId) && $eventId !== '') {
            $this->enqueuer->enqueue(DiscoverySurface::Events, $eventId, connection: $model->getConnectionName());
        }
    }

    public function handleInstitutionChild(Model $model): void
    {
        $institutionId = $model->getAttribute('institution_id');

        if (is_string($institutionId) && $institutionId !== '') {
            $this->enqueuer->enqueue(DiscoverySurface::Institutions, $institutionId, connection: $model->getConnectionName());
        }
    }

    public function handlePersonChild(Model $model): void
    {
        $personId = $model->getAttribute('person_id');

        if (is_string($personId) && $personId !== '') {
            $this->enqueuer->enqueue(DiscoverySurface::Persons, $personId, connection: $model->getConnectionName());

            return;
        }

        $type = $model->getAttribute('titleable_type');
        $id = $model->getAttribute('titleable_id');

        if (is_string($type) && is_string($id) && $id !== '' && $this->surfaceForMorph($type) === DiscoverySurface::Persons) {
            $this->enqueuer->enqueue(DiscoverySurface::Persons, $id, connection: $model->getConnectionName());
        }
    }

    public function handleAddressable(Model $model): void
    {
        $type = $model->getAttribute('addressable_type');
        $id = $model->getAttribute('addressable_id');

        if (! is_string($type) || ! is_string($id) || $id === '') {
            return;
        }

        $surface = $this->surfaceForMorph($type);

        if ($surface !== null) {
            $this->enqueuer->enqueue($surface, $id, connection: $model->getConnectionName());
        }

        $this->enqueueRelatedEvents($surface, $type, $id, $model->getConnectionName());
    }

    public function handleAddress(Model $model): void
    {
        if (! $this->enqueuer->enabled()) {
            return;
        }

        try {
            $addressables = $model->getRelationValue('addressables');
        } catch (\Throwable) {
            return;
        }

        if (! is_iterable($addressables)) {
            return;
        }

        foreach ($addressables as $addressable) {
            if ($addressable instanceof Model) {
                $this->handleAddressable($addressable);
            }
        }
    }

    public function handleInstitutionVenue(Model $model): void
    {
        $institutionId = $model->getAttribute('institution_id');
        $venueId = $model->getAttribute('venue_id');

        if (is_string($institutionId) && $institutionId !== '') {
            $this->enqueuer->enqueue(DiscoverySurface::Institutions, $institutionId, connection: $model->getConnectionName());
        }

        if (is_string($venueId) && $venueId !== '') {
            $this->enqueueVenueSurface($venueId, $model->getConnectionName());
        }
    }

    public function handleReferenceChild(Model $model): void
    {
        $referenceId = $model->getAttribute('reference_id');

        if (is_string($referenceId) && $referenceId !== '') {
            $this->enqueuer->enqueue(DiscoverySurface::References, $referenceId, connection: $model->getConnectionName());
        }
    }

    public function handleVenueChild(Model $model): void
    {
        $venueId = $model->getAttribute('venue_id');

        if (is_string($venueId) && $venueId !== '') {
            $this->enqueueVenueSurface($venueId, $model->getConnectionName());
        }
    }

    private function enqueueVenueSurface(string $venueId, ?string $connection): void
    {
        $this->enqueuer->enqueue(DiscoverySurface::Venues, $venueId, connection: $connection);
        $this->enqueueRelatedEvents(DiscoverySurface::Venues, DiscoverySurface::Venues->modelClass(), $venueId, $connection);
    }

    private function surfaceForMorph(string $type): ?DiscoverySurface
    {
        $class = Relation::getMorphedModel($type) ?? (class_exists($type) ? $type : null);

        if ($class === null || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        $instance = new $class;

        return $this->provider->surfaceForModel($instance);
    }

    private function enqueueRelatedEvents(?DiscoverySurface $surface, string $subjectType, string $id, ?string $connection): void
    {
        if (! $this->enqueuer->enabled() || $surface === null) {
            return;
        }

        $eventClass = DiscoverySurface::Events->modelClass();

        $eventIds = match ($surface) {
            DiscoverySurface::Institutions => $eventClass::query()->where('institution_id', $id)->pluck('id'),
            DiscoverySurface::Venues => $eventClass::query()->where('default_venue_id', $id)->pluck('id'),
            DiscoverySurface::Persons => $eventClass::query()
                ->whereHas('keyPeople', static function ($query) use ($subjectType, $id): void {
                    $personClass = DiscoverySurface::Persons->modelClass();
                    $query->whereIn('involveable_type', [$subjectType, (new $personClass)->getMorphClass()])
                        ->where('involveable_id', $id);
                })
                ->pluck('id'),
            default => [],
        };

        foreach ($eventIds as $eventId) {
            if (is_string($eventId) && $eventId !== '') {
                $this->enqueuer->enqueue(DiscoverySurface::Events, $eventId, connection: $connection);
            }
        }
    }
}
