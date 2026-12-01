<?php

namespace App\Features\Communications\EntryPoints\Channels;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Contracts\CommunicationRecorder;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Delivery\Support\GuardedDeliverySend;
use AIArmada\Communications\Features\Inbox\Actions\DispatchInboxNotificationAction;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use App\Features\Communications\Api\InAppNotificationMessage;
use App\Features\Communications\Api\NotificationTransport;
use App\Features\Communications\Support\Normalization\EnumMapper;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class InboxChannel
{
    public function __construct(
        private readonly DispatchInboxNotificationAction $dispatchAction,
        private readonly CommunicationRecorder $recorder,
    ) {}

    public function send(object $notifiable, Notification $notification): ?NotificationInbox
    {
        if (! $notification instanceof InAppNotificationMessage) {
            return null;
        }

        if (! $notifiable instanceof Model && ! $notifiable instanceof MorphMany) {
            throw new InvalidArgumentException('Inbox notifications require an Eloquent recipient.');
        }

        $deliveryId = GuardedDeliverySend::deliveryIdFor($notification, NotificationTransport::Inbox->value);

        if ($deliveryId === null) {
            return $this->write($notifiable, $notification);
        }

        $communicationId = GuardedDeliverySend::communicationIdOf($notification);

        return DB::transaction(function () use ($notifiable, $notification, $deliveryId, $communicationId): ?NotificationInbox {
            $delivery = GuardedDeliverySend::claim($deliveryId, $communicationId);

            if (! $delivery instanceof CommunicationDelivery || $communicationId === null) {
                GuardedDeliverySend::detach($notification, NotificationTransport::Inbox->value);

                return null;
            }

            $row = $this->write($notifiable, $notification);

            $this->recorder->markSent($communicationId, (string) $delivery->getKey(), []);

            return $row;
        });
    }

    private function write(Model|MorphMany $notifiable, InAppNotificationMessage $notification): NotificationInbox
    {
        $payload = $notification->inAppPayload();
        $family = EnumMapper::toPkgFamily($payload->family);
        $trigger = EnumMapper::toPkgTrigger($payload->trigger);
        $priority = EnumMapper::toPkgPriority($payload->priority);

        return OwnerContext::withOwner(null, fn (): NotificationInbox => $this->dispatchAction->handle(
            recipient: $notifiable,
            title: $payload->title,
            body: $payload->body,
            family: $family,
            priority: $priority,
            trigger: $trigger,
            data: [
                'action_url' => $payload->actionUrl,
                'entity_type' => $payload->entityType,
                'entity_id' => $payload->entityId,
                'meta' => $payload->meta,
                'occurred_at' => $payload->occurredAt,
                'pending_notification_id' => $payload->pendingNotificationId,
            ],
        ));
    }
}
