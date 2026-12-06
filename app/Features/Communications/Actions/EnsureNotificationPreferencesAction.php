<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Actions\SaveRecipientPreference;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceData;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceKey;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceWrite;
use App\Features\Communications\Api\NotificationCatalog;
use App\Features\Communications\Api\NotificationFamily;
use App\Features\Communications\Api\NotificationRuleScope;
use App\Features\Communications\Support\Normalization\NotificationPreferenceNormalizer;
use App\Features\Communications\Support\Recipient\NotificationRecipientSnapshot;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class EnsureNotificationPreferencesAction
{
    use AsAction;

    public function __construct(
        private SaveRecipientPreference $preferences,
        private ResolveNotificationRecipientModelAction $resolveRecipient,
        private SyncSystemEmailDestinationAction $syncEmailDestination,
    ) {}

    public function handle(NotificationRecipientSnapshot $recipient): void
    {
        $account = $this->resolveRecipient->handle($recipient->id);
        $account->getConnection()->transaction(function () use ($recipient, $account): void {
            $account->newQuery()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
            $timestamp = now();
            $writes = [new RecipientPreferenceWrite(new RecipientPreferenceKey, new RecipientPreferenceData(
                locale: app()->getLocale(),
                timezone: NotificationPreferenceNormalizer::userTimezone($recipient->timezone),
                enabledAt: $timestamp,
                metadata: ['channels' => NotificationPreferenceNormalizer::defaultChannels()],
            ))];

            foreach (NotificationCatalog::families() as $key => $definition) {
                $writes[] = new RecipientPreferenceWrite(new RecipientPreferenceKey(scopeType: NotificationRuleScope::Family->value, scopeKey: $key), new RecipientPreferenceData(
                    enabledAt: $key === NotificationFamily::Sharing->value ? null : $timestamp,
                    source: 'system',
                    metadata: ['cadence' => $definition['default_cadence']->value],
                ));
            }

            foreach (array_keys(NotificationCatalog::triggers()) as $key) {
                $writes[] = new RecipientPreferenceWrite(new RecipientPreferenceKey(scopeType: NotificationRuleScope::Trigger->value, scopeKey: $key), new RecipientPreferenceData(
                    enabledAt: $timestamp,
                    source: 'system',
                    metadata: [],
                ));
            }

            $this->preferences->ensureMany($account, $writes);
            $this->syncEmailDestination->handle($recipient);
        });
    }
}
