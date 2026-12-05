<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Actions\SyncSystemEmailDestination;
use App\Features\Communications\Support\Recipient\NotificationRecipientSnapshot;
use Carbon\CarbonImmutable;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class SyncSystemEmailDestinationAction
{
    use AsAction;

    public function __construct(private ResolveNotificationRecipientModelAction $resolveRecipient, private SyncSystemEmailDestination $sync) {}

    public function handle(NotificationRecipientSnapshot $recipient): void
    {
        $this->sync->handle(
            $this->resolveRecipient->handle($recipient->id),
            $recipient->email,
            $recipient->emailVerifiedAt === null ? null : CarbonImmutable::parse($recipient->emailVerifiedAt),
        );
    }
}
