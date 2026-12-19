<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Jobs;

use App\Features\Events\Contracts\EventShareCardPrewarm;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

#[Timeout(120)]
#[Tries(1)]
#[UniqueFor(3600)]
final class RenderShareCardJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $eventId,
    ) {
        $this->onQueue('media');
    }

    public function uniqueId(): string
    {
        return 'share-card-warm:'.$this->eventId;
    }

    public static function prewarmForEvent(mixed $eventId): void
    {
        if (! (bool) config('share-cards.prewarm_on_save', true)) {
            return;
        }

        if (! is_string($eventId) && ! is_int($eventId)) {
            return;
        }

        $eventId = (string) $eventId;

        if ($eventId === '') {
            return;
        }

        self::dispatch($eventId)->afterCommit();
    }

    public function handle(EventShareCardPrewarm $shareCards): void
    {
        try {
            $shareCards->prewarmEvent($this->eventId);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
