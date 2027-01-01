<?php

declare(strict_types=1);

namespace App\Features\Events\Support;

use App\Features\Events\Models\Event;
use App\Models\User;

final class EventCreationWriteContext
{
    /**
     * @var list<array{userId: string, tenantKey: string, eventId: ?string}>
     */
    private array $stack = [];

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function run(User $user, string $tenantKey, callable $callback): mixed
    {
        $this->stack[] = [
            'userId' => (string) $user->getKey(),
            'tenantKey' => $tenantKey,
            'eventId' => null,
        ];

        try {
            return $callback();
        } finally {
            array_pop($this->stack);
        }
    }

    public function bindEvent(Event $event): void
    {
        if ($this->stack === []) {
            return;
        }

        $index = array_key_last($this->stack);
        $this->stack[$index]['eventId'] = (string) $event->getKey();
    }

    public function eventIdFor(User $user, string $tenantKey): ?string
    {
        $entry = end($this->stack);

        return is_array($entry)
            && $entry['userId'] === (string) $user->getKey()
            && $entry['tenantKey'] === $tenantKey
            ? $entry['eventId']
            : null;
    }
}
