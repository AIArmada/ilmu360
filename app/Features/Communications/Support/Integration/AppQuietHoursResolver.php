<?php

declare(strict_types=1);

namespace App\Features\Communications\Support\Integration;

use AIArmada\Communications\Contracts\QuietHoursResolver;
use AIArmada\Communications\Data\QuietHoursWindow;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceKey;
use AIArmada\Communications\Features\RecipientRouting\Queries\ReadRecipientPreferences;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;

class AppQuietHoursResolver implements QuietHoursResolver
{
    public function __construct(
        private readonly NotificationRecipientSettingsLookup $recipients,
        private readonly ReadRecipientPreferences $preferences,
    ) {}

    public function isInQuietHours(
        ?string $recipientType,
        ?string $recipientId,
    ): bool {
        return $this->resolveWindow($recipientType, $recipientId)?->contains(CarbonImmutable::now('UTC')) ?? false;
    }

    public function nextAllowedAt(
        ?string $recipientType,
        ?string $recipientId,
    ): ?string {
        return $this->resolveWindow($recipientType, $recipientId)?->nextAllowedAt(CarbonImmutable::now('UTC'))?->format(DATE_ATOM);
    }

    private function resolveWindow(?string $recipientType, ?string $recipientId): ?QuietHoursWindow
    {
        $recipient = $this->recipients->resolveRecipient($recipientType, $recipientId);

        if (! $recipient instanceof Model) {
            return null;
        }

        [$setting] = $this->preferences->handle($recipient->getMorphClass(), (string) $recipient->getKey(), new RecipientPreferenceKey);

        if ($setting === null || $setting->quietHoursStart === null || $setting->quietHoursEnd === null) {
            return null;
        }

        return new QuietHoursWindow($setting->quietHoursStart, $setting->quietHoursEnd, new DateTimeZone($setting->quietHoursTimezone ?? $setting->timezone ?? 'UTC'));
    }
}
