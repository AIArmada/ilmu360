<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Events\Features\Catalog\Actions\SyncEventReferencesAction;
use AIArmada\Events\Features\Catalog\Actions\SyncEventSeriesMembershipAction;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use AIArmada\Events\Platform\EventScopeWriteLock;
use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Events\Support\EventModel;
use Illuminate\Database\Eloquent\Model;

final readonly class SyncEventAssociationsAction
{
    public function __construct(
        private EventScopeWriteLock $lock,
        private SyncEventReferencesAction $references,
        private SyncEventSeriesMembershipAction $series,
        private PublicListingsCacheInvalidator $listings,
        private DiscoveryProjectionSync $projections,
    ) {}

    /**
     * @param  \App\Features\Events\Models\Event  $event
     * @param  list<string>  $referenceIds
     */
    public function syncReferences(PackageEvent $event, array $referenceIds): void
    {
        $event->getConnection()->transaction(function () use ($event, $referenceIds): void {
            $this->lock->handle($event);
            $before = $event->references()->get(['references.id', 'references.title'])->map(static fn (Model $row): array => $row->only(['id', 'title']))->all();
            $this->references->handle($event, 'reference', $referenceIds, 'book', 'public');
            $after = $event->references()->get(['references.id', 'references.title'])->map(static fn (Model $row): array => $row->only(['id', 'title']))->all();

            if ($after !== $before) {
                $this->listings->bustMajlisListing();
                $this->projections->enqueueEvent((string) $event->getKey());
            }

            $event->unsetRelation('references');
            $event->recordCustomAuditDifferences('sync', ['references' => $before], ['references' => $after]);
        });
    }

    /**
     * @param  \App\Features\Events\Models\Event  $event
     * @param  list<string>  $seriesIds
     */
    public function syncSeries(PackageEvent $event, array $seriesIds): void
    {
        $event->getConnection()->transaction(function () use ($event, $seriesIds): void {
            $this->lock->handle($event);
            $series = EventModel::new('series');
            $columns = [$series->qualifyColumn('id'), $series->qualifyColumn('title')];
            $before = $event->series()->get($columns)->map(static fn (Model $row): array => $row->only(['id', 'title']))->all();
            $this->series->handle($event, $seriesIds);
            $after = $event->series()->get($columns)->map(static fn (Model $row): array => $row->only(['id', 'title']))->all();

            if ($after !== $before) {
                $this->listings->bustMajlisListing();
                $this->projections->enqueueEvent((string) $event->getKey());
            }

            $event->unsetRelation('series');
            $event->recordCustomAuditDifferences('sync', ['series' => $before], ['series' => $after]);
        });
    }
}
