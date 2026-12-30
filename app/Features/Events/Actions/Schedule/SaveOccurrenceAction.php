<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Schedule;

use AIArmada\Events\Features\Catalog\Actions\CreateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Actions\UpdateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class SaveOccurrenceAction
{
    use AsAction;

    public function __construct(
        private CreateEventOccurrenceAction $createOccurrence,
        private UpdateEventOccurrenceAction $updateOccurrence,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function handle(Event $event, array $attributes, ?string $occurrenceId = null): EventOccurrence
    {
        if ($occurrenceId === null) {
            return DB::transaction(function () use ($event, $attributes): EventOccurrence {
                $event->newQuery()->whereKey($event->getKey())->lockForUpdate()->firstOrFail();

                return $this->createOccurrence->handle($event, $attributes);
            });
        }

        return DB::transaction(function () use ($event, $attributes, $occurrenceId): EventOccurrence {
            $event = $event->newQuery()->whereKey($event->getKey())->lockForUpdate()->firstOrFail();
            $occurrence = $event->occurrences()
                ->whereKey($occurrenceId)
                ->lockForUpdate()
                ->firstOrFail();

            $result = $this->updateOccurrence->handle($occurrence, $attributes);

            return $result['occurrence'];
        });
    }
}
