<?php

declare(strict_types=1);

namespace App\Features\Communications\Services;

use AIArmada\Communications\Contracts\CommunicationManager;
use AIArmada\Communications\Data\CommunicationContextData;
use AIArmada\Communications\Exceptions\DuplicateCommunicationException;
use App\Features\Communications\Api\InAppNotificationPayload;
use App\Features\Communications\Api\NotificationDispatch;
use App\Features\Communications\Notifications\InAppNotification;
use App\Shared\Auth\AccountActor;

final readonly class NotificationDispatchService implements NotificationDispatch
{
    public function __construct(
        private CommunicationManager $communications,
    ) {}

    public function sendInAppToAccount(AccountActor $recipient, InAppNotificationPayload $payload): void
    {
        $fingerprint = $payload->meta['fingerprint'] ?? null;
        $context = is_string($fingerprint) && $fingerprint !== ''
            ? new CommunicationContextData(
                purpose: 'notification',
                subjectType: $payload->entityType,
                subjectId: $payload->entityId,
                idempotencyKey: sprintf(
                    'inapp:%s:%s:%s',
                    $fingerprint,
                    $recipient->actorType(),
                    $recipient->actorId(),
                ),
                metadata: [
                    'trigger' => $payload->trigger->value,
                    'pending_notification_id' => $payload->pendingNotificationId,
                ],
            )
            : null;

        try {
            $this->communications->notify($recipient, new InAppNotification($payload), $context);
        } catch (DuplicateCommunicationException) {
            return;
        }
    }
}
