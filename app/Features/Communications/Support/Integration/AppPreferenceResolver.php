<?php

declare(strict_types=1);

namespace App\Features\Communications\Support\Integration;

use AIArmada\Communications\Contracts\PreferenceResolver;
use AIArmada\Communications\Enums\NotificationFamily;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceKey;
use AIArmada\Communications\Features\RecipientRouting\Queries\ReadRecipientPreferences;
use App\Features\Communications\Api\NotificationChannel;
use App\Features\Communications\Api\NotificationFamily as AppNotificationFamily;
use App\Features\Communications\Api\NotificationRuleScope;
use App\Features\Communications\Support\Normalization\EnumMapper;
use Illuminate\Database\Eloquent\Model;

class AppPreferenceResolver implements PreferenceResolver
{
    public function __construct(
        private readonly NotificationRecipientSettingsLookup $recipients,
        private readonly ReadRecipientPreferences $preferences,
    ) {}

    public function isEnabled(
        ?string $recipientType,
        ?string $recipientId,
        string $channel,
        string $category,
    ): bool {
        $recipient = $this->recipients->resolveRecipient($recipientType, $recipientId);

        if (! $recipient instanceof Model) {
            return true;
        }

        $family = NotificationFamily::tryFrom($category);
        $appFamily = $family === null ? null : EnumMapper::toAppFamily($family);
        $keys = [new RecipientPreferenceKey];

        if ($appFamily instanceof AppNotificationFamily) {
            $keys[] = new RecipientPreferenceKey(scopeType: NotificationRuleScope::Family->value, scopeKey: $appFamily->value);
        }

        $settings = $this->preferences->handle($recipient->getMorphClass(), (string) $recipient->getKey(), ...$keys);
        $base = $settings[0];

        if ($base === null) {
            return true;
        }

        $channels = $base->metadata['channels'] ?? null;

        if (is_array($channels) && ! in_array($this->mapChannel($channel), $channels, true)) {
            return false;
        }

        return ! $appFamily instanceof AppNotificationFamily || ($settings[1]->enabledAt ?? null) !== null;
    }

    public function isOptedIn(
        ?string $recipientType,
        ?string $recipientId,
        string $channel,
        string $category,
    ): ?bool {
        $recipient = $this->recipients->resolveRecipient($recipientType, $recipientId);

        if (! $recipient instanceof Model) {
            return null;
        }

        [$setting] = $this->preferences->handle($recipient->getMorphClass(), (string) $recipient->getKey(), new RecipientPreferenceKey);
        $channels = $setting?->metadata['channels'] ?? null;

        return is_array($channels) ? in_array($this->mapChannel($channel), $channels, true) : null;
    }

    private function mapChannel(string $channel): string
    {
        return NotificationChannel::fromPackagePreferenceChannel($channel)->value ?? $channel;
    }
}
