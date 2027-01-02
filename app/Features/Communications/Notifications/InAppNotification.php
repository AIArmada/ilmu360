<?php

declare(strict_types=1);

namespace App\Features\Communications\Notifications;

use AIArmada\Communications\Contracts\CommunicationContextAware;
use AIArmada\Communications\Traits\HasCommunicationContext;
use App\Features\Communications\Api\InAppNotificationMessage;
use App\Features\Communications\Api\InAppNotificationPayload;
use App\Features\Communications\Api\NotificationTransport;
use Illuminate\Notifications\Notification;

final class InAppNotification extends Notification implements CommunicationContextAware, InAppNotificationMessage
{
    use HasCommunicationContext;

    public function __construct(
        private readonly InAppNotificationPayload $payload,
    ) {}

    /**
     * @return list<string>
     */
    public function via(mixed $notifiable): array
    {
        return [NotificationTransport::Inbox->value];
    }

    public function inAppPayload(): InAppNotificationPayload
    {
        return $this->payload;
    }

    /** @return array<string, mixed> */
    public function toArray(mixed $notifiable): array
    {
        return $this->inAppPayload()->toArray();
    }
}
