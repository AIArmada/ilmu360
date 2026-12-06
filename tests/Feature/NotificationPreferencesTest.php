<?php

use AIArmada\Communications\Enums\NotificationFamily;
use AIArmada\Communications\Enums\NotificationPriority;
use AIArmada\Communications\Enums\NotificationTrigger;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use App\Features\Communications\Api\AccountNotificationPreferences;
use App\Features\Communications\Api\NotificationCatalog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('requires authentication for notification center api endpoints', function () {
    $this->getJson('/api/v1/notifications')->assertUnauthorized();
    $this->getJson('/api/v1/notification-settings')->assertUnauthorized();
});

it('returns the notification settings catalog and bootstrapped user state', function () {
    $user = User::factory()->create([
        'email' => 'notify@example.test',
        'timezone' => 'Asia/Kuala_Lumpur',
        'phone' => '+60128889999',
        'phone_verified_at' => now(),
    ]);

    Sanctum::actingAs($user);

    $catalogResponse = $this->getJson('/api/v1/notification-settings/catalog');
    $stateResponse = $this->getJson('/api/v1/notification-settings');

    $catalogResponse->assertOk()
        ->assertJsonPath('data.families.0.key', 'followed_content')
        ->assertJsonPath('data.triggers.0.key', 'followed_person_event')
        ->assertJsonPath('data.triggers.0.family', 'followed_content')
        ->assertJsonPath('data.options.cadences.instant', __('notifications.options.cadence.instant'))
        ->assertJsonCount(2, 'data.options.channels')
        ->assertJsonPath('data.options.channels.0.value', 'email')
        ->assertJsonPath('data.options.channels.1.value', 'push')
        ->assertJsonMissingPath('data.options.channels.2');

    $stateResponse->assertOk()
        ->assertJsonPath('data.settings.channels.0', 'in_app')
        ->assertJsonPath('data.settings.timezone', 'Asia/Kuala_Lumpur')
        ->assertJsonPath('data.families.followed_content.scope_key', 'followed_content')
        ->assertJsonPath('data.destinations.email.address', 'notify@example.test')
        ->assertJsonPath('data.families.event_updates.scope_key', 'event_updates')
        ->assertJsonPath('data.triggers.event_cancelled.scope_key', 'event_cancelled')
        ->assertJsonMissingPath('data.destinations.whatsapp');
});

