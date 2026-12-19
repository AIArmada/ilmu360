<?php

declare(strict_types=1);

namespace App\Features\Events\Persistence;

use App\Features\Events\Models\Event;

final readonly class EventStatusWriter
{
    /**
     * @param  string  $status  State class-string or backing value.
     * @param  array<string, mixed>  $attributes
     */
    public function apply(Event $event, string $status, array $attributes = []): void
    {
        $event->status = $status;

        foreach ($attributes as $attribute => $value) {
            $event->setAttribute($attribute, $value);
        }

        if (! $event->save()) {
            throw new \RuntimeException('Event status update was vetoed.');
        }
    }
}
