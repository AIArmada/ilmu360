<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions\Inbox;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Features\Inbox\Actions\ManageInboxEntries;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use App\Shared\Auth\AccountDirectory;
use App\Shared\Auth\UserMorphType;
use App\Shared\Signals\SignalRecorder;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class MarkAllNotificationInboxMessagesReadAction
{
    use AsAction;

    public function __construct(
        private ResolveNotificationInboxRecipientAction $resolveRecipient,
        private ManageInboxEntries $notificationInboxService,
        private SignalRecorder $signals,
        private UserMorphType $userMorphType,
        private AccountDirectory $accounts,
    ) {}

    public function handle(string $accountId): int
    {
        return DB::transaction(fn (): int => OwnerContext::withOwner(null, function () use ($accountId): int {
            $this->accounts->lockForUpdate($accountId);

            $recipient = $this->resolveRecipient->handle($accountId);
            $unreadMessages = NotificationInbox::query()
                ->where('recipient_type', $this->userMorphType->morphClass())
                ->where('recipient_id', $accountId)
                ->whereNull('archived_at')
                ->whereNull('read_at');

            $updated = $unreadMessages->count();

            if ($updated > 0) {
                $this->notificationInboxService->markAllAsRead(
                    $recipient->morphMany(NotificationInbox::class, 'recipient')->whereNull('archived_at'),
                );
                $this->signals->record(
                    eventName: 'notification.read_all',
                    eventCategory: 'notification',
                    actorId: $accountId,
                    properties: [
                        'updated_count' => $updated,
                    ],
                    request: request(),
                );
            }

            return $updated;
        }));
    }
}
