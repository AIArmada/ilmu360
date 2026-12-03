<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use App\Features\Communications\Api\NotificationChannel;
use App\Shared\Auth\UserMorphType;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class FindPushDestinationByInstallationAction
{
    use AsAction;

    public function __construct(
        private UserMorphType $userMorphType,
    ) {}

    public function handle(string $accountId, string $installationId): ?CommunicationDestination
    {
        if (! Str::isUuid($accountId)) {
            return null;
        }

        $destination = CommunicationDestination::query()
            ->where('recipient_type', $this->userMorphType->morphClass())
            ->where('recipient_id', $accountId)
            ->where('channel', NotificationChannel::Push->value)
            ->lazyById(100)
            ->first(static fn (CommunicationDestination $destination): bool => $destination->address === $installationId);

        return $destination instanceof CommunicationDestination ? $destination : null;
    }
}
