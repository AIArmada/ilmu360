<?php

declare(strict_types=1);

namespace App\Features\Communications\Support\Integration;

use AIArmada\Communications\Contracts\ConsentResolver;
use AIArmada\Communications\Data\ConsentDecisionData;
use App\Features\Communications\Api\NotificationChannel;
use Illuminate\Database\Eloquent\Model;

class AppConsentResolver implements ConsentResolver
{
    public function __construct(private readonly NotificationRecipientSettingsLookup $recipients) {}

    public function resolveConsent(
        ?string $recipientType,
        ?string $recipientId,
        string $channel,
        string $category,
    ): ConsentDecisionData {
        $recipient = $this->recipients->resolveRecipient($recipientType, $recipientId);

        if (! $recipient instanceof Model) {
            return new ConsentDecisionData(consented: true);
        }

        $appChannel = NotificationChannel::fromPackageConsentChannel($channel);

        if (! $appChannel instanceof NotificationChannel) {
            return new ConsentDecisionData(consented: true);
        }

        $hasActiveDestination = $this->recipients->hasActiveDestinationForRecipient(
            $recipient->getMorphClass(),
            (string) $recipient->getKey(),
            $appChannel->value,
        );

        return new ConsentDecisionData(
            consented: $hasActiveDestination,
            reason: $hasActiveDestination ? null : "no_active_destination_for_{$appChannel->value}",
        );
    }
}
