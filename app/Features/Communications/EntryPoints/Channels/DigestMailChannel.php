<?php

declare(strict_types=1);

namespace App\Features\Communications\EntryPoints\Channels;

use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Delivery\Support\GuardedDeliverySend;
use App\Features\Communications\Api\NotificationTransport;
use App\Features\Communications\Notifications\ManagedNotification;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Throwable;

class DigestMailChannel
{
    public function __construct(
        private readonly MailFactory $mailer,
        private readonly Markdown $markdown,
    ) {}

    public function send(object $notifiable, Notification $notification): mixed
    {
        $deliveryId = GuardedDeliverySend::deliveryIdFor($notification, NotificationTransport::DigestMail->value);

        if ($deliveryId === null) {
            return $this->native()->send($notifiable, $notification);
        }

        $communicationId = GuardedDeliverySend::communicationIdOf($notification);

        if ($communicationId === null) {
            GuardedDeliverySend::detach($notification, NotificationTransport::DigestMail->value);

            return null;
        }

        $operation = $notification instanceof ManagedNotification
            ? $notification->operationSnapshot()
            : [];

        $claimed = DB::transaction(function () use ($deliveryId, $communicationId, $operation): ?array {
            $delivery = GuardedDeliverySend::claimExternal($deliveryId, $communicationId);

            if (! $delivery instanceof CommunicationDelivery) {
                return null;
            }

            $attempt = GuardedDeliverySend::startExternalAttempt($deliveryId, $delivery, $operation);

            return [(string) $delivery->getKey(), (string) $attempt->getKey()];
        });

        if (! is_array($claimed)) {
            GuardedDeliverySend::detach($notification, NotificationTransport::DigestMail->value);

            return null;
        }

        [$lockedDeliveryId, $attemptId] = $claimed;

        try {
            $response = $this->native()->send($notifiable, $notification);
        } catch (Throwable $sendException) {
            // Every send exception holds UNKNOWN: the committed attempt
            // began before native send, and the exception class cannot
            // prove the provider never accepted. The attempt stays
            // started-but-unresolved and the delivery stays Sending:
            // never an automatic Failed, resend, or release. The rethrow
            // fails the job loudly while the failure handler preserves
            // the ambiguous hold for authoritative or operator resolution.
            GuardedDeliverySend::detach($notification, NotificationTransport::DigestMail->value);

            throw $sendException;
        }

        $result = $this->resultFromResponse($response);

        try {
            $recorded = DB::transaction(fn (): bool => GuardedDeliverySend::recordExternalSent(
                $communicationId, $lockedDeliveryId, $attemptId, $result,
            ));
        } catch (Throwable $recordingException) {
            // Provider accepted but recording crashed: the attempt stays
            // started-without-response and the delivery stays Sending
            // (UNKNOWN). Never guess failure/success, never resend;
            // the channel throws so the job fails loudly while the
            // failure handler leaves the ambiguous delivery untouched
            // for authoritative or operator resolution.
            GuardedDeliverySend::detach($notification, NotificationTransport::DigestMail->value);

            throw $recordingException;
        }

        if (! $recorded) {
            GuardedDeliverySend::detach($notification, NotificationTransport::DigestMail->value);

            return $response;
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function resultFromResponse(mixed $response): array
    {
        if (is_object($response) && method_exists($response, 'toArray')) {
            $converted = $response->toArray();

            return is_array($converted) ? $converted : [];
        }

        if (is_array($response)) {
            return $response;
        }

        if (is_string($response) && $response !== '') {
            return ['provider_message_id' => $response];
        }

        if (is_object($response) && method_exists($response, 'getMessageId')) {
            $messageId = $response->getMessageId();

            return is_string($messageId) && $messageId !== '' ? ['provider_message_id' => $messageId] : [];
        }

        return [];
    }

    private function native(): MailChannel
    {
        return new MailChannel($this->mailer, $this->markdown);
    }
}
