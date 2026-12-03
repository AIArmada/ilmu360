<?php

declare(strict_types=1);

namespace App\Features\Events\Observers;

use App\Features\Events\Actions\Authoring\SyncPendingEventProjectionsAction;
use App\Features\Events\Actions\Delete\RunEventDeletionLifecycleAction;
use App\Features\Events\Actions\Lifecycle\ApplyEventLifecycleEffectsAction;
use App\Features\Events\Models\Event;

final readonly class EventLifecycleObserver
{
    public function __construct(
        private SyncPendingEventProjectionsAction $projections,
        private RunEventDeletionLifecycleAction $deletion,
        private ApplyEventLifecycleEffectsAction $effects,
    ) {}

    public function created(Event $event): void
    {
        $this->effects->scheduleListingInvalidation($event);
    }

    public function updated(Event $event): void
    {
        $this->effects->scheduleListingInvalidation($event, includePrevious: true);
    }

    public function deleted(Event $event): void
    {
        $this->effects->scheduleListingInvalidation($event);
    }

    public function saved(Event $event): void
    {
        $this->projections->handle($event);
    }

    public function deleting(Event $event): void
    {
        $this->deletion->handle($event);
    }
}
