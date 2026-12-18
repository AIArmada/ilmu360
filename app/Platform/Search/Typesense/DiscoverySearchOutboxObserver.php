<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

use AIArmada\CommerceSupport\Support\OwnerContext;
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
        if ($this->enqueuer->triggerCaptureEnabled($model->getConnectionName())) {
            return;
        }

        $this->enqueuer->enqueueModel($model);

        $surface = $this->provider->surfaceForModel($model);
        $id = $model->getKey();

        if ($surface === null || ! is_scalar($id) || (string) $id === '') {
            return;
        }

        $this->propagateRootChange($surface, (string) $id, $model->getConnectionName());
    }

    public function deleted(Model $model): void
    {
        if ($this->enqueuer->triggerCaptureEnabled($model->getConnectionName())) {
            return;
        }

        $surface = $this->provider->surfaceForModel($model);
        $id = $model->getKey();

        if ($surface !== null && is_scalar($id) && (string) $id !== '') {
            $this->enqueuer->enqueueDeletion($surface, (string) $id, $model->getConnectionName());
            $this->propagateRootChange($surface, (string) $id, $model->getConnectionName());
        }
    }

    public function handleEventChild(Model $model): void
    {
        if ($this->enqueuer->triggerCaptureEnabled($model->getConnectionName())) {
            return;
        }

        foreach ($this->values($model, 'event_id') as $eventId) {
            $this->enqueuer->enqueue(DiscoverySurface::Events, $eventId, connection: $model->getConnectionName());
        }
    }

    public function handleInstitutionChild(Model $model): void
    {
        if ($this->enqueuer->triggerCaptureEnabled($model->getConnectionName())) {
            return;
        }

        foreach ($this->values($model, 'institution_id') as $institutionId) {
            $this->enqueuer->enqueue(DiscoverySurface::Institutions, $institutionId, connection: $model->getConnectionName());
        }
    }

    public function handlePersonChild(Model $model): void
    {
        if ($this->enqueuer->triggerCaptureEnabled($model->getConnectionName())) {
            return;
        }

        $personIds = $this->values($model, 'person_id');

        if ($personIds !== []) {
            foreach ($personIds as $personId) {
                $this->enqueuer->enqueue(DiscoverySurface::Persons, $personId, connection: $model->getConnectionName());
            }

            return;
        }

        foreach ($this->morphValues($model, 'titleable_type', 'titleable_id') as [$type, $id]) {
            if ($this->surfaceForMorph($type) === DiscoverySurface::Persons) {
                $this->enqueuer->enqueue(DiscoverySurface::Persons, $id, connection: $model->getConnectionName());
            }
        }
    }

    public function handleAddressable(Model $model): void
    {
        if ($this->enqueuer->triggerCaptureEnabled($model->getConnectionName())) {
            return;
        }

        foreach ($this->morphValues($model, 'addressable_type', 'addressable_id') as [$type, $id]) {
            $surface = $this->surfaceForMorph($type);

            if ($surface !== null) {
                $this->enqueuer->enqueue($surface, $id, connection: $model->getConnectionName());
            }

            $this->enqueueRelatedEvents($surface, $type, $id, $model->getConnectionName());
        }
    }

    public function handleAddress(Model $model): void
    {
        if ($this->enqueuer->triggerCaptureEnabled($model->getConnectionName())) {
            return;
        }

        if (! $this->enqueuer->enabled()) {
            return;
        }

        $addressables = null;

        try {
            $addressables = $model->newQuery()->with('addressables')->find($model->getKey())?->getRelationValue('addressables')
                ?? $model->getRelationValue('addressables');
        } catch (\Throwable) {
            try {
                $addressables = $model->getRelationValue('addressables');
            } catch (\Throwable) {
                return;
            }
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
        if ($this->enqueuer->triggerCaptureEnabled($model->getConnectionName())) {
            return;
        }

        foreach ($this->values($model, 'institution_id') as $institutionId) {
            $this->enqueuer->enqueue(DiscoverySurface::Institutions, $institutionId, connection: $model->getConnectionName());
            $this->enqueueRelatedEvents(DiscoverySurface::Institutions, DiscoverySurface::Institutions->modelClass(), $institutionId, $model->getConnectionName());
        }

        foreach ($this->values($model, 'venue_id') as $venueId) {
            $this->enqueueVenueSurface($venueId, $model->getConnectionName());
        }
    }

    public function handleReferenceChild(Model $model): void
    {
        if ($this->enqueuer->triggerCaptureEnabled($model->getConnectionName())) {
            return;
        }

        foreach ($this->values($model, 'reference_id') as $referenceId) {
            $this->enqueuer->enqueue(DiscoverySurface::References, $referenceId, connection: $model->getConnectionName());
        }
    }

    public function handleVenueChild(Model $model): void
    {
        if ($this->enqueuer->triggerCaptureEnabled($model->getConnectionName())) {
            return;
        }

        foreach ($this->values($model, 'venue_id') as $venueId) {
            $this->enqueueVenueSurface($venueId, $model->getConnectionName());
        }
    }

    private function propagateRootChange(DiscoverySurface $surface, string $id, ?string $connection): void
    {
        if (! $this->enqueuer->enabled()) {
            return;
        }

        OwnerContext::withOwner(null, function () use ($surface, $id, $connection): void {
            match ($surface) {
                DiscoverySurface::Institutions => $this->propagateInstitution($id, $connection),
                DiscoverySurface::Persons => $this->propagatePerson($id, $connection),
                DiscoverySurface::Venues => $this->enqueueRelatedEvents(DiscoverySurface::Venues, DiscoverySurface::Venues->modelClass(), $id, $connection),
                DiscoverySurface::References => $this->propagateReference($id, $connection),
                DiscoverySurface::Events => null,
            };
        });
    }

    private function propagateInstitution(string $id, ?string $connection): void
    {
        $venueClass = DiscoverySurface::Venues->modelClass();

        foreach ($venueClass::query()->whereHas('institutions', static fn ($query) => $query->whereKey($id))->pluck('id') as $venueId) {
            if (is_string($venueId) && $venueId !== '') {
                $this->enqueuer->enqueue(DiscoverySurface::Venues, $venueId, connection: $connection);
            }
        }

        $this->enqueueRelatedEvents(DiscoverySurface::Institutions, DiscoverySurface::Institutions->modelClass(), $id, $connection);
    }

    private function propagatePerson(string $id, ?string $connection): void
    {
        $this->enqueueRelatedEvents(DiscoverySurface::Persons, DiscoverySurface::Persons->modelClass(), $id, $connection);

        $contributorClass = 'AIArmada\\References\\Models\\ReferenceContributor';

        if (! class_exists($contributorClass)) {
            return;
        }

        $personClass = DiscoverySurface::Persons->modelClass();
        $referenceIds = $contributorClass::query()
            ->where('contributor_id', $id)
            ->whereIn('contributor_type', ['person', $personClass, (new $personClass)->getMorphClass()])
            ->pluck('reference_id');

        foreach ($referenceIds as $referenceId) {
            if (is_string($referenceId) && $referenceId !== '') {
                $this->enqueuer->enqueue(DiscoverySurface::References, $referenceId, connection: $connection);
            }
        }
    }

    private function propagateReference(string $id, ?string $connection): void
    {
        $referenceClass = DiscoverySurface::References->modelClass();

        foreach ($referenceClass::query()->where('parent_id', $id)->pluck('id') as $childId) {
            if (is_string($childId) && $childId !== '') {
                $this->enqueuer->enqueue(DiscoverySurface::References, (string) $childId, connection: $connection);
            }
        }

        $pivotClass = 'App\\Features\\Events\\Models\\EventReferencePivot';

        if (! class_exists($pivotClass)) {
            return;
        }

        $referenceModelClass = DiscoverySurface::References->modelClass();
        $eventIds = $pivotClass::query()
            ->where('referenceable_id', $id)
            ->whereIn('referenceable_type', ['reference', $referenceModelClass, (new $referenceModelClass)->getMorphClass()])
            ->pluck('event_id');

        foreach ($eventIds as $eventId) {
            if (is_string($eventId) && $eventId !== '') {
                $this->enqueuer->enqueue(DiscoverySurface::Events, $eventId, connection: $connection);
            }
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

    /**
     * @return list<string>
     */
    private function values(Model $model, string $key): array
    {
        $values = [];

        foreach ([$model->getAttribute($key), $model->getOriginal($key)] as $value) {
            if (is_string($value) && $value !== '' && ! in_array($value, $values, true)) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function morphValues(Model $model, string $typeKey, string $idKey): array
    {
        $pairs = [];

        foreach ([[$model->getAttribute($typeKey), $model->getAttribute($idKey)], [$model->getOriginal($typeKey), $model->getOriginal($idKey)]] as [$type, $id]) {
            if (is_string($type) && is_string($id) && $id !== '') {
                $pair = [$type, $id];

                if (! in_array($pair, $pairs, true)) {
                    $pairs[] = $pair;
                }
            }
        }

        return $pairs;
    }
}
