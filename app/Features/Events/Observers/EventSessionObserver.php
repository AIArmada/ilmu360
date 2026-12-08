<?php

declare(strict_types=1);

namespace App\Features\Events\Observers;

use AIArmada\Events\Features\Catalog\Models\EventSession;
use App\Features\Events\Actions\Discovery\RefreshOccurrenceDiscoveryAction;

final readonly class EventSessionObserver
{
    public function __construct(private RefreshOccurrenceDiscoveryAction $discovery) {}

    public function saved(EventSession $session): void
    {
        if ($session->wasRecentlyCreated || $session->wasChanged()) {
            $this->discovery->handle($session->getConnection(), (string) $session->event_id, prewarm: false);
        }
    }

    public function deleted(EventSession $session): void
    {
        $this->discovery->handle($session->getConnection(), (string) $session->event_id, prewarm: false);
    }
}
