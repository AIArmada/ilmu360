<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Actions\SaveRecipientPreference;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceData;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceKey;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use App\Features\Communications\Api\NotificationCatalog;
use App\Features\Communications\Api\NotificationFamily;
use App\Features\Communications\Api\NotificationRuleScope;
use App\Features\Communications\Support\Normalization\NotificationPreferenceNormalizer;
use App\Features\Communications\Support\Recipient\NotificationRecipientSnapshot;
use Illuminate\Support\Collection;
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
            $this->preferences->ensure($account, new RecipientPreferenceKey, new RecipientPreferenceData(
                locale: app()->getLocale(),
                timezone: NotificationPreferenceNormalizer::userTimezone($recipient->timezone),
                enabledAt: now(),
                metadata: ['channels' => NotificationPreferenceNormalizer::defaultChannels()],
            ));

            $existingScopeKeys = CommunicationPreference::forOwner()
                ->where('recipient_type', $account->getMorphClass())
                ->where('recipient_id', $account->getKey())
                ->whereNotNull('scope_type')
                ->get(['scope_type', 'scope_key'])
                ->groupBy(static fn (CommunicationPreference $preference): string => (string) $preference->scope_type)
                ->map(static fn (Collection $preferences): array => $preferences->pluck('scope_key')->all());

            $timestamp = now();
            foreach (NotificationCatalog::families() as $key => $definition) {
                if (! in_array($key, $existingScopeKeys->get(NotificationRuleScope::Family->value, []), true)) {
                    $this->preferences->ensure($account, new RecipientPreferenceKey(scopeType: NotificationRuleScope::Family->value, scopeKey: $key), new RecipientPreferenceData(
                        enabledAt: $key === NotificationFamily::Sharing->value ? null : $timestamp,
                        source: 'system',
                        metadata: ['cadence' => $definition['default_cadence']->value],
                    ));
                }
            }

            foreach (array_keys(NotificationCatalog::triggers()) as $key) {
                if (! in_array($key, $existingScopeKeys->get(NotificationRuleScope::Trigger->value, []), true)) {
                    $this->preferences->ensure($account, new RecipientPreferenceKey(scopeType: NotificationRuleScope::Trigger->value, scopeKey: $key), new RecipientPreferenceData(
                        enabledAt: $timestamp,
                        source: 'system',
                        metadata: [],
                    ));
                }
            }

            $this->syncEmailDestination->handle($recipient);
        });
    }
}
