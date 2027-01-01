<?php

declare(strict_types=1);

namespace App\Features\Communications\Services;

use AIArmada\Communications\Contracts\CommunicationManager;
use AIArmada\Communications\Data\CommunicationContextData;
use AIArmada\Communications\Exceptions\DuplicateCommunicationException;
use App\Features\Communications\Api\InAppNotificationPayload;
use App\Features\Communications\Api\ManagedNotificationDelivery;
use App\Features\Communications\Api\ManagedNotificationDispatchRequest;
use App\Features\Communications\Api\ManagedNotificationMessage;
use App\Features\Communications\Api\NotificationDispatch;
use App\Features\Communications\Api\NotificationTransport;
use App\Features\Communications\Notifications\InAppNotification;
use App\Shared\Auth\AccountActor;
use Carbon\CarbonImmutable;

final readonly class NotificationDispatchService implements NotificationDispatch
{
    public function __construct(
        private CommunicationManager $communications,
        private ManagedNotificationDelivery $managedDelivery,
    ) {}

    public function sendInAppToAccount(AccountActor $recipient, InAppNotificationPayload $payload): void
    {
        $fingerprint = $payload->meta['fingerprint'] ?? null;

        if (is_string($fingerprint) && $fingerprint !== '') {
            $this->managedDelivery->adoptOrDispatch(new ManagedNotificationDispatchRequest(
                recipientId: $recipient->actorId(),
                idempotencyKey: sprintf(
                    'inapp:%s:%s:%s',
                    $fingerprint,
                    $recipient->actorType(),
                    $recipient->actorId(),
                ),
                category: 'transactional',
                priority: 'normal',
                timezone: null,
                metadata: [
                    'trigger' => $payload->trigger->value,
                    'pending_notification_id' => $payload->pendingNotificationId,
                ],
                message: self::managedMessage($payload),
                redriveMessage: self::managedMessage($payload),
                now: CarbonImmutable::now(),
                stalledMinutes: 1,
                purpose: 'notification',
                subjectType: $payload->entityType,
                subjectId: $payload->entityId,
            ));

            return;
        }

        try {
            $this->communications->notify($recipient, new InAppNotification($payload), new CommunicationContextData(
                purpose: 'notification',
                subjectType: $payload->entityType,
                subjectId: $payload->entityId,
                metadata: [
                    'trigger' => $payload->trigger->value,
                    'pending_notification_id' => $payload->pendingNotificationId,
                ],
            ));
        } catch (DuplicateCommunicationException) {
            return;
        }
    }

    private static function managedMessage(InAppNotificationPayload $payload): ManagedNotificationMessage
    {
        return new ManagedNotificationMessage(
            channels: [NotificationTransport::Inbox->value],
            inAppPayload: $payload,
            mailSubjectTranslationKey: $payload->title,
            mailBodyTranslationKey: $payload->body,
            mailReplacements: [],
            operationSnapshot: $payload->toArray(),
        );
    }
}
