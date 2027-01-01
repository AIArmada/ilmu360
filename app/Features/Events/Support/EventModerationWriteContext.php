<?php

declare(strict_types=1);

namespace App\Features\Events\Support;

use App\Features\Events\Models\Event;
use App\Models\User;

final class EventModerationWriteContext
{
    /**
     * @var list<array{userId: string, eventId: string}>
     */
    private array $stack = [];

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function run(User $user, Event $event, callable $callback): mixed
    {
        $this->stack[] = [
            'userId' => (string) $user->getKey(),
            'eventId' => (string) $event->getKey(),
        ];

        try {
            return $callback();
        } finally {
            array_pop($this->stack);
        }
    }

    public function allows(User $user, Event $event): bool
    {
        $entry = end($this->stack);

        return is_array($entry)
            && $entry['userId'] === (string) $user->getKey()
            && $entry['eventId'] === (string) $event->getKey();
    }
}
