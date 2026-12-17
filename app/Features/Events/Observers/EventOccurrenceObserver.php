<?php

declare(strict_types=1);

namespace App\Features\Events\Observers;

use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use App\Features\Events\Actions\Discovery\RefreshOccurrenceDiscoveryAction;

final readonly class EventOccurrenceObserver
{
    public function __construct(
        private RefreshOccurrenceDiscoveryAction $discovery,
    ) {}

    public function saved(EventOccurrence $occurrence): void
    {
        if ($occurrence->wasRecentlyCreated || $occurrence->wasChanged()) {
            $this->discovery->handle($occurrence->getConnection(), (string) $occurrence->event_id, prewarm: true);
        }
    }

    public function deleted(EventOccurrence $occurrence): void
    {
        $this->discovery->handle($occurrence->getConnection(), (string) $occurrence->event_id, prewarm: false);
    }
}
