<?php

declare(strict_types=1);

namespace App\Features\Events\Observers;

use App\Features\Discovery\Api\DiscoveryProjectionSync;
use Illuminate\Database\Eloquent\Model;

final readonly class EventProjectionSyncObserver
{
    public function __construct(private DiscoveryProjectionSync $projections) {}

    public function created(Model $model): void
    {
        $this->sync($model);
    }

    public function updated(Model $model): void
    {
        $this->sync($model);
    }

    public function deleted(Model $model): void
    {
        $this->sync($model);
    }

    private function sync(Model $model): void
    {
        $eventId = $model->getAttribute('event_id');

        if (is_string($eventId) && $eventId !== '') {
            $this->projections->syncEvent($eventId);
        }
    }
}
