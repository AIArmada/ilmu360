<?php

declare(strict_types=1);

namespace App\Features\Communications\Actions;

use AIArmada\Communications\Features\RecipientRouting\Actions\SaveRecipientPreference;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceData;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceKey;
use AIArmada\Communications\Features\RecipientRouting\Data\RecipientPreferenceWrite;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use App\Features\Communications\Api\NotificationCadence;
use App\Features\Communications\Api\NotificationCatalog;
use App\Features\Communications\Api\NotificationRuleScope;
use App\Features\Communications\Support\Normalization\NotificationPreferenceNormalizer;
use App\Features\Communications\Support\Recipient\NotificationRecipientSnapshot;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class SaveNotificationPreferencesAction
{
    use AsAction;

    public function __construct(
        private EnsureNotificationPreferencesAction $ensurePreferences,
        private SaveRecipientPreference $preferences,
        private ResolveNotificationRecipientModelAction $resolveRecipient,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(NotificationRecipientSnapshot $recipient, array $payload): void
    {
        Validator::make($payload, [
            'settings' => ['sometimes', 'array'],
            'settings.quiet_hours_start' => ['nullable', 'regex:/^(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?$/D'],
            'settings.quiet_hours_end' => ['nullable', 'regex:/^(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?$/D'],
            'settings.channels' => ['sometimes', 'array', 'list', 'max:3'],
            'settings.channels.*' => ['required', 'string', 'distinct', Rule::in(NotificationCatalog::supportedChannels())],
            'families' => ['sometimes', 'array'],
            'families.*' => ['array'],
            'families.*.enabled' => ['sometimes', 'required', 'boolean'],
            'families.*.cadence' => ['sometimes', 'required', Rule::enum(NotificationCadence::class)],
            'triggers' => ['sometimes', 'array'],
            'triggers.*' => ['array'],
            'triggers.*.enabled' => ['sometimes', 'required', 'boolean'],
        ])->validate();

        $account = $this->resolveRecipient->handle($recipient->id);
        $account->getConnection()->transaction(function () use ($recipient, $payload, $account): void {
            $account->newQuery()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
            $this->ensurePreferences->handle($recipient);

            $setting = CommunicationPreference::forOwner()
                ->where('recipient_type', $recipient->recipientType)
                ->where('recipient_id', $recipient->id)
                ->whereNull('channel')
                ->whereNull('category')
                ->whereNull('scope_type')
                ->firstOrFail();

            /** @var array<string, mixed> $settingsInput */
            $settingsInput = Arr::get($payload, 'settings', []);

            $metadata = is_array($setting->metadata) ? $setting->metadata : [];
            $writes = [new RecipientPreferenceWrite(new RecipientPreferenceKey, new RecipientPreferenceData(
                locale: (string) ($setting->locale ?: app()->getLocale()),
                timezone: NotificationPreferenceNormalizer::userTimezone($recipient->timezone),
                quietHoursStart: NotificationPreferenceNormalizer::time(Arr::get($settingsInput, 'quiet_hours_start', $setting->quiet_hours_start)),
                quietHoursEnd: NotificationPreferenceNormalizer::time(Arr::get($settingsInput, 'quiet_hours_end', $setting->quiet_hours_end)),
                metadata: array_replace($metadata, [
                    'channels' => NotificationPreferenceNormalizer::channels(Arr::get($settingsInput, 'channels', $metadata['channels'] ?? null)),
                ]),
            ))];

            $rules = CommunicationPreference::forOwner()
                ->where('recipient_type', $recipient->recipientType)
                ->where('recipient_id', $recipient->id)
                ->whereNotNull('scope_type')
                ->get()
                ->keyBy(static fn (CommunicationPreference $preference): string => $preference->scope_type.':'.$preference->scope_key);

            /** @var array<string, mixed> $familyInput */
            $familyInput = Arr::get($payload, 'families', []);

            foreach (NotificationCatalog::families() as $familyKey => $definition) {
                if (! array_key_exists($familyKey, $familyInput)) {
                    continue;
                }

                /** @var array<string, mixed> $state */
                $state = Arr::get($familyInput, $familyKey, []);
                $current = $rules->get(NotificationRuleScope::Family->value.':'.$familyKey);
                $currentMetadata = $current instanceof CommunicationPreference && is_array($current->metadata) ? $current->metadata : [];
                $enabled = (bool) Arr::get($state, 'enabled', $current?->enabled_at !== null);

                $writes[] = new RecipientPreferenceWrite(new RecipientPreferenceKey(scopeType: NotificationRuleScope::Family->value, scopeKey: $familyKey), new RecipientPreferenceData(
                    enabledAt: $enabled ? now() : null,
                    metadata: [
                        'cadence' => NotificationPreferenceNormalizer::cadence(
                            (string) Arr::get($state, 'cadence', $currentMetadata['cadence'] ?? $definition['default_cadence']->value),
                        )->value,
                    ],
                ));
            }

            /** @var array<string, mixed> $triggerInput */
            $triggerInput = Arr::get($payload, 'triggers', []);

            foreach (NotificationCatalog::triggers() as $triggerKey => $definition) {
                if (! array_key_exists($triggerKey, $triggerInput)) {
                    continue;
                }

                /** @var array<string, mixed> $state */
                $state = Arr::get($triggerInput, $triggerKey, []);
                $current = $rules->get(NotificationRuleScope::Trigger->value.':'.$triggerKey);
                $enabled = (bool) Arr::get($state, 'enabled', $current?->enabled_at !== null);

                $writes[] = new RecipientPreferenceWrite(new RecipientPreferenceKey(scopeType: NotificationRuleScope::Trigger->value, scopeKey: $triggerKey), new RecipientPreferenceData(
                    enabledAt: $enabled ? now() : null,
                    metadata: [],
                ));
            }

            $this->preferences->upsertMany($account, $writes);
        });
    }
}
