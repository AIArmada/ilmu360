<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Schedule;

use AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction;
use AIArmada\Events\Features\Catalog\Actions\UpdateEventSessionAction;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class SaveSessionAction
{
    use AsAction;

    public function __construct(
        private CreateEventSessionAction $createSession,
        private UpdateEventSessionAction $updateSession,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function handle(
        Event $event,
        string $occurrenceId,
        array $attributes,
        ?string $sessionId = null,
    ): EventSession {
        if ($sessionId !== null) {
            $session = EventSession::query()
                ->whereKey($sessionId)
                ->where('event_occurrence_id', $occurrenceId)
                ->where('event_id', $event->getKey())
                ->firstOrFail();

            $result = $this->updateSession->handle($session, $attributes);

            return $result['session'];
        }

        /** @var EventOccurrence $occurrence */
        $occurrence = $event->occurrences()
            ->whereKey($occurrenceId)
            ->firstOrFail();

        return $this->createSession->handle($occurrence, $attributes);
    }
}
