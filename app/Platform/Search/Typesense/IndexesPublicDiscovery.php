<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

trait IndexesPublicDiscovery
{
    use \Laravel\Scout\Searchable {
        searchable as private searchableViaScout;
        unsearchable as private unsearchableViaScout;
        searchableSync as private searchableSyncViaScout;
        unsearchableSync as private unsearchableSyncViaScout;
        searchableAs as private scoutIndexName;
    }

    public function searchableAs(): string
    {
        return config('discovery.typesense.outbox_enabled') && config('scout.driver') === 'typesense'
            ? app(DiscoveryDocumentProvider::class)->aliasFor($this)
            : $this->scoutIndexName();
    }

    /** @return void */
    public function searchable()
    {
        if (app(DiscoverySearchEnqueuer::class)->enabled()) {
            app(DiscoverySearchEnqueuer::class)->enqueueModel($this);

            return;
        }

        $this->searchableViaScout();
    }

    /** @return void */
    public function unsearchable()
    {
        if (app(DiscoverySearchEnqueuer::class)->enabled()) {
            $surface = app(DiscoveryDocumentProvider::class)->surfaceForModel($this);

            if ($surface !== null) {
                app(DiscoverySearchEnqueuer::class)->enqueueDeletion($surface, (string) $this->getKey(), $this->getConnectionName());
            }

            return;
        }

        $this->unsearchableViaScout();
    }

    /** @return void */
    public function searchableSync()
    {
        if (app(DiscoverySearchEnqueuer::class)->enabled()) {
            app(DiscoverySearchEnqueuer::class)->enqueueModel($this);

            return;
        }

        $this->searchableSyncViaScout();
    }

    /** @return void */
    public function unsearchableSync()
    {
        if (app(DiscoverySearchEnqueuer::class)->enabled()) {
            $surface = app(DiscoveryDocumentProvider::class)->surfaceForModel($this);

            if ($surface !== null) {
                app(DiscoverySearchEnqueuer::class)->enqueueDeletion($surface, (string) $this->getKey(), $this->getConnectionName());
            }

            return;
        }

        $this->unsearchableSyncViaScout();
    }
}
