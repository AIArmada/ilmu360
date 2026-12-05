<?php

use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use App\Features\Communications\Actions\FindPushDestinationByInstallationAction;
use App\Features\Communications\Api\NotificationTransport;
use App\Features\Communications\Api\PushDestinationDetails;
use App\Features\Communications\Api\PushDestinationManagement;
use App\Features\Communications\Api\PushDestinationSnapshot;
use App\Features\Communications\EntryPoints\Channels\ChannelDeliveryException;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification as NotificationFacade;

it('routes only active account push installations as ordered immutable snapshots', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $secondary = createTestRecord(CommunicationDestination::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->getKey(),
        'channel' => 'push',
        'address' => 'secondary-installation',
        'external_id' => 'secondary-token',
        'status' => 'active',
        'is_primary' => false,
    ]);
    $primary = createTestRecord(CommunicationDestination::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->getKey(),
        'channel' => 'push',
        'address' => 'primary-installation',
        'external_id' => 'primary-token',
        'status' => 'active',
        'is_primary' => true,
    ]);
    createTestRecord(CommunicationDestination::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->getKey(),
        'channel' => 'push',
        'address' => 'inactive-installation',
        'external_id' => 'inactive-token',
        'status' => 'inactive',
        'is_primary' => true,
    ]);
    createTestRecord(CommunicationDestination::class, [
        'recipient_type' => $otherUser->getMorphClass(),
        'recipient_id' => $otherUser->getKey(),
        'channel' => 'push',
        'address' => 'other-installation',
        'external_id' => 'other-token',
        'status' => 'active',
        'is_primary' => true,
    ]);

    $destinations = $user->routeNotificationForPush();

    expect($destinations)->toHaveCount(2)
        ->and($destinations[0])->toBeInstanceOf(PushDestinationSnapshot::class)
        ->and($destinations[0]->id)->toBe((string) $primary->getKey())
        ->and($destinations[0]->fcmToken)->toBe('primary-token')
        ->and($destinations[1]->id)->toBe((string) $secondary->getKey())
        ->and($destinations[0])->not->toBeInstanceOf(CommunicationDestination::class)
        ->and($user->routeNotificationFor(NotificationTransport::Push->value))->toBe((string) $user->getKey());
});

it('sends push notifications using tokens from destination snapshots', function (): void {
    $user = User::factory()->create();
    createTestRecord(CommunicationDestination::class, [
        'recipient_type' => $user->getMorphClass(),
        'recipient_id' => $user->getKey(),
        'channel' => 'push',
        'address' => 'push-installation',
        'external_id' => 'push-token',
        'status' => 'active',
        'is_primary' => true,
    ]);

    config([
        'notification-center.push.project_id' => 'test-project',
        'notification-center.push.credentials' => 'credentials',
        'notification-center.push.endpoint' => 'https://push.test/v1/projects/{project}/messages:send',
    ]);
    Http::preventStrayRequests();
    Http::fake([
        'https://push.test/v1/projects/test-project/messages:send' => Http::response([
            'name' => 'projects/test-project/messages/1',
        ]),
    ]);

    $notification = new class extends Notification
    {
        /** @return array{title: string, body: string, family: string, trigger: string, action_url: string, notification_id: string} */
        public function toPush(object $notifiable): array
        {
            return [
                'title' => 'A new update',
                'body' => 'The schedule changed.',
                'family' => 'event_updates',
                'trigger' => 'event_updated',
                'action_url' => '/events/changed',
                'notification_id' => 'notification-1',
            ];
        }
    };

    $result = NotificationFacade::channel(NotificationTransport::Push->value)->send($user, $notification);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => data_get($request->data(), 'message.token') === 'push-token');

    expect($result['results'][0]['destination_id'])->toBe((string) CommunicationDestination::query()
        ->where('recipient_id', $user->getKey())
        ->where('channel', 'push')
        ->value('id'))
        ->and($result['results'][0]['status'])->toBe('delivered');
});

