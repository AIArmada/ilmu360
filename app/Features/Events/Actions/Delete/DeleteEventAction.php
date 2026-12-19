<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Delete;

use App\Features\Events\Models\Event;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class DeleteEventAction
{
    use AsAction;

    public function handle(string $eventId): bool
    {
        if (! Str::isUuid($eventId)) {
            return false;
        }

        $event = Event::query()->withoutOwnerScope()->find($eventId);

        if (! $event instanceof Model) {
            return false;
        }

        return (bool) $event->delete();
    }
}
