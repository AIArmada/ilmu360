<?php

declare(strict_types=1);

namespace App\Features\Events\Observers;

use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Events\Actions\Projection\InvalidateEventKeyPersonCardsAction;
use Illuminate\Database\Eloquent\Model;

final readonly class EventKeyPersonObserver
{
    public function __construct(
        private InvalidateEventKeyPersonCardsAction $effects,
        private DiscoveryProjectionSync $projections,
    ) {}

    public function created(Model $model): void
    {
        $this->handle($model);
    }

    public function updated(Model $model): void
    {
        $this->handle($model);
    }

    public function deleted(Model $model): void
    {
        $this->handle($model);
    }

    private function handle(Model $model): void
    {
        $this->effects->handle();

        $eventId = $model->getAttribute('event_id');

        if (is_string($eventId) && $eventId !== '') {
            $this->projections->syncEvent($eventId);
        }
    }
}
