<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Jobs;

use AIArmada\CommerceSupport\Contracts\OwnerScopedJob;
use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Traits\OwnerContextJob;
use App\Features\Events\Contracts\EventChangeNoticeNotifier;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Events\Models\EventChangeNoticeDelivery;
use App\Features\Events\Notifications\EventNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class DispatchEventChangeNoticeJob implements OwnerScopedJob, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use OwnerContextJob;
    use Queueable;

    public function __construct(
        public readonly string $deliveryId,
        public readonly ?string $ownerType = null,
        public readonly ?string $ownerId = null,
        public readonly bool $ownerIsGlobal = true,
    ) {
        $this->onQueue((string) config('events.change_notices.queue', 'default'));
    }

    public function ownerContext(): OwnerJobContext
    {
        if ($this->ownerType === null || $this->ownerId === null) {
            return OwnerJobContext::explicitGlobal();
        }

        return new OwnerJobContext(
            ownerType: $this->ownerType,
            ownerId: $this->ownerId,
            ownerIsGlobal: false,
        );
    }

    protected function performJob(): void
    {
        $claimed = DB::transaction(function (): ?EventChangeNoticeDelivery {
            $delivery = EventChangeNoticeDelivery::query()->whereKey($this->deliveryId)->lockForUpdate()->first();

            if (! $delivery instanceof EventChangeNoticeDelivery) {
                return null;
            }

            if ($delivery->status === EventChangeNoticeDelivery::STATUS_DELIVERED) {
                return null;
            }

            $now = now();

            if ($delivery->status === EventChangeNoticeDelivery::STATUS_DISPATCHING
                && $delivery->dispatched_at !== null
                && $delivery->dispatched_at->gt($now->copy()->subMinutes(self::staleMinutes()))) {
                return null;
            }

            if ($delivery->attempts >= self::maxAttempts()) {
                $delivery->forceFill([
                    'status' => EventChangeNoticeDelivery::STATUS_FAILED,
                    'last_error' => $delivery->last_error ?? __('Delivery retry limit reached.'),
                ])->save();

                return null;
            }

            if ($delivery->available_at !== null && $delivery->available_at->isFuture()) {
                return null;
            }

            $delivery->forceFill([
                'status' => EventChangeNoticeDelivery::STATUS_DISPATCHING,
                'attempts' => $delivery->attempts + 1,
                'dispatched_at' => $now,
                'last_error' => null,
            ])->save();

            return $delivery;
        });

        if (! $claimed instanceof EventChangeNoticeDelivery) {
            return;
        }

        try {
            $announcement = EventChangeAnnouncement::query()->find($claimed->announcement_id);

            if (! $announcement instanceof EventChangeAnnouncement) {
                throw new RuntimeException("Event change announcement [{$claimed->announcement_id}] was not found.");
            }

            $event = Event::query()->withoutOwnerScope()->find($claimed->event_id);

            if (! $event instanceof Event) {
                throw new RuntimeException("Event [{$claimed->event_id}] was not found.");
            }

            OwnerContext::withOwner($event->owner, function () use ($claimed, $announcement, $event): void {
                if ($claimed->kind === EventChangeNoticeDelivery::KIND_SUBMISSION_CANCELLED) {
                    $actorId = is_string($announcement->created_by_id) ? $announcement->created_by_id : '';
                    app(EventNotificationService::class)->notifySubmissionCancelled(
                        $event,
                        $actorId,
                        (string) $announcement->getKey(),
                    );

                    return;
                }

                app(EventChangeNoticeNotifier::class)->notify((string) $announcement->getKey());
            });

            DB::transaction(function () use ($claimed): void {
                $delivery = EventChangeNoticeDelivery::query()
                    ->whereKey($claimed->getKey())
                    ->where('attempts', $claimed->attempts)
                    ->where('status', EventChangeNoticeDelivery::STATUS_DISPATCHING)
                    ->lockForUpdate()
                    ->first();

                if ($delivery instanceof EventChangeNoticeDelivery) {
                    $delivery->forceFill([
                        'status' => EventChangeNoticeDelivery::STATUS_DELIVERED,
                        'dispatched_at' => now(),
                        'last_error' => null,
                    ])->save();
                }
            });
        } catch (Throwable $exception) {
            DB::transaction(function () use ($claimed, $exception): void {
                $delivery = EventChangeNoticeDelivery::query()
                    ->whereKey($claimed->getKey())
                    ->where('attempts', $claimed->attempts)
                    ->where('status', EventChangeNoticeDelivery::STATUS_DISPATCHING)
                    ->lockForUpdate()
                    ->first();

                if (! $delivery instanceof EventChangeNoticeDelivery) {
                    return;
                }

                $backoff = clamp($delivery->attempts * 2, 1, 60);
                $delivery->forceFill([
                    'status' => EventChangeNoticeDelivery::STATUS_FAILED,
                    'available_at' => now()->addMinutes($backoff),
                    'last_error' => mb_substr($exception->getMessage(), 0, 2000),
                ])->save();
            });

            throw $exception;
        }
    }

    public static function maxAttempts(): int
    {
        return max(1, (int) config('events.change_notices.max_attempts', 5));
    }

    public static function staleMinutes(): int
    {
        return max(1, (int) config('events.change_notices.stale_minutes', 10));
    }
}
