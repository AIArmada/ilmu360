<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Jobs;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Events\Models\Event;
use App\Features\Events\Notifications\EventNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class NotifySavedSearchMatchesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public readonly string $eventId) {}

    public function handle(EventNotificationService $notifications): void
    {
        OwnerContext::withOwner(null, function () use ($notifications): void {
            $event = Event::query()->find($this->eventId);

            if ($event instanceof Event) {
                $notifications->notifySavedSearchMatches($event);
            }
        });
    }
}
