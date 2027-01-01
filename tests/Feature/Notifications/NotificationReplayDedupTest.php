<?php

declare(strict_types=1);

use AIArmada\Communications\EntryPoints\Jobs\DispatchManagedNotificationJob;
use AIArmada\Communications\Enums\NotificationPriority;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Communications\Models\Communication;
use App\Features\Communications\Api\InAppNotificationPayload;
use App\Features\Communications\Api\NotificationDispatch;
use App\Features\Communications\Api\NotificationFamily;
use App\Features\Communications\Api\NotificationTransport;
use App\Features\Communications\Api\NotificationTrigger;
use App\Features\Communications\Notifications\InAppNotification;
use App\Models\User;
use Illuminate\Support\Str;

it('does not duplicate inbox rows when a context-bound in-app notification is replayed', function (): void {
    $recipient = User::factory()->create();
    $payload = new InAppNotificationPayload(
        pendingNotificationId: (string) Str::uuid(),
        family: NotificationFamily::EventUpdates,
        trigger: NotificationTrigger::EventApproved,
        priority: NotificationPriority::Normal,
        title: 'Replay Guard Title',
        body: 'Replay Guard Body',
        meta: ['fingerprint' => 'replay-guard-1'],
    );

    app(NotificationDispatch::class)->sendInAppToAccount($recipient, $payload);

    $communication = Communication::query()->whereNotNull('idempotency_key')->sole();
    $delivery = CommunicationDelivery::query()->where('communication_id', $communication->getKey())->sole();

    $channel = NotificationTransport::Inbox->value;

    $replayed = new InAppNotification($payload);
    $replayed->withCommunicationContext(
        (string) $communication->getKey(),
        [$channel => (string) $delivery->getKey()],
        $communication->owner_type,
        $communication->owner_id,
    );

    $replay = static fn () => DispatchManagedNotificationJob::dispatch(
        notifiable: $recipient,
        notification: $replayed,
        channels: [$channel],
        ownerType: $communication->owner_type,
        ownerId: $communication->owner_id,
        ownerIsGlobal: $communication->owner_type === null,
    );

    $replay();
    $replay();

    expect(NotificationInbox::query()
        ->where('recipient_id', (string) $recipient->getKey())
        ->where('title', 'Replay Guard Title')
        ->count())->toBe(1);
});
