<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use App\Features\Events\EntryPoints\Jobs\DispatchEventChangeNoticeJob;
use App\Features\Events\Models\EventChangeNoticeDelivery;
use Illuminate\Support\Facades\DB;

final class EventChangeNoticeOutbox
{
    public function schedule(
        string $announcementId,
        string $eventId,
        ?string $ownerType,
        ?string $ownerId,
        string $kind = EventChangeNoticeDelivery::KIND_ANNOUNCEMENT,
    ): string {
        $ownerType = $ownerType !== null && $ownerId !== null ? $ownerType : null;
        $ownerId = $ownerType !== null ? $ownerId : null;

        $delivery = EventChangeNoticeDelivery::query()->firstOrCreate(
            [
                'announcement_id' => $announcementId,
                'kind' => $kind,
            ],
            [
                'event_id' => $eventId,
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'status' => EventChangeNoticeDelivery::STATUS_PENDING,
                'attempts' => 0,
                'available_at' => now(),
            ],
        );

        return (string) $delivery->getKey();
    }

    public function dispatchAfterCommit(string $deliveryId): void
    {
        DB::afterCommit(function () use ($deliveryId): void {
            $this->dispatch($deliveryId);
        });
    }

    public function dispatch(string $deliveryId): void
    {
        $delivery = EventChangeNoticeDelivery::query()->find($deliveryId);

        if (! $delivery instanceof EventChangeNoticeDelivery
            || $delivery->status === EventChangeNoticeDelivery::STATUS_DELIVERED) {
            return;
        }

        DispatchEventChangeNoticeJob::dispatch(
            deliveryId: (string) $delivery->getKey(),
            ownerType: $delivery->owner_type,
            ownerId: $delivery->owner_id,
            ownerIsGlobal: $delivery->owner_type === null,
        );
    }
}
