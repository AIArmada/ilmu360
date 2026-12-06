<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Actions\SaveRecipientPreference;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceData;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceKey;
use App\Features\Communications\Support\Normalization\NotificationPreferenceNormalizer;
use App\Features\Communications\Support\Recipient\NotificationRecipientSnapshot;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class SyncProfileNotificationSettingsAction
{
    use AsAction;

    public function __construct(
        private EnsureNotificationPreferencesAction $ensurePreferences,
        private SaveRecipientPreference $preferences,
        private ResolveNotificationRecipientModelAction $resolveRecipient,
    ) {}

    public function handle(NotificationRecipientSnapshot $recipient): void
    {
        $account = $this->resolveRecipient->handle($recipient->id);

        $account->getConnection()->transaction(function () use ($account, $recipient): void {
            $this->ensurePreferences->handle($recipient);

            $this->preferences->upsert($account, new RecipientPreferenceKey, new RecipientPreferenceData(
                timezone: NotificationPreferenceNormalizer::timezone(
                    NotificationPreferenceNormalizer::userTimezone($recipient->timezone),
                ),
            ));
        });
    }
}