it('does not remove another account push destination by id', function (): void {
    $account = User::factory()->create();
    $owner = User::factory()->create();
    $destination = createTestRecord(CommunicationDestination::class, [
        'recipient_type' => $owner->getMorphClass(),
        'recipient_id' => $owner->getKey(),
        'channel' => 'push',
        'address' => 'owner-installation',
        'external_id' => 'owner-token',
        'status' => 'active',
    ]);

    $removed = app(PushDestinationManagement::class)->removeById(
        (string) $account->getKey(),
        (string) $destination->getKey(),
    );

    expect($removed)->toBeFalse();
    $this->assertModelExists($destination);
});

it('finds encrypted push installations across batches without matching another account', function (): void {
    $account = User::factory()->create();
    $otherAccount = User::factory()->create();

    foreach (range(1, 101) as $index) {
        createTestRecord(CommunicationDestination::class, [
            'recipient_type' => $account->getMorphClass(),
            'recipient_id' => $account->getKey(),
            'channel' => 'push',
            'address' => 'installation-'.$index,
            'external_id' => 'token-'.$index,
            'status' => 'active',
        ]);
    }

    $foreign = createTestRecord(CommunicationDestination::class, [
        'recipient_type' => $otherAccount->getMorphClass(),
        'recipient_id' => $otherAccount->getKey(),
        'channel' => 'push',
        'address' => 'foreign-installation',
        'external_id' => 'foreign-token',
        'status' => 'active',
    ]);

    $lookup = app(FindPushDestinationByInstallationAction::class);
    $accountId = (string) $account->getKey();

    expect($lookup->handle($accountId, 'installation-101')?->external_id)->toBe('token-101')
        ->and($lookup->handle($accountId, 'foreign-installation'))->toBeNull()
        ->and($lookup->handle((string) $otherAccount->getKey(), 'foreign-installation')?->getKey())->toBe($foreign->getKey());
});

it('reuses an installation across registrations and isolates the same installation on another account', function (): void {
    $account = User::factory()->create();
    $other = User::factory()->create();
    $management = app(PushDestinationManagement::class);
    $details = new PushDestinationDetails('android', 'first-token', '1.0', 'Phone', 'ms', 'Asia/Kuala_Lumpur', null);
    $updated = new PushDestinationDetails('android', 'second-token', '1.1', 'Phone', 'ms', 'Asia/Kuala_Lumpur', null);
    $first = $management->register((string) $account->getKey(), 'shared-installation', $details);
    $second = $management->register((string) $account->getKey(), 'shared-installation', $updated);
    $foreign = $management->register((string) $other->getKey(), 'shared-installation', $details);

    expect($second->id)->toBe($first->id)
        ->and($second->fcmToken)->toBe('second-token')
        ->and($foreign->id)->not->toBe($first->id)
        ->and($management->removeById((string) $account->getKey(), 'invalid-uuid'))->toBeFalse();
});

it('rejects malformed account identifiers in push destination reads and removal', function (): void {
    $management = app(PushDestinationManagement::class);

    expect(app(FindPushDestinationByInstallationAction::class)->handle('invalid', 'installation'))->toBeNull()
        ->and($management->forNotification('invalid'))->toBeEmpty()
        ->and($management->forFallbackDelivery('invalid'))->toBeEmpty()
        ->and($management->removeById('invalid', (string) Illuminate\Support\Str::uuid()))->toBeFalse();
});

