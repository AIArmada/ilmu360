<?php

declare(strict_types=1);

namespace App\Features\Communications\Support\Integration;

use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

final readonly class NotificationRecipientSettingsLookup
{
    public function resolveRecipient(?string $recipientType, ?string $recipientId): ?Model
    {
        if ($recipientType === null || $recipientId === null) {
            return null;
        }

        $modelClass = Relation::getMorphedModel($recipientType) ?? $recipientType;

        if (! is_a($modelClass, Model::class, true)) {
            return null;
        }

        return $modelClass::query()->find($recipientId);
    }

    public function hasActiveDestinationForRecipient(
        ?string $recipientType,
        ?string $recipientId,
        string $channel,
    ): bool {
        if ($recipientType === null || $recipientId === null) {
            return false;
        }

        return CommunicationDestination::forOwner()
            ->where('recipient_type', $recipientType)
            ->where('recipient_id', $recipientId)
            ->where('channel', $channel)
            ->where('status', 'active')
            ->exists();
    }
}