it('updates notification settings through the authenticated api', function () {
    $user = User::factory()->create([
        'email' => 'notify@example.test',
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);

    Sanctum::actingAs($user);

    $response = $this->putJson('/api/v1/notification-settings', [
        'settings' => [
            'timezone' => 'Asia/Kuala_Lumpur',
            'quiet_hours_start' => '22:30',
            'quiet_hours_end' => '06:30',
            'channels' => ['in_app', 'email', 'push'],
        ],
        'families' => [
            'event_updates' => [
                'enabled' => true,
                'cadence' => 'instant',
            ],
        ],
        'triggers' => [
            'event_cancelled' => [
                'enabled' => true,
            ],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.settings.channels.0', 'in_app')
        ->assertJsonPath('data.settings.channels.1', 'email')
        ->assertJsonPath('data.settings.channels.2', 'push')
        ->assertJsonPath('data.settings.quiet_hours_start', '22:30:00')
        ->assertJsonPath('data.families.event_updates.cadence', 'instant')
        ->assertJsonPath('data.triggers.event_cancelled.enabled', true)
        ->assertJsonMissingPath('data.families.event_updates.channels')
        ->assertJsonMissingPath('data.triggers.event_cancelled.channels');
});

it('updates notification settings through the api', function () {
    $user = User::factory()->create([
        'timezone' => 'Asia/Kuala_Lumpur',
        'phone' => '+60123456789',
        'phone_verified_at' => now(),
    ]);

    Sanctum::actingAs($user);

    $response = $this->putJson('/api/v1/notification-settings', [
        'settings' => [
            'quiet_hours_start' => '21:30',
            'quiet_hours_end' => '06:30',
            'channels' => ['in_app', 'email', 'push'],
        ],
        'families' => [
            'submission_workflow' => [
                'enabled' => true,
                'cadence' => 'instant',
            ],
        ],
        'triggers' => [
            'submission_cancelled' => [
                'enabled' => true,
            ],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.settings.quiet_hours_start', '21:30:00')
        ->assertJsonPath('data.settings.channels.2', 'push')
        ->assertJsonPath('data.families.submission_workflow.enabled', true)
        ->assertJsonPath('data.triggers.submission_cancelled.enabled', true)
        ->assertJsonMissingPath('data.families.submission_workflow.channels')
        ->assertJsonMissingPath('data.triggers.submission_cancelled.channels');
});

it('registers, updates, and removes push destinations through the api', function () {
    $user = User::factory()->create();

    Sanctum::actingAs($user);

    $storeResponse = $this->postJson('/api/v1/notification-destinations/push', [
        'installation_id' => 'ios-primary',
        'fcm_token' => 'token-one',
        'platform' => 'ios',
        'app_version' => '1.2.3',
        'device_label' => 'Aiman iPhone',
        'locale' => 'ms',
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);

    $storeResponse->assertCreated()
        ->assertJsonPath('data.installation_id', 'ios-primary')
        ->assertJsonPath('data.platform', 'ios')
        ->assertJsonPath('data.device_label', 'Aiman iPhone');

    $stored = CommunicationDestination::query()
        ->where('recipient_id', $user->id)
        ->where('channel', 'push')
        ->get()
        ->first(fn (CommunicationDestination $destination): bool => $destination->address === 'ios-primary');

    expect($stored)->not->toBeNull()
        ->and($stored->external_id)->toBe('token-one');

    $this->putJson('/api/v1/notification-destinations/push/ios-primary', [
        'platform' => 'ios',
        'fcm_token' => 'token-rotated',
        'device_label' => 'Aiman iPhone Pro',
        'locale' => 'en',
        'timezone' => 'Asia/Jakarta',
    ])->assertOk()
        ->assertJsonPath('data.device_label', 'Aiman iPhone Pro')
        ->assertJsonPath('data.locale', 'en');

    $rotated = CommunicationDestination::query()
        ->where('recipient_type', $user->getMorphClass())
        ->where('recipient_id', $user->id)
        ->get()
        ->first(fn (CommunicationDestination $destination): bool => $destination->address === 'ios-primary');

    expect($rotated)->not->toBeNull()
        ->and($rotated->external_id)->toBe('token-rotated');

    $updateResponse = $this->putJson('/api/v1/notification-destinations/push/ios-primary', [
        'fcm_token' => 'token-two',
        'platform' => 'android',
        'device_label' => 'Aiman Android',
        'locale' => 'en',
        'timezone' => 'Asia/Jakarta',
    ]);

    $updateResponse->assertOk()
        ->assertJsonPath('data.platform', 'android')
        ->assertJsonPath('data.device_label', 'Aiman Android');

    $refreshed = CommunicationDestination::query()
        ->where('recipient_id', $user->id)
        ->where('channel', 'push')
        ->get()
        ->first(fn (CommunicationDestination $destination): bool => $destination->address === 'ios-primary');

    expect($refreshed)->not->toBeNull()
        ->and($refreshed->external_id)->toBe('token-two');

    $deleteResponse = $this->deleteJson('/api/v1/notification-destinations/push/ios-primary');

    $deleteResponse->assertNoContent();

    expect(CommunicationDestination::query()
        ->where('recipient_type', $user->getMorphClass())
        ->where('recipient_id', $user->id)
        ->where('channel', 'push')
        ->pluck('address')
        ->all())->not->toContain('ios-primary');
});

it('lists notifications and marks them as read through the api', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $unread = createTestRecord(NotificationInbox::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->getKey(),
        'family' => NotificationFamily::EventUpdate->value,
        'priority' => NotificationPriority::Normal->value,
        'trigger' => NotificationTrigger::EventCancelled->value,
        'title' => 'Unread notification',
        'body' => 'Unread body',
        'data' => [
            'channels_attempted' => ['in_app'],
            'meta' => ['inbox_visible' => true],
            'action_url' => null,
            'entity_type' => null,
            'entity_id' => null,
        ],
        'read_at' => null,
    ]);
    $read = createTestRecord(NotificationInbox::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->getKey(),
        'family' => NotificationFamily::EventUpdate->value,
        'priority' => NotificationPriority::Normal->value,
        'trigger' => NotificationTrigger::EventCancelled->value,
        'title' => 'Read notification',
        'body' => 'Read body',
        'data' => [
            'channels_attempted' => ['in_app'],
            'meta' => ['inbox_visible' => true],
            'action_url' => null,
            'entity_type' => null,
            'entity_id' => null,
        ],
        'read_at' => now(),
    ]);
    createTestRecord(NotificationInbox::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->getKey(),
        'family' => NotificationFamily::EventUpdate->value,
        'priority' => NotificationPriority::Normal->value,
        'trigger' => NotificationTrigger::EventCancelled->value,
        'title' => 'Hidden email-only notification',
        'body' => 'Hidden body',
        'data' => [
            'channels_attempted' => ['email'],
            'meta' => ['inbox_visible' => false],
            'action_url' => null,
            'entity_type' => null,
            'entity_id' => null,
        ],
        'read_at' => null,
        'archived_at' => now(),
    ]);
    createTestRecord(NotificationInbox::class, [
        'recipient_type' => $otherUser->getMorphClass(),
        'recipient_id' => $otherUser->getKey(),
        'family' => NotificationFamily::EventUpdate->value,
        'priority' => NotificationPriority::Normal->value,
        'trigger' => NotificationTrigger::EventCancelled->value,
        'title' => 'Other user notification',
        'body' => 'Other body',
        'data' => [
            'channels_attempted' => ['in_app'],
            'meta' => ['inbox_visible' => true],
            'action_url' => null,
            'entity_type' => null,
            'entity_id' => null,
        ],
        'read_at' => null,
    ]);

    Sanctum::actingAs($user);

    $indexResponse = $this->getJson('/api/v1/notifications?status=unread&per_page=5');

    $indexResponse->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $unread->id)
        ->assertJsonPath('meta.unread_count', 1);

    $markReadResponse = $this->postJson('/api/v1/notifications/'.$unread->id.'/read');

    $markReadResponse->assertOk()
        ->assertJsonPath('message', __('notifications.api.read_success'));

    $markAllResponse = $this->postJson('/api/v1/notifications/read-all');

    $markAllResponse->assertOk()
        ->assertJsonPath('data.updated_count', 0);

    expect($unread->fresh()->read_at)->not->toBeNull()
        ->and($read->fresh()->read_at)->not->toBeNull();
});

it('replaces channel lists and preserves omitted notification settings', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->putJson('/api/v1/notification-settings', [
        'settings' => ['channels' => ['in_app', 'email', 'push'], 'quiet_hours_start' => '22:30'],
        'families' => ['event_updates' => ['enabled' => false, 'cadence' => 'weekly']],
    ])->assertOk();

    $this->putJson('/api/v1/notification-settings', [
        'settings' => ['channels' => ['in_app']],
        'families' => ['event_updates' => ['cadence' => 'daily']],
    ])->assertOk()
        ->assertJsonPath('data.settings.channels', ['in_app'])
        ->assertJsonPath('data.settings.quiet_hours_start', '22:30:00')
        ->assertJsonPath('data.families.event_updates.enabled', false)
        ->assertJsonPath('data.families.event_updates.cadence', 'daily');

    $this->putJson('/api/v1/notification-settings', ['settings' => ['channels' => []]])
        ->assertOk()
        ->assertJsonPath('data.settings.channels', ['in_app']);
});

it('rejects malformed nested notification preferences before persisting changes', function (array $payload, string $field): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->putJson('/api/v1/notification-settings', [
        'settings' => ['channels' => ['in_app'], 'quiet_hours_start' => '21:00'],
    ])->assertOk();

    $this->putJson('/api/v1/notification-settings', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);

    $this->getJson('/api/v1/notification-settings')
        ->assertOk()
        ->assertJsonPath('data.settings.channels', ['in_app'])
        ->assertJsonPath('data.settings.quiet_hours_start', '21:00:00');
})->with([
    'invalid clock' => [['settings' => ['quiet_hours_start' => '29:99']], 'settings.quiet_hours_start'],
    'invalid channel' => [['settings' => ['channels' => ['unsupported']]], 'settings.channels.0'],
    'invalid flag' => [['families' => ['event_updates' => ['enabled' => 'false']]], 'families.event_updates.enabled'],
    'invalid cadence' => [['families' => ['event_updates' => ['cadence' => 'invalid']]], 'families.event_updates.cadence'],
]);

it('keeps one system email destination synchronized with the current account address', function (): void {
    $user = User::factory()->create(['email' => 'old-address@example.test']);
    $settings = app(AccountNotificationPreferences::class);
    $accountId = (string) $user->getKey();
    $settings->stateFor($accountId);

    $user->forceFill(['email' => 'new-address@example.test', 'email_verified_at' => null])->save();
    $settings->syncProfileSettings($accountId);
    $settings->syncSystemEmailDestination($accountId);

    $destinations = CommunicationDestination::query()
        ->where('recipient_type', $user->getMorphClass())
        ->where('recipient_id', $accountId)
        ->where('channel', 'email')
        ->get();

    expect($destinations)->toHaveCount(1)
        ->and($destinations->first()?->address)->toBe('new-address@example.test')
        ->and($destinations->first()?->status)->toBe('inactive');
});

it('fails closed for malformed notification preference account identifiers', function (): void {
    $preferences = app(AccountNotificationPreferences::class);

    expect($preferences->preferredLocale('invalid-account'))->toBe((string) config('app.locale'))
        ->and($preferences->preferredTimezone('invalid-account', 'UTC'))->toBe('UTC');

    app(App\Features\Communications\Actions\UpdateNotificationLocaleAction::class)->handle('invalid-account', 'en');
});

it('rolls back notification settings when a family preference write is vetoed', function (): void {
    $user = User::factory()->create();
    $settings = app(AccountNotificationPreferences::class);
    $id = (string) $user->getKey();
    $settings->save($id, ['settings' => ['quiet_hours_start' => '21:00']]);

    Illuminate\Support\Facades\Event::listen('eloquent.saving: '.AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference::class, static fn ($preference): ?bool => $preference->scope_key === 'event_updates' ? false : null);

    expect(fn () => $settings->save($id, [
        'settings' => ['quiet_hours_start' => '22:00'],
        'families' => ['event_updates' => ['enabled' => false]],
    ]))->toThrow(RuntimeException::class, 'Recipient preference save was cancelled.')
        ->and($settings->stateFor($id)['settings']['quiet_hours_start'])->toBe('21:00:00');
});

it('retains the previous email destination when its replacement is vetoed', function (): void {
    $user = User::factory()->create(['email' => 'original@example.test']);
    $settings = app(AccountNotificationPreferences::class);
    $id = (string) $user->getKey();
    $settings->stateFor($id);
    $user->forceFill(['email' => 'replacement@example.test'])->saveQuietly();

    Illuminate\Support\Facades\Event::listen('eloquent.saving: '.CommunicationDestination::class, static fn (): bool => false);

    expect(fn () => $settings->syncSystemEmailDestination($id))
        ->toThrow(RuntimeException::class, 'System email destination save was cancelled.');

    $destinations = CommunicationDestination::query()->where('recipient_id', $id)->where('channel', 'email')->get();
    expect($destinations)->toHaveCount(1)
        ->and($destinations->first()?->address)->toBe('original@example.test');
});

it('bounds preference reads independently of notification catalog size and preserves existing choices', function (): void {
    $user = User::factory()->create();
    $id = (string) $user->getKey();
    $preferences = app(AccountNotificationPreferences::class);
    $countReads = static function (Closure $operation): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $operation();

            return count(array_filter(DB::getQueryLog(), static fn (array $entry): bool => str_starts_with(mb_strtolower(mb_ltrim($entry['query'])), 'select') && str_contains($entry['query'], 'communication_preferences')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    };

    $cold = $countReads(fn () => $preferences->stateFor($id));
    $warm = $countReads(fn () => $preferences->stateFor($id));

    $families = array_fill_keys(array_keys(NotificationCatalog::families()), ['enabled' => false]);
    $triggers = array_fill_keys(array_keys(NotificationCatalog::triggers()), ['enabled' => false]);
    $save = $countReads(fn () => $preferences->save($id, ['families' => $families, 'triggers' => $triggers]));

    fwrite(STDOUT, sprintf("\nPreference SELECTs: cold=%d warm=%d full-save=%d\n", $cold, $warm, $save));

    expect($cold)->toBeLessThanOrEqual(4)
        ->and($warm)->toBeLessThanOrEqual(4)
        ->and($save)->toBeLessThanOrEqual(8)
        ->and($preferences->stateFor($id)['families']['event_updates']['enabled'])->toBeFalse()
        ->and($preferences->stateFor($id)['triggers']['event_cancelled']['enabled'])->toBeFalse();
});