it('does not report vetoed push destination mutations as successful', function (): void {
    $account = User::factory()->create();
    $accountId = (string) $account->getKey();
    $management = app(PushDestinationManagement::class);
    $details = new PushDestinationDetails('android', 'first-token', '1.0', 'Phone', 'ms', 'Asia/Kuala_Lumpur', null);
    $destination = $management->register($accountId, 'installation', $details);

    CommunicationDestination::saving(static fn (): bool => false);
    CommunicationDestination::deleting(static fn (): bool => false);

    expect(fn () => $management->register($accountId, 'new-installation', $details))->toThrow(RuntimeException::class, 'Recipient destination save was cancelled.')
        ->and(fn () => $management->update($accountId, 'installation', $details))->toThrow(RuntimeException::class, 'Recipient destination save was cancelled.')
        ->and($management->removeById($accountId, $destination->id))->toBeFalse()
        ->and(fn () => $management->deleteByInstallation($accountId, 'installation'))->toThrow(RuntimeException::class, 'Push destination deletion was cancelled.')
        ->and($management->forNotification($accountId))->toHaveCount(1);
});

it('isolates and sanitizes failed push destinations while continuing delivery', function (string $failure, bool $allFail): void {
    $user = User::factory()->create();

    foreach (['first', 'second'] as $index => $token) {
        createTestRecord(CommunicationDestination::class, [
            'recipient_type' => $user->getMorphClass(),
            'recipient_id' => $user->getKey(),
            'channel' => 'push',
            'address' => 'installation-'.$token,
            'external_id' => $token,
            'status' => 'active',
            'is_primary' => $index === 0,
        ]);
    }

    config([
        'notification-center.push.project_id' => 'test-project',
        'notification-center.push.credentials' => 'private-credential',
        'notification-center.push.endpoint' => 'https://push.test/v1/projects/{project}/messages:send',
    ]);

    Http::preventStrayRequests();
    Http::fake(function (Request $request) use ($failure, $allFail) {
        if (! $allFail && data_get($request->data(), 'message.token') === 'second') {
            return Http::response(['name' => 'messages/second', 'unexpected' => 'private-credential']);
        }

        if ($failure === 'connection') {
            throw new ConnectionException('private-credential');
        }

        if ($failure === 'malformed') {
            return Http::response(['name' => ['private-credential']]);
        }

        if ($failure === 'missing') {
            return Http::response(['unexpected' => 'private-credential']);
        }

        return Http::response(['error' => 'private-credential'], (int) $failure, ['Location' => 'https://redirect.test']);
    });

    $notification = new class extends Notification
    {
        public function toPush(object $notifiable): array
        {
            return ['title' => 'Update'];
        }
    };

    $channel = NotificationFacade::channel(NotificationTransport::Push->value);
    $expectedFailure = match ($failure) {
        'connection' => ['reason' => 'transport_failure'],
        'malformed', 'missing' => ['reason' => 'invalid_provider_response', 'http_status' => 200],
        default => ['reason' => 'provider_failure', 'http_status' => (int) $failure],
    };

    if ($allFail) {
        try {
            $channel->send($user, $notification);
            $this->fail('Expected delivery failure.');
        } catch (ChannelDeliveryException $exception) {
            expect(array_column($exception->results, 'status'))->toBe(['failed', 'failed'])
                ->and($exception->getMessage())->not->toContain('private-credential')
                ->and($exception->results[0]['meta'])->toBe($expectedFailure)
                ->and($exception->results[1]['meta'])->toBe($expectedFailure);
        }
    } else {
        $result = $channel->send($user, $notification);

        expect(array_column($result['results'], 'status'))->toBe(['failed', 'delivered'])
            ->and($result['results'][0]['meta'])->toBe($expectedFailure)
            ->and($result['results'][1]['provider_message_id'])->toBe('messages/second')
            ->and(json_encode($result, JSON_THROW_ON_ERROR))->not->toContain('private-credential');
    }

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'redirect.test'));
})->with([
    'redirect' => ['302', false],
    'provider failure' => ['500', false],
    'connection failure' => ['connection', false],
    'all fail' => ['connection', true],
    'all redirect' => ['302', true],
    'malformed success' => ['malformed', false],
    'missing message ID' => ['missing', false],
    'all malformed' => ['malformed', true],
    'all missing' => ['missing', true],
]);
