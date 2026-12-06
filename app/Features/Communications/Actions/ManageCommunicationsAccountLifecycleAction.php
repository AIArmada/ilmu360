<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\Inbox\Actions\ManageRecipientInboxLifecycle;
use AIArmada\Communications\Features\RecipientRouting\Actions\ManageRecipientRoutingLifecycle;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientRoutingSnapshot;
use App\Features\Communications\Persistence\AccountInboxSnapshotStore;
use RuntimeException;

final readonly class ManageCommunicationsAccountLifecycleAction
{
    public function __construct(
        private ResolveNotificationRecipientModelAction $resolveRecipient,
        private ManageRecipientRoutingLifecycle $routing,
        private ManageRecipientInboxLifecycle $inboxes,
        private AccountInboxSnapshotStore $snapshots,
    ) {}

    /** @return array<string, mixed> */
    public function snapshot(string $accountId): array
    {
        $recipient = $this->resolveRecipient->handle($accountId);

        return $recipient->getConnection()->transaction(function () use ($recipient): array {
            $routing = $this->routing->snapshot($recipient);

            return [
                'notification_setting' => $routing->basePreference,
                'notification_destinations' => $routing->destinations,
                'notification_inbox_snapshot' => $this->snapshots->capture($recipient),
            ];
        });
    }

    public function detach(string $accountId): void
    {
        $recipient = $this->resolveRecipient->handle($accountId);
        $recipient->getConnection()->transaction(function () use ($recipient): void {
            $this->routing->detach($recipient);
            $this->inboxes->detach($recipient);
        });
    }

    /** @param array<string, mixed> $snapshot */
    public function restore(string $accountId, array $snapshot): void
    {
        $recipient = $this->resolveRecipient->handle($accountId);
        $recipient->getConnection()->transaction(function () use ($recipient, $snapshot): void {
            if (! array_key_exists('notification_inbox_snapshot', $snapshot)) {
                throw new RuntimeException('Invalid communications account snapshot.');
            }

            $preference = $snapshot['notification_setting'] ?? null;
            $this->routing->restore($recipient, new RecipientRoutingSnapshot(
                is_array($preference) ? $preference : null,
                $this->rows($snapshot['notification_destinations'] ?? null),
            ));
            $this->snapshots->restore($recipient, $snapshot['notification_inbox_snapshot']);
        });
    }

    /** @return list<array<string, mixed>> */
    private function rows(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }
}
