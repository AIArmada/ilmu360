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
use Illuminate\Support\Str;

final class NotifySavedSearchMatchesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public readonly string $eventId) {}

    public function handle(EventNotificationService $notifications): void
    {
        if (! Str::isUuid($this->eventId)) {
            return;
        }

        OwnerContext::withOwner(null, function () use ($notifications): void {
            $event = Event::query()->withoutOwnerScope()->whereKey($this->eventId)->first();

            if ($event instanceof Event) {
                OwnerContext::withOwner($event->owner, fn () => $notifications->notifySavedSearchMatches($event));
            }
        });
    }
}
