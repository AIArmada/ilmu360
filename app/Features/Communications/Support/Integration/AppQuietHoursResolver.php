<?php

declare(strict_types=1);

namespace App\Features\Communications\Support\Integration;

use AIArmada\Communications\Contracts\QuietHoursResolver;
use AIArmada\Communications\Data\QuietHoursWindow;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

class AppQuietHoursResolver implements QuietHoursResolver
{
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
        if ($recipientType === null || $recipientId === null) {
            return null;
        }

        $modelClass = Relation::getMorphedModel($recipientType) ?? $recipientType;

        if (! is_a($modelClass, Model::class, true)) {
            return null;
        }

        $recipient = $modelClass::query()->find($recipientId);

        if (! $recipient instanceof Model) {
            return null;
        }

        $setting = app(NotificationRecipientSettingsLookup::class)->basePreferenceForRecipient($recipient->getMorphClass(), $recipientId);

        if (! $setting instanceof CommunicationPreference) {
            return null;
        }

        $start = $setting->quiet_hours_start;
        $end = $setting->quiet_hours_end;

        if (! is_string($start) || ! is_string($end)) {
            return null;
        }

        return new QuietHoursWindow($start, $end, new DateTimeZone(is_string($setting->timezone) ? $setting->timezone : 'UTC'));
    }
}
